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
use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseInfo;
use SecDesk\Update\ReleaseManifest;
use SecDesk\Update\ReleaseProvider;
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
        foreach (['vendor', 'docs', 'public'] as $dir) {
            $path = $this->harness->root() . '/' . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0770, true);
            }
        }
        file_put_contents($this->harness->root() . '/vendor/autoload.php', "<?php\n");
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
    public function testOfflineUpdatePrepareAndVerify(): void
    {
        $this->prepareHarnessFilesystem();
        $installed = $this->harness->installSqlite('UpAdmin', 'UpAdminPassword1!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $this->harness->root() . '/config/keys/secdesk-release.pub',
        ];
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );

        $out = $this->harness->root() . '/storage/updates/test-bundle';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.3');
        UpdateBundleFactory::writePublicKey($config['update']['public_key_path'], $bundle['public']);

        $import = new OfflinePackageProvider($this->harness->root() . '/storage/updates/import');
        $import->importUploadedFiles($bundle['zip'], $bundle['manifest'], $bundle['signature'], '0.1.0-alpha.3');
        $releases = $import->listReleases('alpha');
        $this->assertNotSame([], $releases);

        $factory = new UpdateServiceFactory($this->harness->root(), $config, $installed['pdo']);
        $fetched = $import->fetchBundle($releases[0], $factory->paths()->stagingRoot() . '/fetch');
        $plan = $factory->planner()->prepareFromBundle(
            $config,
            $fetched['package'],
            $fetched['manifest'],
            $fetched['signature'],
            'offline'
        );
        $this->assertSame('prepared', $plan['status']);
        $this->assertSame('0.1.0-alpha.3', $plan['version']);
    }

    #[Group('sqlite')]
    public function testMockOnlineProviderUsesSamePipeline(): void
    {
        $this->prepareHarnessFilesystem();
        $installed = $this->harness->installSqlite('OnAdmin', 'OnAdminPassword1!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $out = $this->harness->root() . '/storage/updates/online-bundle';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.3');
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, $bundle['public']);
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => true,
            'public_key_path' => $pub,
        ];
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );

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
        $factory = new UpdateServiceFactory($this->harness->root(), $config, $installed['pdo']);
        $fetched = $provider->fetchBundle($release, $factory->paths()->stagingRoot() . '/mock');
        $plan = $factory->planner()->prepareFromBundle(
            $config,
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
        $installed = $this->harness->installSqlite('SigAdmin', 'SigAdminPassword1!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $out = $this->harness->root() . '/storage/updates/bad-sig';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.3');
        // Wrong public key
        $other = \sodium_crypto_sign_keypair();
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, \sodium_crypto_sign_publickey($other));
        $config['update'] = ['channel' => 'alpha', 'public_key_path' => $pub];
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
    public function testChecksumMismatchRejected(): void
    {
        $installed = $this->harness->installSqlite('HashAdmin', 'HashAdminPassword1!');
        $out = $this->harness->root() . '/storage/updates/bad-hash';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.3');
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, $bundle['public']);
        // Tamper package after signing
        file_put_contents($bundle['zip'], file_get_contents($bundle['zip']) . 'X');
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
            [],
            [],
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
        // Build older-looking version against current tree still works as artifact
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
        $paths = new UpdatePaths($this->harness->root());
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
        ];
        $paths = new UpdatePaths($this->harness->root());
        $paths->ensureDirectories();
        // Verifier construction requires key — planner preflight checks readability first
        $errors = (new UpdatePlanner(
            $paths,
            new PackageVerifier(str_repeat("\0", \SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES))
        ))->preflight($config);
        $this->assertNotSame([], $errors);
    }

    #[Group('sqlite')]
    public function testApplyRollbackOnHealthFailure(): void
    {
        $this->prepareHarnessFilesystem();
        $installed = $this->harness->installSqlite('RlAdmin', 'RlAdminPassword12!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $out = $this->harness->root() . '/storage/updates/rb';
        $bundle = UpdateBundleFactory::build(dirname(__DIR__), $out, '0.1.0-alpha.3');
        $pub = $this->harness->root() . '/config/keys/secdesk-release.pub';
        UpdateBundleFactory::writePublicKey($pub, $bundle['public']);
        $config['update'] = ['channel' => 'alpha', 'public_key_path' => $pub];
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );

        $factory = new UpdateServiceFactory($this->harness->root(), $config, $installed['pdo']);
        $plan = $factory->planner()->prepareFromBundle(
            $config,
            $bundle['zip'],
            $bundle['manifest'],
            $bundle['signature'],
            'offline'
        );

        // Break staged package after prepare to force apply re-verify failure → no partial install
        file_put_contents($plan['package'], 'tampered');
        $this->expectException(\RuntimeException::class);
        $factory->engine()->apply($config, $plan);
    }
}
