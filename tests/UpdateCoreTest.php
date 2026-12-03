<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Authorization\Role;
use SecDesk\Update\ConfigurationMigrator;
use SecDesk\Update\OfflinePackageProvider;
use SecDesk\Update\PackageVerifier;
use SecDesk\Update\PathGuard;
use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseInfo;
use SecDesk\Update\ReleaseManifest;
use SecDesk\Update\ReleaseProvider;
use SecDesk\Application;
use SecDesk\Http\Request;
use SecDesk\Update\HealthCheckService;
use SecDesk\Update\PrivilegedWorkspace;
use SecDesk\Update\UpdatePaths;
use SecDesk\Update\UpdatePlanner;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\VersionComparator;
use SecDesk\Tests\Support\DualIdentityLayout;
use SecDesk\Tests\Support\FoundationHarness;
use SecDesk\Tests\Support\UpdateBundleFactory;
use ZipArchive;

final class UpdateCoreTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $this->harness = new FoundationHarness();
        if (
            !extension_loaded('sodium') && !in_array($this->name(), [
            'testVersionComparatorOrdering',
            'testPermissionAdminOnlyForUpdates',
            'testConfigurationMigrationPreservesSettings',
            'testConcurrentLockRejected',
            'testPlanIdValidation',
            ], true)
        ) {
            $this->markTestSkipped('ext-sodium is required for signed updater tests.');
        }
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
    }

    private function prepareHarnessFilesystem(): void
    {
        foreach (['vendor', 'docs', 'public', 'var/secdesk-update'] as $dir) {
            $path = $this->harness->root() . '/' . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0770, true);
            }
        }
        $autoload = $this->harness->root() . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            file_put_contents($autoload, "<?php\n");
        }
    }

    /**
     * @param array<string, string>|null $files
     * @return array{config:array<string,mixed>,pdo:\PDO,bundle:array<string,string>}
     */
    private function installWithBundle(string $version = '0.1.0-alpha.3', ?array $files = null): array
    {
        $this->prepareHarnessFilesystem();
        $installed = $this->harness->installSqlite('UpAdmin', 'UpAdminPassword1!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $out = $this->harness->root() . '/storage/updates/test-bundle';
        $bundle = UpdateBundleFactory::build(
            dirname(__DIR__),
            $out,
            $version,
            ReleaseChannel::ALPHA,
            5,
            $files
        );
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, $bundle['public']);
        $deploy = (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? ((string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root'))
            : 'root');
        // Default runtime = current process (honest single-identity). Dual-identity is
        // UpdateIdentityLinuxTest (identity group) or explicit SECDESK_CORE_RUNTIME_USER + runner.
        $runtimeEnv = getenv('SECDESK_CORE_RUNTIME_USER') ?: getenv('SECDESK_TEST_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        $runnerEnv = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        $runner = (is_string($runnerEnv) && $runnerEnv !== '') ? $runnerEnv : null;
        $allowSudoEnv = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        $allowSudo = is_string($allowSudoEnv)
            && ($allowSudoEnv === '1' || strcasecmp($allowSudoEnv, 'true') === 0);
        $phpEnv = getenv('SECDESK_HEALTH_CHECK_PHP');
        $healthPhp = (is_string($phpEnv) && $phpEnv !== '') ? $phpEnv : null;
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $pub,
            'privileged_root' => $this->harness->root() . '/var/secdesk-update',
            'drain_seconds' => 1,
            'runtime_user' => $runtime,
            'deploy_user' => $deploy,
            'health_check_runner' => $runner,
            'health_check_allow_sudo' => $allowSudo,
            'health_check_php' => $healthPhp,
        ];
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );
        $this->materializeVendorDirectory();
        return ['config' => $config, 'pdo' => $installed['pdo'], 'bundle' => $bundle];
    }

    private function provisionForTests(UpdateServiceFactory $factory): void
    {
        $factory->provisionPrivilegedWorkspace();
        $deploy = (function_exists('posix_geteuid') && function_exists('posix_getpwuid')
            ? ((string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root'))
            : 'root');
        $runtimeEnv = getenv('SECDESK_CORE_RUNTIME_USER') ?: getenv('SECDESK_TEST_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        // Production model: deploy:runtime, group-read code/config, group-write storage, no world a+/0777.
        DualIdentityLayout::apply($this->harness->root(), $deploy, $runtime);
        $this->requireHealthCheckCapability($runtime, $deploy);
    }

    /**
     * Cross-identity health checks need an explicit runner or allow_sudo — never silent deploy fallback.
     */
    private function requireHealthCheckCapability(string $runtime, string $deploy): void
    {
        if (PHP_OS_FAMILY === 'Windows' || $runtime === '' || $runtime === $deploy) {
            return;
        }
        if (function_exists('posix_geteuid') && function_exists('posix_getpwnam')) {
            $pw = posix_getpwnam($runtime);
            if (is_array($pw) && (int) $pw['uid'] === (int) posix_geteuid()) {
                return;
            }
        }
        $runner = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        if (is_string($runner) && $runner !== '' && is_executable($runner)) {
            return;
        }
        $allow = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        if (is_string($allow) && ($allow === '1' || strcasecmp($allow, 'true') === 0)) {
            return;
        }
        $this->markTestSkipped(
            'Cross-identity health check requires SECDESK_HEALTH_CHECK_ALLOW_SUDO=1 '
            . 'with narrow sudoers + SECDESK_HEALTH_CHECK_PHP, or a non-setuid '
            . 'SECDESK_HEALTH_CHECK_RUNNER. See docs/updater-uat.md (AlmaLinux).'
        );
    }

    /**
     * Backup/apply refuse symlink vendor trees; materialize a real composer vendor copy.
     */
    private function materializeVendorDirectory(): void
    {
        $vendor = $this->harness->root() . '/vendor';
        $source = dirname(__DIR__) . '/vendor';
        $this->harness->detachEscapedPath($vendor);
        if (is_link($vendor)) {
            unlink($vendor);
        }
        if (is_dir($vendor) && !is_link($vendor) && is_file($vendor . '/composer/autoload_real.php')) {
            return;
        }
        if (is_dir($vendor)) {
            // Replace incomplete stub trees.
            $this->deleteTree($vendor);
        }
        if (!is_dir($source)) {
            mkdir($vendor, 0770, true);
            file_put_contents($vendor . '/autoload.php', "<?php\n");
            return;
        }
        $this->copyTree($source, $vendor);
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0755, true);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $dest = $to . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0755, true);
                }
            } else {
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                copy($item->getPathname(), $dest);
            }
        }
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    #[Group('sqlite')]
    public function testVersionComparatorOrdering(): void
    {
        $cmp = new VersionComparator();
        $this->assertTrue($cmp->isNewer('0.1.0-alpha.3', '0.1.0-alpha.2'));
        $this->assertTrue($cmp->isNewer('0.1.0', '0.1.0-beta.1'));
        $this->assertSame(0, $cmp->compare('1.2.3', '1.2.3'));
    }

    #[Group('sqlite')]
    public function testPermissionAdminOnlyForUpdates(): void
    {
        $gate = new Gate();
        $admin = ['role' => Role::ADMIN, 'is_active' => 1];
        $viewer = ['role' => Role::VIEWER, 'is_active' => 1];
        $this->assertTrue($gate->allows($admin, Permission::ADMIN_UPDATES_MANAGE));
        $this->assertFalse($gate->allows($viewer, Permission::ADMIN_UPDATES_MANAGE));
    }

    #[Group('sqlite')]
    public function testPlanIdValidation(): void
    {
        $this->assertSame('upd-0.1.0-alpha.3-abcd', PathGuard::assertPlanId('upd-0.1.0-alpha.3-abcd'));
        $this->expectException(\RuntimeException::class);
        PathGuard::assertPlanId('../etc/passwd');
    }

    #[Group('sqlite')]
    public function testOfflineUpdatePrepareAndVerify(): void
    {
        $ctx = $this->installWithBundle();
        $import = new OfflinePackageProvider($this->harness->root() . '/storage/updates/inbox/import');
        $import->importUploadedFiles(
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            '0.1.0-alpha.3'
        );
        $releases = $import->listReleases('alpha');
        $this->assertNotSame([], $releases);

        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $fetched = $import->fetchBundle($releases[0], $factory->paths()->stagingRoot() . '/fetch');
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $fetched['package'],
            $fetched['manifest'],
            $fetched['signature'],
            'offline'
        );
        $this->assertSame('prepared', $plan['status']);
        $this->assertSame('0.1.0-alpha.3', $plan['version']);
        $this->assertStringContainsString('/storage/updates/inbox/plans/', $plan['inbox_package']);
    }

    #[Group('sqlite')]
    public function testMockOnlineProviderUsesSamePipeline(): void
    {
        $ctx = $this->installWithBundle();
        $bundle = $ctx['bundle'];
        $provider = new class ($bundle) implements ReleaseProvider {
            /** @param array<string, string> $bundle */
            public function __construct(private array $bundle)
            {
            }

            public function getName(): string
            {
                return 'mock-github';
            }

            public function listReleases(string $channel): array
            {
                return [new ReleaseInfo(
                    '0.1.0-alpha.3',
                    ReleaseChannel::ALPHA,
                    'mock notes',
                    gmdate('c'),
                    'github',
                    [
                        'package' => $this->bundle['zip'],
                        'manifest' => $this->bundle['manifest'],
                        'signature' => $this->bundle['signature'],
                    ]
                )];
            }

            public function fetchBundle(ReleaseInfo $release, string $destinationDir): array
            {
                if (!is_dir($destinationDir)) {
                    mkdir($destinationDir, 0750, true);
                }
                $targets = [
                    'package' => $destinationDir . '/package.zip',
                    'manifest' => $destinationDir . '/manifest.json',
                    'signature' => $destinationDir . '/manifest.json.sig',
                ];
                copy($this->bundle['zip'], $targets['package']);
                copy($this->bundle['manifest'], $targets['manifest']);
                copy($this->bundle['signature'], $targets['signature']);
                return $targets;
            }
        };

        $release = $provider->listReleases('alpha')[0];
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $fetched = $provider->fetchBundle($release, $factory->paths()->stagingRoot() . '/mock');
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $fetched['package'],
            $fetched['manifest'],
            $fetched['signature'],
            $provider->getName()
        );
        $this->assertSame('mock-github', $plan['source']);
    }

    #[Group('sqlite')]
    public function testSignatureFailureRejected(): void
    {
        $ctx = $this->installWithBundle();
        $other = \sodium_crypto_sign_keypair();
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, \sodium_crypto_sign_publickey($other));
        $verifier = PackageVerifier::loadPublicKeyFromFile($pub);
        $this->expectException(\RuntimeException::class);
        $verifier->verifyBundle(
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            '0.1.0-alpha.2',
            'alpha'
        );
    }

    #[Group('sqlite')]
    public function testChecksumMismatchRejected(): void
    {
        $ctx = $this->installWithBundle();
        file_put_contents($ctx['bundle']['zip'], file_get_contents($ctx['bundle']['zip']) . 'X');
        $verifier = PackageVerifier::loadPublicKeyFromFile($ctx['config']['update']['public_key_path']);
        $this->expectException(\RuntimeException::class);
        $verifier->verifyBundle(
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            '0.1.0-alpha.2',
            'alpha'
        );
    }

    #[Group('sqlite')]
    public function testMaliciousZipRejected(): void
    {
        $zipPath = $this->harness->root() . '/evil.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('../evil.php', '<?php');
        $zip->close();
        $pubKeypair = \sodium_crypto_sign_keypair();
        $pub = \sodium_crypto_sign_publickey($pubKeypair);
        $path = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($path, $pub);
        $verifier = PackageVerifier::loadPublicKeyFromFile($path);
        $manifest = new ReleaseManifest(
            ReleaseManifest::APP_ID,
            '0.1.0-alpha.3',
            'alpha',
            hash_file('sha256', $zipPath) ?: '',
            5,
            ['evil.php' => hash('sha256', '<?php')],
            ['min_php' => '8.4.0'],
            1,
            gmdate('c')
        );
        $json = $manifest->canonicalJson();
        $sig = base64_encode(\sodium_crypto_sign_detached($json, \sodium_crypto_sign_secretkey($pubKeypair)));
        $mPath = $this->harness->root() . '/m.json';
        $sPath = $this->harness->root() . '/m.sig';
        file_put_contents($mPath, $json);
        file_put_contents($sPath, $sig);
        $this->expectException(\RuntimeException::class);
        $verifier->verifyBundle($zipPath, $mPath, $sPath, '0.1.0-alpha.2', 'alpha');
    }

    #[Group('sqlite')]
    public function testConfigurationMigrationPreservesSettings(): void
    {
        $installed = $this->harness->installSqlite('CfgAdmin', 'CfgAdminPassword1!');
        $config = $installed['config'];
        $config['app']['url'] = 'https://secdesk.example.internal/';
        $config['security']['login_rate_max_attempts'] = 9;
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );
        $defaults = require $this->harness->root() . '/config/config.example.php';
        $migrator = new ConfigurationMigrator($this->harness->root());
        $merged = $migrator->migrate(is_array($defaults) ? $defaults : [], '0.1.0-alpha.3');
        $this->assertSame('https://secdesk.example.internal/', $merged['app']['url']);
        $this->assertSame(9, $merged['security']['login_rate_max_attempts']);
        $this->assertSame('0.1.0-alpha.3', $merged['app']['version']);
        $this->assertArrayHasKey('update', $merged);
    }

    #[Group('sqlite')]
    public function testDowngradeRejected(): void
    {
        $out = $this->harness->root() . '/storage/updates/down';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.1');
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, $bundle['public']);
        $verifier = PackageVerifier::loadPublicKeyFromFile($pub);
        $this->expectException(\RuntimeException::class);
        $verifier->verifyBundle(
            $bundle['zip'],
            $bundle['manifest'],
            $bundle['signature'],
            '0.1.0-alpha.2',
            'alpha'
        );
    }

    #[Group('sqlite')]
    public function testConcurrentLockRejected(): void
    {
        $paths = new UpdatePaths($this->harness->root(), [
            'update' => ['privileged_root' => $this->harness->root() . '/var/secdesk-update'],
        ]);
        $paths->ensureDirectories();
        $lockA = new \SecDesk\Update\UpdateLock($paths->lockPath());
        $lockA->acquire();
        $lockB = new \SecDesk\Update\UpdateLock($paths->lockPath());
        $this->expectException(\RuntimeException::class);
        try {
            $lockB->acquire();
        } finally {
            $lockA->release();
        }
    }

    #[Group('sqlite')]
    public function testPreflightFailsWithoutPublicKey(): void
    {
        $installed = $this->harness->installSqlite('PfAdmin', 'PfAdminPassword12!');
        $config = $installed['config'];
        $config['update'] = [
            'channel' => 'alpha',
            'public_key_path' => $this->harness->root() . '/config/keys/missing.pub',
            'privileged_root' => $this->harness->root() . '/var/secdesk-update',
        ];
        $paths = new UpdatePaths($this->harness->root(), $config);
        $paths->ensureDirectories();
        $errors = (new UpdatePlanner(
            $paths,
            new PackageVerifier(str_repeat("\0", \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES))
        ))->preflight($config);
        $this->assertNotSame([], $errors);
    }

    #[Group('sqlite')]
    public function testApplyRejectsTamperedInboxPackageBeforeInstall(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            'offline'
        );
        file_put_contents($plan['inbox_package'], 'tampered');
        $this->expectException(\RuntimeException::class);
        $factory->engine()->apply($ctx['config'], $plan);
    }

    #[Group('sqlite')]
    public function testApplyRollbackOnHealthFailure(): void
    {
        $ctx = $this->installWithBundle(
            '0.1.0-alpha.3',
            UpdateBundleFactory::healthFailureFiles('0.1.0-alpha.3')
        );
        // Seed a user marker that must survive rollback.
        $marker = $this->harness->root() . '/storage/uploads/preserve-me.txt';
        file_put_contents($marker, 'keep');
        $originalApp = file_get_contents($this->harness->root() . '/app/Application.php');
        $this->assertIsString($originalApp);

        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            'offline'
        );

        try {
            $factory->engine()->apply($ctx['config'], $plan);
            $this->fail('Expected apply to fail and roll back.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rolled back', $e->getMessage());
        }

        $restored = file_get_contents($this->harness->root() . '/app/Application.php');
        $this->assertSame($originalApp, $restored);
        $this->assertFileExists($marker);
        $this->assertSame('keep', file_get_contents($marker));
        /** @var array<string,mixed> $config */
        $config = require $this->harness->root() . '/config/config.php';
        $this->assertSame('0.1.0-alpha.2', $config['app']['version']);
        $journal = $factory->state()->read();
        $this->assertSame('rolled_back', $journal['phase'] ?? null);
        $this->assertNotEmpty($journal['recovery_id'] ?? null);
        $this->assertFileDoesNotExist($this->installedInventoryPath());
    }

    #[Group('sqlite')]
    public function testSuccessfulOfflineApplyPreservesRecoveryId(): void
    {
        $ctx = $this->installWithBundle(
            '0.1.0-alpha.3',
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            'offline'
        );
        $result = $factory->engine()->apply($ctx['config'], $plan);
        $this->assertSame('succeeded', $result['status']);
        $this->assertNotEmpty($result['recovery_id']);
        $journal = $factory->state()->read();
        $this->assertSame('succeeded', $journal['phase']);
        $this->assertSame($result['recovery_id'], $journal['recovery_id']);
        $this->assertFileExists($this->harness->root() . '/docs/UPDATE_MARKER.txt');
        $this->assertFileExists($this->harness->root() . '/resources/update/.uat-release-marker');
        /** @var array<string,mixed> $config */
        $config = require $this->harness->root() . '/config/config.php';
        $this->assertSame('0.1.0-alpha.3', $config['app']['version']);
    }

    #[Group('sqlite')]
    public function testManualRollbackRemovesHiddenReleaseMarkerAndKeepsUpdateTools(): void
    {
        $ctx = $this->installWithBundle(
            '0.1.0-alpha.3',
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        $root = $this->harness->root();
        $engineBefore = $root . '/resources/update/recovery-engine.php';
        $healthBefore = $root . '/resources/update/health-check.php';
        $this->assertFileExists($engineBefore);
        $this->assertFileExists($healthBefore);
        $engineHash = hash_file('sha256', $engineBefore);
        $this->assertIsString($engineHash);

        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            'offline'
        );
        $factory->engine()->apply($ctx['config'], $plan);
        $this->assertFileExists($root . '/resources/update/.uat-release-marker');
        $this->assertFileExists($root . '/docs/UPDATE_MARKER.txt');

        $result = $factory->rollback()->rollback(
            $ctx['config'],
            warnSubsequentChanges: true,
            confirmDestructive: true
        );
        $this->assertSame('rolled_back', $result['status'] ?? null);
        $this->assertSame('absent', $result['inventory'] ?? null);
        $this->assertFileDoesNotExist($root . '/resources/update/.uat-release-marker');
        $this->assertFileDoesNotExist($root . '/docs/UPDATE_MARKER.txt');
        $this->assertFileDoesNotExist($this->installedInventoryPath());
        $this->assertFileExists($engineBefore);
        $this->assertFileExists($healthBefore);
        $this->assertSame($engineHash, hash_file('sha256', $engineBefore));
        $sudoers = $root . '/resources/update/secdesk-health-sudoers.almalinux.example';
        if (is_file($sudoers)) {
            $this->assertFileExists($sudoers);
        }
    }

    #[Group('sqlite')]
    public function testStatusIsReadOnly(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $before = $factory->state()->read();
        // Simulate interrupted phase without calling recover via status.
        $factory->state()->write([
            'phase' => 'applying',
            'recovery_id' => 'rp-test',
        ]);
        $cmd = [
            PHP_BINARY,
            $this->harness->root() . '/bin/update.php',
            'status',
        ];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->harness->root());
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame(0, $code);
        $payload = json_decode($stdout, true);
        $this->assertIsArray($payload);
        $this->assertTrue($payload['read_only'] ?? false);
        $after = $factory->state()->read();
        $this->assertSame('applying', $after['phase'] ?? null);
        unset($before);
    }

    #[Group('sqlite')]
    public function testManualRollbackRequiresConfirm(): void
    {
        $ctx = $this->installWithBundle(
            '0.1.0-alpha.3',
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $plan = $factory->planner()->prepareFromBundle(
            $ctx['config'],
            $ctx['bundle']['zip'],
            $ctx['bundle']['manifest'],
            $ctx['bundle']['signature'],
            'offline'
        );
        $factory->engine()->apply($ctx['config'], $plan);
        $before = $factory->state()->read();
        $this->expectException(\RuntimeException::class);
        try {
            $factory->rollback()->rollback($ctx['config'], warnSubsequentChanges: true, confirmDestructive: false);
        } finally {
            $after = $factory->state()->read();
            $this->assertSame($before['phase'] ?? null, $after['phase'] ?? null);
        }
    }

    #[Group('sqlite')]
    public function testPrivilegedWorkspaceRejectsGroupWriteAndMissingLockFailsClosed(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $paths = $factory->paths();
        $lock = $paths->writersLockPath();
        $tool = $paths->toolsRoot() . '/recovery-engine.php';
        $this->assertFileExists($paths->privilegedRoot() . '/.provisioned');
        $this->assertSame(0, fileperms($lock) & 0022, 'writers.lock must not be group/world-writable');
        $this->assertSame(0, fileperms($tool) & 0022, 'privileged tools must not be group/world-writable');

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestIncomplete('POSIX permission and identity checks require Linux.');
        }

        chmod($lock, 0660);
        $workspace = new PrivilegedWorkspace($paths, $ctx['config']);
        try {
            $workspace->assertWorkspaceHardened();
            $this->fail('Expected group-writable writers.lock to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('group-writable', $e->getMessage());
        }
        chmod($lock, 0640);

        // Simulate aaPanel: parent directory owned by runtime with u+w.
        $parent = dirname($this->harness->root());
        if (is_dir($parent) && is_writable($parent) && function_exists('posix_getpwuid')) {
            $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
            $ownedConfig = $ctx['config'];
            $ownedConfig['update']['runtime_user'] = $me;
            // Only assert when the harness parent is effectively writable by this identity
            // (true for non-sticky parents; sticky /tmp is intentionally allowed).
            $workspace = new PrivilegedWorkspace($paths, $ownedConfig);
            $perms = fileperms($parent);
            $sticky = is_int($perms) && (($perms & 01000) === 01000);
            if (!$sticky) {
                try {
                    $workspace->assertWorkspaceHardened();
                    $this->fail('Expected runtime-writable ancestor rejection.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('writable by the PHP-FPM runtime identity', $e->getMessage());
                }
            }
        }

        unlink($lock);
        $app = new Application($this->harness->root());
        $response = $app->handle(new Request('GET', '/login', [], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/login',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '127.0.0.1',
        ], []));
        $this->assertSame(403, $response->status());
    }

    #[Group('sqlite')]
    public function testFrontControllerServesMaintenanceWhenEnabled(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $factory->maintenance()->enable('UAT forced maintenance', 'applying');

        $index = $this->harness->root() . '/public/index.php';
        $this->assertFileExists($index);
        $cmd = [
            PHP_BINARY,
            '-r',
            '$_SERVER["REQUEST_METHOD"]="GET";'
            . '$_SERVER["REQUEST_URI"]="/login";'
            . '$_SERVER["SCRIPT_NAME"]="/index.php";'
            . '$_SERVER["REMOTE_ADDR"]="127.0.0.1";'
            . 'chdir(' . var_export($this->harness->root() . '/public', true) . ');'
            . 'require ' . var_export($index, true) . ';',
        ];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes, $this->harness->root() . '/public');
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        unset($stderr);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('SecDesk is in maintenance mode', $stdout);
        $this->assertStringContainsString('UAT forced maintenance', $stdout);
    }

    #[Group('sqlite')]
    public function testMariaDbUpdaterExecutionDisabledByDefault(): void
    {
        $ctx = $this->installWithBundle();
        $config = $ctx['config'];
        $config['database']['driver'] = 'mariadb';
        $factory = new UpdateServiceFactory($this->harness->root(), $config, $ctx['pdo']);
        $this->provisionForTests($factory);
        putenv('SECDESK_ALLOW_MARIADB_UPDATE');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MariaDB apply/rollback is disabled');
        // Driver gate runs before inbox path validation.
        $factory->engine()->apply($config, [
            'id' => 'upd-0.1.0-alpha.3-disabled',
            'inbox_package' => $ctx['bundle']['zip'],
            'inbox_manifest' => $ctx['bundle']['manifest'],
            'inbox_signature' => $ctx['bundle']['signature'],
        ]);
    }

    #[Group('sqlite')]
    public function testRecoveryBackupIncludesResourcesTree(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $marker = $this->harness->root() . '/resources/update/.uat-backup-marker';
        file_put_contents($marker, "backup-me\n");
        $backups = new \SecDesk\Update\BackupService(
            $this->harness->root(),
            $factory->paths()->backupRoot(),
            $factory->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($rp['path'] . '/application.zip') === true);
        $found = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && str_contains($name, 'resources/update/.uat-backup-marker')) {
                $found = true;
                break;
            }
        }
        $zip->close();
        $this->assertTrue($found, 'resources/ files modified by updater must be in application.zip');
    }

    #[Group('sqlite')]
    public function testHealthCheckRefusesCrossIdentityWithoutRunnerOrSudo(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
            $this->markTestSkipped('POSIX identity required.');
        }
        $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
        $other = null;
        foreach (['nobody', 'www-data', 'nginx', 'apache'] as $candidate) {
            $pw = @posix_getpwnam($candidate);
            if (is_array($pw) && (int) $pw['uid'] !== (int) posix_geteuid()) {
                $other = $candidate;
                break;
            }
        }
        if ($other === null || $me === '') {
            $this->markTestSkipped('No distinct local runtime candidate for negative health-check test.');
        }

        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $factory->provisionPrivilegedWorkspace();
        $config = $ctx['config'];
        $config['update']['runtime_user'] = $other;
        $config['update']['deploy_user'] = $me;
        $config['update']['health_check_runner'] = null;
        $config['update']['health_check_allow_sudo'] = false;

        $health = new HealthCheckService(
            $this->harness->root(),
            $factory->paths()->privilegedRoot(),
            $config
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('health_check_allow_sudo');
        $health->assertReady($config);
    }

    #[Group('sqlite')]
    public function testHealthCheckAssertReadyProbesEffectiveUid(): void
    {
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $health = new HealthCheckService(
            $this->harness->root(),
            $factory->paths()->privilegedRoot(),
            $ctx['config']
        );
        // Same-identity or CI runner/sudo: must execute --ready and accept matching uid.
        $health->assertReady($ctx['config']);
        $this->addToAssertionCount(1);
    }

    #[Group('sqlite')]
    public function testHealthCheckRejectsSetuidRunner(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
            $this->markTestSkipped('POSIX required.');
        }
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $factory->provisionPrivilegedWorkspace();

        $runner = sys_get_temp_dir() . '/secdesk-fake-setuid-runner-' . getmypid();
        file_put_contents($runner, "#!/bin/sh\nexit 0\n");
        chmod($runner, 04755);

        $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root');
        $other = null;
        foreach (['nobody', 'daemon', 'www-data'] as $candidate) {
            $pw = @posix_getpwnam($candidate);
            if (is_array($pw) && (int) $pw['uid'] !== (int) posix_geteuid()) {
                $other = $candidate;
                break;
            }
        }
        if ($other === null) {
            @unlink($runner);
            $this->markTestSkipped('No distinct runtime user for setuid rejection test.');
        }

        $config = $ctx['config'];
        $config['update']['runtime_user'] = $other;
        $config['update']['deploy_user'] = $me;
        $config['update']['health_check_runner'] = $runner;
        $config['update']['health_check_allow_sudo'] = false;

        $health = new HealthCheckService(
            $this->harness->root(),
            $factory->paths()->privilegedRoot(),
            $config
        );
        try {
            $health->buildReadyCommand(
                $factory->paths()->toolsRoot() . '/health-check.php',
                $other,
                $config
            );
            $this->fail('Expected setuid runner to be rejected.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('setuid', $e->getMessage());
        } finally {
            @unlink($runner);
        }
    }

    #[Group('sqlite')]
    public function testHealthCheckScopedSudoCommandUsesAbsolutePhp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
            $this->markTestSkipped('POSIX required.');
        }
        $php = PHP_BINARY;
        if (!str_starts_with($php, '/') || !is_file($php)) {
            $this->markTestSkipped('Absolute PHP_BINARY required for sudo command shape test.');
        }
        $ctx = $this->installWithBundle();
        $factory = new UpdateServiceFactory($this->harness->root(), $ctx['config'], $ctx['pdo']);
        $factory->provisionPrivilegedWorkspace();

        $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root');
        $other = null;
        foreach (['nobody', 'daemon', 'www-data'] as $candidate) {
            $pw = @posix_getpwnam($candidate);
            if (is_array($pw) && (int) $pw['uid'] !== (int) posix_geteuid()) {
                $other = $candidate;
                break;
            }
        }
        if ($other === null) {
            $this->markTestSkipped('No distinct runtime user.');
        }

        $config = $ctx['config'];
        $config['update']['runtime_user'] = $other;
        $config['update']['deploy_user'] = $me;
        $config['update']['health_check_runner'] = null;
        $config['update']['health_check_allow_sudo'] = true;
        $config['update']['health_check_php'] = $php;

        $health = new HealthCheckService(
            $this->harness->root(),
            $factory->paths()->privilegedRoot(),
            $config
        );
        $cmd = $health->buildReadyCommand(
            $factory->paths()->toolsRoot() . '/health-check.php',
            $other,
            $config
        );
        $this->assertSame(['sudo', '-n', '-u', $other, '--'], array_slice($cmd, 0, 5));
        $this->assertSame($php, $cmd[5]);
        $this->assertSame('--ready', $cmd[7]);
    }

    #[Group('sqlite')]
    public function testTwoConsecutiveApplyRollbackCyclesRestoreInventory(): void
    {
        $ctx = $this->installWithBundle(
            '0.1.0-alpha.3',
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        $root = $this->harness->root();
        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $expected = $this->manifestFiles($ctx['bundle']['manifest']);
        $engine = $root . '/resources/update/recovery-engine.php';
        $health = $root . '/resources/update/health-check.php';
        $engineHash = hash_file('sha256', $engine);
        $this->assertIsString($engineHash);
        $this->assertFileDoesNotExist($this->installedInventoryPath());

        for ($cycle = 1; $cycle <= 2; $cycle++) {
            $plan = $factory->planner()->prepareFromBundle(
                $ctx['config'],
                $ctx['bundle']['zip'],
                $ctx['bundle']['manifest'],
                $ctx['bundle']['signature'],
                'offline'
            );
            $applied = $factory->engine()->apply($ctx['config'], $plan);
            $this->assertSame('succeeded', $applied['status'], 'cycle ' . $cycle);
            $this->assertSame($expected, $this->readInstalledInventory());
            $this->assertFileExists($root . '/docs/UPDATE_MARKER.txt');
            $this->assertFileExists($root . '/resources/update/.uat-release-marker');
            $upgraded = $this->readConfigWithoutCache();
            $this->assertSame('0.1.0-alpha.3', $upgraded['app']['version']);

            $journal = $factory->state()->read();
            $recoveryPath = (string) ($journal['recovery_path'] ?? '');
            $metaRaw = file_get_contents($recoveryPath . '/meta.json');
            $this->assertIsString($metaRaw);
            /** @var array<string, mixed> $meta */
            $meta = json_decode($metaRaw, true);
            $this->assertIsArray($meta);
            $this->assertSame([], $meta['previous_files'] ?? null, 'cycle ' . $cycle . ' must not capture a stale inventory');
            $installedState = $meta['installed_inventory'] ?? null;
            $this->assertIsArray($installedState);
            $this->assertFalse($installedState['present'] ?? true);

            $rolled = $factory->rollback()->rollback(
                $ctx['config'],
                warnSubsequentChanges: true,
                confirmDestructive: true
            );
            $this->assertSame('rolled_back', $rolled['status'] ?? null, 'cycle ' . $cycle);
            $this->assertSame('absent', $rolled['inventory'] ?? null, 'cycle ' . $cycle);
            $this->assertSame('rolled_back', $factory->state()->read()['phase'] ?? null);
            $this->assertFileDoesNotExist($root . '/docs/UPDATE_MARKER.txt');
            $this->assertFileDoesNotExist($root . '/resources/update/.uat-release-marker');
            $this->assertFileDoesNotExist($this->installedInventoryPath());
            $this->assertFileExists($engine);
            $this->assertFileExists($health);
            $this->assertSame($engineHash, hash_file('sha256', $engine));
            $restored = $this->readConfigWithoutCache();
            $this->assertSame('0.1.0-alpha.2', $restored['app']['version']);
            $ctx['config'] = $restored;
            $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        }
    }

    #[Group('sqlite')]
    public function testCrashRecoveryRemovesIntroducedMarkersAndRestoresInventoryAbsence(): void
    {
        $ctx = $this->installWithBundle();
        $root = $this->harness->root();
        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $keep = $root . '/docs/preexisting-keep.txt';
        file_put_contents($keep, "keep-me\n");
        $backups = new \SecDesk\Update\BackupService(
            $root,
            $factory->paths()->backupRoot(),
            $factory->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $markerBody = "uat-crash\n";
        $marker = $root . '/resources/update/.uat-release-marker';
        $docsMarker = $root . '/docs/UPDATE_MARKER.txt';
        file_put_contents($marker, $markerBody);
        file_put_contents($docsMarker, "updated\n");
        $incoming = [
            'resources/update/.uat-release-marker' => hash('sha256', $markerBody),
            'docs/UPDATE_MARKER.txt' => hash('sha256', "updated\n"),
            'docs/preexisting-keep.txt' => hash('sha256', "keep-me\n"),
            'resources/update/recovery-engine.php' => str_repeat('ab', 32),
        ];
        file_put_contents(
            $this->installedInventoryPath(),
            json_encode($incoming, JSON_PRETTY_PRINT) . "\n"
        );
        $factory->state()->write([
            'phase' => 'health',
            'recovery_id' => $rp['id'],
            'recovery_path' => $rp['path'],
            'incoming_files' => $incoming,
            'from_version' => '0.1.0-alpha.2',
            'target_version' => '0.1.0-alpha.4',
        ]);

        $result = $factory->rollback()->recoverJournal($ctx['config']);
        $this->assertSame('rolled_back', $result['status'] ?? null);
        $this->assertSame('absent', $result['inventory'] ?? null);
        $this->assertSame('rolled_back', $factory->state()->read()['phase'] ?? null);
        $this->assertFileDoesNotExist($marker);
        $this->assertFileDoesNotExist($docsMarker);
        $this->assertFileDoesNotExist($this->installedInventoryPath());
        $this->assertSame("keep-me\n", file_get_contents($keep));
        $this->assertFileExists($root . '/resources/update/recovery-engine.php');
        $this->assertFileExists($root . '/resources/update/health-check.php');
    }

    #[Group('sqlite')]
    public function testRollbackReconcilesStaleSnapshottedInventory(): void
    {
        $ctx = $this->installWithBundle();
        $root = $this->harness->root();
        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $keep = $root . '/docs/preexisting-keep.txt';
        $keepBody = "keep-me\n";
        file_put_contents($keep, $keepBody);
        $markerBody = "stale-marker\n";
        $stale = [
            'docs/preexisting-keep.txt' => hash('sha256', $keepBody),
            'resources/update/.uat-release-marker' => hash('sha256', $markerBody),
            'docs/UPDATE_MARKER.txt' => hash('sha256', "stale-docs\n"),
        ];
        ksort($stale);
        file_put_contents(
            $this->installedInventoryPath(),
            json_encode($stale, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
        );
        $backups = new \SecDesk\Update\BackupService(
            $root,
            $factory->paths()->backupRoot(),
            $factory->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', $stale);
        $this->assertTrue($rp['meta']['installed_inventory']['present'] ?? false);
        file_put_contents($root . '/resources/update/.uat-release-marker', $markerBody);
        file_put_contents($root . '/docs/UPDATE_MARKER.txt', "stale-docs\n");
        $factory->state()->write([
            'phase' => 'applying',
            'recovery_id' => $rp['id'],
            'recovery_path' => $rp['path'],
            'incoming_files' => $stale,
            'from_version' => '0.1.0-alpha.2',
            'target_version' => '0.1.0-alpha.4',
        ]);

        $result = $factory->rollback()->recoverJournal($ctx['config']);
        $this->assertSame('rolled_back', $result['status'] ?? null);
        $this->assertSame('reconciled', $result['inventory'] ?? null);
        $this->assertFileDoesNotExist($root . '/resources/update/.uat-release-marker');
        $this->assertFileDoesNotExist($root . '/docs/UPDATE_MARKER.txt');
        $this->assertSame($keepBody, file_get_contents($keep));
        $restored = $this->readInstalledInventory();
        $this->assertSame(
            ['docs/preexisting-keep.txt' => hash('sha256', $keepBody)],
            $restored
        );
    }

    #[Group('sqlite')]
    public function testLegacyRecoveryPointDoesNotPreserveStaleInventoryEntries(): void
    {
        $ctx = $this->installWithBundle();
        $root = $this->harness->root();
        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $keep = $root . '/docs/preexisting-keep.txt';
        $keepBody = "legacy-keep\n";
        file_put_contents($keep, $keepBody);
        $backups = new \SecDesk\Update\BackupService(
            $root,
            $factory->paths()->backupRoot(),
            $factory->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $metaPath = $rp['path'] . '/meta.json';
        $metaRaw = file_get_contents($metaPath);
        $this->assertIsString($metaRaw);
        /** @var array<string, mixed> $meta */
        $meta = json_decode($metaRaw, true);
        unset($meta['installed_inventory']);
        $markerBody = "legacy-marker\n";
        $meta['previous_files'] = [
            'docs/preexisting-keep.txt' => hash('sha256', $keepBody),
            'resources/update/.uat-release-marker' => hash('sha256', $markerBody),
        ];
        file_put_contents(
            $metaPath,
            json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
        );
        file_put_contents($root . '/resources/update/.uat-release-marker', $markerBody);
        $factory->state()->write([
            'phase' => 'migrating',
            'recovery_id' => $rp['id'],
            'recovery_path' => $rp['path'],
            'incoming_files' => [
                'docs/preexisting-keep.txt' => hash('sha256', $keepBody),
                'resources/update/.uat-release-marker' => hash('sha256', $markerBody),
            ],
            'from_version' => '0.1.0-alpha.2',
            'target_version' => '0.1.0-alpha.4',
        ]);

        $result = $factory->rollback()->recoverJournal($ctx['config']);
        $this->assertSame('rolled_back', $result['status'] ?? null);
        $this->assertSame('reconciled', $result['inventory'] ?? null);
        $this->assertFileDoesNotExist($root . '/resources/update/.uat-release-marker');
        $this->assertSame($keepBody, file_get_contents($keep));
        $this->assertSame(
            ['docs/preexisting-keep.txt' => hash('sha256', $keepBody)],
            $this->readInstalledInventory()
        );
        $this->assertFileExists($root . '/resources/update/recovery-engine.php');
    }

    #[Group('sqlite')]
    public function testInventorySnapshotMismatchFailsClosed(): void
    {
        $ctx = $this->installWithBundle();
        $root = $this->harness->root();
        $factory = new UpdateServiceFactory($root, $ctx['config'], $ctx['pdo']);
        $this->provisionForTests($factory);
        $keep = $root . '/docs/preexisting-keep.txt';
        file_put_contents($keep, "still-here\n");
        $backups = new \SecDesk\Update\BackupService(
            $root,
            $factory->paths()->backupRoot(),
            $factory->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $metaPath = $rp['path'] . '/meta.json';
        $metaRaw = file_get_contents($metaPath);
        $this->assertIsString($metaRaw);
        /** @var array<string, mixed> $meta */
        $meta = json_decode($metaRaw, true);
        $meta['installed_inventory'] = [
            'present' => true,
            'sha256' => str_repeat('ab', 32),
        ];
        file_put_contents(
            $metaPath,
            json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
        );
        $factory->state()->write([
            'phase' => 'applying',
            'recovery_id' => $rp['id'],
            'recovery_path' => $rp['path'],
            'incoming_files' => [
                'docs/UPDATE_MARKER.txt' => hash('sha256', "nope\n"),
            ],
            'from_version' => '0.1.0-alpha.2',
            'target_version' => '0.1.0-alpha.4',
        ]);

        try {
            $factory->rollback()->recoverJournal($ctx['config']);
            $this->fail('Expected corrupt inventory snapshot to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('installed-inventory.json', strtolower($e->getMessage()));
        }
        $this->assertSame('manual_recovery', $factory->state()->read()['phase'] ?? null);
        $this->assertSame("still-here\n", file_get_contents($keep));
        $this->assertFileDoesNotExist($root . '/docs/UPDATE_MARKER.txt');
    }

    /**
     * config.php is require-cached for the process. Copy it to a fresh path to read the bytes just written.
     *
     * @return array<string, mixed>
     */
    private function readConfigWithoutCache(): array
    {
        $src = $this->harness->root() . '/config/config.php';
        $tmp = $this->harness->root() . '/storage/config-read-' . bin2hex(random_bytes(4)) . '.php';
        if (!copy($src, $tmp)) {
            $this->fail('Unable to copy config.php for assertion.');
        }
        try {
            /** @var mixed $config */
            $config = require $tmp;
        } finally {
            @unlink($tmp);
        }
        $this->assertIsArray($config);

        /** @var array<string, mixed> $config */
        return $config;
    }

    private function installedInventoryPath(): string
    {
        return $this->harness->root() . '/var/secdesk-update/installed-inventory.json';
    }

    /**
     * @return array<string, string>|null
     */
    private function readInstalledInventory(): ?array
    {
        $path = $this->installedInventoryPath();
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        $this->assertIsString($raw);
        $data = json_decode($raw, true);
        $this->assertIsArray($data);
        ksort($data);

        /** @var array<string, string> $data */
        return $data;
    }

    /**
     * @return array<string, string>
     */
    private function manifestFiles(string $manifestPath): array
    {
        $raw = file_get_contents($manifestPath);
        $this->assertIsString($raw);
        $data = json_decode($raw, true);
        $this->assertIsArray($data);
        $files = $data['files'] ?? null;
        $this->assertIsArray($files);
        ksort($files);

        /** @var array<string, string> $files */
        return $files;
    }
}
