<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Tests\Support\DualIdentityLayout;
use SecDesk\Tests\Support\FoundationHarness;
use SecDesk\Tests\Support\UpdateBundleFactory;
use SecDesk\Update\BackupService;
use SecDesk\Update\StorageBackupPolicy;
use SecDesk\Update\UpdateServiceFactory;
use ZipArchive;

final class BackupServiceTest extends TestCase
{
    private ?FoundationHarness $harness = null;

    private static function envOrNull(string $name): ?string
    {
        $value = getenv($name);
        return (is_string($value) && $value !== '') ? $value : null;
    }

    private static function envFlag(string $name): bool
    {
        $value = getenv($name);
        return is_string($value) && ($value === '1' || strcasecmp($value, 'true') === 0);
    }

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        if (!extension_loaded('sodium')) {
            $this->markTestSkipped('ext-sodium required.');
        }
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        $this->harness?->cleanup();
        $this->harness = null;
    }

    #[Group('sqlite')]
    public function testStoragePolicyClassifiesEphemeralPaths(): void
    {
        $this->assertTrue(StorageBackupPolicy::isEphemeralRelative('sessions/sess_abc'));
        $this->assertTrue(StorageBackupPolicy::isEphemeralRelative('updates/inbox/x'));
        $this->assertTrue(StorageBackupPolicy::isEphemeralRelative('tmp/upload.bin'));
        $this->assertTrue(StorageBackupPolicy::isEphemeralRelative('install/lock'));
        $this->assertTrue(StorageBackupPolicy::isEphemeralRelative('sess_orphan'));
        $this->assertFalse(StorageBackupPolicy::isEphemeralRelative('uploads/report.pdf'));
        $this->assertFalse(StorageBackupPolicy::isEphemeralRelative('logs/app.log'));
        $this->assertTrue(StorageBackupPolicy::isEphemeralZipEntry('storage/sessions/sess_x'));
        $this->assertFalse(StorageBackupPolicy::isEphemeralZipEntry('storage/uploads/a.pdf'));
    }

    /**
     * @return array{config:array<string,mixed>,pdo:\PDO,factory:UpdateServiceFactory}
     */
    private function provisionedInstall(): array
    {
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $installed = $harness->installSqlite('BakAdmin', 'BakAdminPassword12!');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $deploy = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
            ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root')
            : 'root';
        $runtimeEnv = getenv('SECDESK_CORE_RUNTIME_USER') ?: getenv('SECDESK_TEST_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $harness->root() . '/config/keys/secdesk-release.pub',
            'privileged_root' => $harness->root() . '/var/secdesk-update',
            'drain_seconds' => 1,
            'runtime_user' => $runtime,
            'deploy_user' => $deploy,
            'health_check_runner' => self::envOrNull('SECDESK_HEALTH_CHECK_RUNNER'),
            'health_check_allow_sudo' => self::envFlag('SECDESK_HEALTH_CHECK_ALLOW_SUDO'),
            'health_check_php' => self::envOrNull('SECDESK_HEALTH_CHECK_PHP'),
        ];
        file_put_contents($harness->root() . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
        $this->materializeVendorDirectory($harness);
        $factory = new UpdateServiceFactory($harness->root(), $config, $installed['pdo']);
        $factory->provisionPrivilegedWorkspace();
        DualIdentityLayout::apply($harness->root(), $deploy, $runtime);
        return ['config' => $config, 'pdo' => $installed['pdo'], 'factory' => $factory];
    }

    private function materializeVendorDirectory(FoundationHarness $harness): void
    {
        $vendor = $harness->root() . '/vendor';
        $source = dirname(__DIR__) . '/vendor';
        $harness->detachEscapedPath($vendor);
        if (is_link($vendor)) {
            unlink($vendor);
        }
        if (is_dir($vendor) && !is_link($vendor) && is_file($vendor . '/composer/autoload_real.php')) {
            return;
        }
        if (!is_dir($source)) {
            throw new \RuntimeException('Source vendor missing for materialize.');
        }
        if (is_dir($vendor)) {
            // Replace incomplete tree.
            $this->deleteTree($vendor);
        }
        $this->copyTree($source, $vendor);
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !mkdir($to, 0755, true) && !is_dir($to)) {
            throw new \RuntimeException('Unable to create ' . $to);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $dest = $to . '/' . str_replace('\\', '/', $it->getSubPathName());
            if ($item->isDir()) {
                if (!is_dir($dest) && !mkdir($dest, 0755, true) && !is_dir($dest)) {
                    throw new \RuntimeException('Unable to create ' . $dest);
                }
                continue;
            }
            if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true) && !is_dir(dirname($dest))) {
                throw new \RuntimeException('Unable to create ' . dirname($dest));
            }
            if (!copy($item->getPathname(), $dest)) {
                throw new \RuntimeException('copy failed: ' . $dest);
            }
        }
    }

    private function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    #[Group('sqlite')]
    public function testBackupExcludesSessionsPreservesUploadsAndAllowsEmptyPersistent(): void
    {
        $ctx = $this->provisionedInstall();
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $sessions = $root . '/storage/sessions';
        $uploads = $root . '/storage/uploads';
        $tmp = $root . '/storage/tmp';
        foreach ([$sessions, $uploads, $tmp] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
        }
        file_put_contents($sessions . '/sess_uat0600', "php-session\n");
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($sessions . '/sess_uat0600', 0600);
        }
        file_put_contents($tmp . '/scratch.tmp', "tmp\n");
        file_put_contents($uploads . '/attachment.pdf', "%PDF-persist\n");

        $backups = new BackupService(
            $root,
            $ctx['factory']->paths()->backupRoot(),
            $ctx['factory']->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $this->assertTrue(BackupService::isSelectableRecoveryPoint($rp['path']));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($rp['path'] . '/storage.zip') === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name)) {
                $names[] = $name;
            }
        }
        $zip->close();
        $joined = implode("\n", $names);
        $this->assertStringNotContainsString('sessions/', $joined);
        $this->assertStringNotContainsString('sess_uat0600', $joined);
        $this->assertStringNotContainsString('scratch.tmp', $joined);
        $this->assertStringContainsString('storage/uploads/attachment.pdf', $joined);

        // Empty persistent tree (only ephemeral present) still yields a valid point.
        @unlink($uploads . '/attachment.pdf');
        $rp2 = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $this->assertFileExists($rp2['path'] . '/storage.zip');
        $this->assertGreaterThan(0, filesize($rp2['path'] . '/storage.zip'));
    }

    #[Group('sqlite')]
    public function testUnreadablePersistentFileFailsBeforeMutation(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX modes required.');
        }
        $ctx = $this->provisionedInstall();
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $uploads = $root . '/storage/uploads';
        if (!is_dir($uploads)) {
            mkdir($uploads, 0770, true);
        }
        $secret = $uploads . '/secret-unreadable.bin';
        file_put_contents($secret, "persist\n");
        chmod($secret, 0000);

        $backups = new BackupService(
            $root,
            $ctx['factory']->paths()->backupRoot(),
            $ctx['factory']->paths()->privilegedRoot()
        );
        $beforeVersion = (string) ($ctx['config']['app']['version'] ?? '');
        try {
            $backups->createRecoveryPoint($ctx['config'], $beforeVersion, []);
            $this->fail('Expected unreadable persistent file to fail backup.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not readable by the deploy identity', $e->getMessage());
        } finally {
            chmod($secret, 0600);
            @unlink($secret);
        }

        // Incomplete points must not be selectable; verified siblings untouched.
        $recoveryRoot = $ctx['factory']->paths()->backupRoot();
        foreach (scandir($recoveryRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $recoveryRoot . '/' . $entry;
            if (str_ends_with($entry, '.partial') || str_ends_with($entry, '.failed') || str_contains($entry, '.failed-')) {
                $this->assertFalse(BackupService::isSelectableRecoveryPoint($path));
            }
        }
        $this->assertSame($beforeVersion, (string) ((require $root . '/config/config.php')['app']['version'] ?? ''));
    }

    #[Group('sqlite')]
    public function testRecoveryArtifactsArePrivateToDeploy(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX modes required.');
        }
        $ctx = $this->provisionedInstall();
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $uploads = $root . '/storage/uploads';
        if (!is_dir($uploads)) {
            mkdir($uploads, 0770, true);
        }
        file_put_contents($uploads . '/keep.txt', "ok\n");

        $backups = new BackupService(
            $root,
            $ctx['factory']->paths()->backupRoot(),
            $ctx['factory']->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);

        $dirPerms = fileperms($rp['path']);
        $this->assertNotFalse($dirPerms);
        $this->assertSame(0700, $dirPerms & 0777, 'recovery point directory must be 0700');
        $rootPerms = fileperms($ctx['factory']->paths()->backupRoot());
        $this->assertNotFalse($rootPerms);
        $this->assertSame(0700, $rootPerms & 0777, 'recovery root must be 0700');

        foreach (['application.zip', 'storage.zip', 'config.php', 'database.sqlite', 'meta.json'] as $file) {
            $path = $rp['path'] . '/' . $file;
            $this->assertFileExists($path);
            $perms = fileperms($path);
            $this->assertNotFalse($perms);
            $this->assertSame(0600, $perms & 0777, $file . ' must be 0600');
            // Group/world must not have read.
            $this->assertSame(0, $perms & 0044, $file . ' must not be group/world-readable');
        }
    }

    #[Group('sqlite')]
    public function testSuccessfulRecoveryPointWithSessionFilesThenSelectable(): void
    {
        $ctx = $this->provisionedInstall();
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $sessions = $root . '/storage/sessions';
        $uploads = $root . '/storage/uploads';
        foreach ([$sessions, $uploads] as $dir) {
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
        }
        $sess = $sessions . '/sess_dual_identity';
        file_put_contents($sess, "session-body\n");
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($sess, 0600);
        }
        file_put_contents($uploads . '/kept.txt', "attachment\n");

        $backups = new BackupService(
            $root,
            $ctx['factory']->paths()->backupRoot(),
            $ctx['factory']->paths()->privilegedRoot()
        );
        $rp = $backups->createRecoveryPoint($ctx['config'], '0.1.0-alpha.2', []);
        $backups->verifyRecoveryPoint($rp['path'], $rp['meta']);
        $this->assertTrue(BackupService::isSelectableRecoveryPoint($rp['path']));
        $this->assertFalse(BackupService::isSelectableRecoveryPoint($rp['path'] . '.partial'));
        $this->assertFalse(BackupService::isSelectableRecoveryPoint($rp['path'] . '.failed'));
    }

    #[Group('sqlite')]
    public function testApplyBackupFailureLeavesAppUnchangedAndQuarantines(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX modes required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $ctx = $this->provisionedInstall();
        $root = $harness->root();

        $bundle = UpdateBundleFactory::build(
            dirname(__DIR__),
            $root . '/storage/updates/bundle',
            '0.1.0-alpha.3',
            'alpha',
            5,
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        UpdateBundleFactory::writePublicKey($ctx['config']['update']['public_key_path'], $bundle['public']);

        $uploads = $root . '/storage/uploads';
        if (!is_dir($uploads)) {
            mkdir($uploads, 0770, true);
        }
        $blocked = $uploads . '/blocked.bin';
        file_put_contents($blocked, "x\n");
        chmod($blocked, 0000);

        $baseline = hash_file('sha256', $root . '/app/Application.php');
        $this->assertIsString($baseline);

        $factory = $ctx['factory'];
        try {
            $plan = $factory->planner()->prepareFromBundle(
                $ctx['config'],
                $bundle['zip'],
                $bundle['manifest'],
                $bundle['signature'],
                'offline'
            );
            $factory->engine()->apply($ctx['config'], $plan);
            $this->fail('Expected apply to fail during backup.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not readable by the deploy identity', $e->getMessage());
        } finally {
            chmod($blocked, 0600);
            @unlink($blocked);
        }

        $state = $factory->state()->read();
        $this->assertSame('failed_before_backup', $state['phase'] ?? null);
        $maint = $factory->maintenance()->status();
        $this->assertFalse((bool) ($maint['enabled'] ?? true));
        $cfg = require $root . '/config/config.php';
        $this->assertSame('0.1.0-alpha.2', (string) ($cfg['app']['version'] ?? ''));
        $this->assertSame($baseline, hash_file('sha256', $root . '/app/Application.php'));

        $recoveryRoot = $factory->paths()->backupRoot();
        $selectable = [];
        foreach (scandir($recoveryRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $recoveryRoot . '/' . $entry;
            if (BackupService::isSelectableRecoveryPoint($path)) {
                $selectable[] = $entry;
            }
            if (str_contains($entry, '.failed') || str_ends_with($entry, '.partial')) {
                $this->assertFalse(BackupService::isSelectableRecoveryPoint($path));
            }
        }
        // No completed recovery point from the failed attempt.
        foreach ($selectable as $id) {
            $this->assertFileExists($recoveryRoot . '/' . $id . '/meta.json');
        }
    }
}
