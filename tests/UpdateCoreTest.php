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
use SecDesk\Update\PrivilegedWorkspace;
use SecDesk\Update\UpdatePaths;
use SecDesk\Update\UpdatePlanner;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\VersionComparator;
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
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $pub,
            'privileged_root' => $this->harness->root() . '/var/secdesk-update',
            'drain_seconds' => 1,
            // Containment: parents must not be writable by runtime. Use nobody so harness /var owned
            // by the process user is not treated as a runtime-writable parent. Dual-identity CI users
            // stay in UpdateIdentityLinuxTest only.
            'runtime_user' => (string) (getenv('SECDESK_CORE_RUNTIME_USER') ?: 'nobody'),
            'deploy_user' => (function_exists('posix_getpwuid') && function_exists('posix_geteuid')
                ? ((string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root'))
                : 'root'),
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
        // nobody must traverse the harness and execute tools (no group/world write).
        @chmod($this->harness->root(), 0755);
        @chmod($this->harness->root() . '/var', 0755);
        $tools = $factory->paths()->toolsRoot();
        @chmod($factory->paths()->privilegedRoot(), 0751);
        @chmod($tools, 0751);
        @chmod($tools . '/health-check.php', 0755);
        @chmod($tools . '/recovery-engine.php', 0755);
        @chmod($this->harness->root() . '/config', 0755);
        @chmod($this->harness->root() . '/config/config.php', 0644);
        // Nested app/Database etc. must be world-traversable for nobody health (same LEAVES trap).
        foreach (['app', 'public', 'database', 'vendor', 'bin', 'lang'] as $tree) {
            $this->chmodTreeReadable($this->harness->root() . '/' . $tree);
        }
        // nobody health opens SQLite with WAL — needs traverse+write on storage/database.
        $storage = $this->harness->root() . '/storage';
        if (PHP_OS_FAMILY !== 'Windows') {
            exec('chmod -R a+rwX ' . escapeshellarg($storage) . ' 2>/dev/null');
        } else {
            @chmod($storage, 0777);
            @chmod($storage . '/database', 0777);
            @chmod($storage . '/logs', 0777);
        }
    }

    private function chmodTreeReadable(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        // SELF_FIRST is required: default LEAVES_ONLY skips directories, leaving nested
        // vendor/composer at 0770 so nobody cannot traverse to autoload_real.php.
        @chmod($path, 0755);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            @chmod($item->getPathname(), $item->isDir() ? 0755 : 0644);
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            // Belt-and-suspenders for umask/ACL oddities on CI runners.
            exec('chmod -R a+rX ' . escapeshellarg($path) . ' 2>/dev/null');
        }
    }

    /**
     * Backup/apply refuse symlink vendor trees; materialize a real composer vendor copy.
     */
    private function materializeVendorDirectory(): void
    {
        $vendor = $this->harness->root() . '/vendor';
        $source = dirname(__DIR__) . '/vendor';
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
                @chmod($dest, 0644);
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
        /** @var array<string,mixed> $config */
        $config = require $this->harness->root() . '/config/config.php';
        $this->assertSame('0.1.0-alpha.3', $config['app']['version']);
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
}
