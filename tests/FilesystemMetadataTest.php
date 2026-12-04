<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Tests\Support\DualIdentityLayout;
use SecDesk\Tests\Support\FoundationHarness;
use SecDesk\Tests\Support\UpdateBundleFactory;
use SecDesk\Update\BackupService;
use SecDesk\Update\FilesystemMetadata;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\WebStatusStore;

final class FilesystemMetadataTest extends TestCase
{
    private ?FoundationHarness $harness = null;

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
    public function testCaptureAndRestorePreservesGroupMode(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_getpwuid')) {
            $this->markTestSkipped('POSIX required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $installed = $harness->installSqlite('MetaAdmin', 'MetaAdminPassword12!');
        $deploy = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root');
        $runtimeEnv = getenv('SECDESK_TEST_RUNTIME_USER') ?: getenv('SECDESK_CORE_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $root . '/config/keys/secdesk-release.pub',
            'privileged_root' => $root . '/var/secdesk-update',
            'drain_seconds' => 1,
            'runtime_user' => $runtime,
            'deploy_user' => $deploy,
        ];
        file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
        // FoundationHarness usually symlinks vendor/; capture skips symlinks. Seed a tiny real
        // vendor tree so scoped capture (dir + autoload entrypoints only) is exercised.
        $vendor = $root . '/vendor';
        if (is_link($vendor)) {
            unlink($vendor);
        }
        if (!is_dir($vendor . '/composer')) {
            mkdir($vendor . '/composer', 0755, true);
        }
        file_put_contents($vendor . '/autoload.php', "<?php\n");
        file_put_contents($vendor . '/composer/autoload_real.php', "<?php\n");
        file_put_contents($vendor . '/composer/noise-not-captured.php', "<?php\n");
        DualIdentityLayout::apply($root, $deploy, $runtime);

        $meta = new FilesystemMetadata();
        $map = $meta->captureProject($root, $config);
        $this->assertArrayHasKey('public/index.php', $map);
        $this->assertArrayHasKey('config/config.php', $map);
        $this->assertFalse($map['public/index.php']['is_dir']);
        // Real vendor fixture above: scoped capture keeps dir + autoload entrypoints only.
        $this->assertArrayHasKey('vendor', $map);
        $this->assertTrue($map['vendor']['is_dir']);
        $this->assertArrayHasKey('vendor/autoload.php', $map);
        $this->assertArrayHasKey('vendor/composer/autoload_real.php', $map);
        $this->assertArrayNotHasKey('vendor/composer/noise-not-captured.php', $map);
        $vendorFileEntries = 0;
        foreach (array_keys($map) as $rel) {
            if (is_string($rel) && str_starts_with($rel, 'vendor/') && empty($map[$rel]['is_dir'])) {
                $vendorFileEntries++;
            }
        }
        $this->assertLessThanOrEqual(8, $vendorFileEntries);

        // Simulate umask damage after zip extract.
        $index = $root . '/public/index.php';
        chmod($index, 0600);
        if (function_exists('posix_getpwnam') && $runtime !== $deploy) {
            $pw = posix_getpwnam($deploy);
            if (is_array($pw)) {
                @chgrp($index, (int) $pw['gid']);
            }
        }
        $meta->applyMap($root, ['public/index.php' => $map['public/index.php']]);
        $perms = fileperms($index);
        $this->assertNotFalse($perms);
        $this->assertSame($map['public/index.php']['mode'] & 0777, $perms & 0777);
        if ($map['public/index.php']['gid'] !== null) {
            $this->assertSame($map['public/index.php']['gid'], filegroup($index));
        }
        $this->assertTrue(is_readable($index));
    }

    #[Group('sqlite')]
    public function testRecoveryPointStoresFsMetadataAndRollbackSyncsMirror(): void
    {
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $installed = $harness->installSqlite('FsAdmin', 'FsAdminPassword12!');
        $deploy = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root')
            : 'root';
        $runtimeEnv = getenv('SECDESK_CORE_RUNTIME_USER') ?: getenv('SECDESK_TEST_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        $runner = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        $allow = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $root . '/config/keys/secdesk-release.pub',
            'privileged_root' => $root . '/var/secdesk-update',
            'drain_seconds' => 1,
            'runtime_user' => $runtime,
            'deploy_user' => $deploy,
            'health_check_runner' => (is_string($runner) && $runner !== '') ? $runner : null,
            'health_check_allow_sudo' => is_string($allow)
                && ($allow === '1' || strcasecmp($allow, 'true') === 0),
            'health_check_php' => (static function (): ?string {
                $php = getenv('SECDESK_HEALTH_CHECK_PHP');
                return (is_string($php) && $php !== '') ? $php : null;
            })(),
        ];
        file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
        $this->materializeVendor($root);
        $factory = new UpdateServiceFactory($root, $config, $installed['pdo']);
        $factory->provisionPrivilegedWorkspace();
        DualIdentityLayout::apply($root, $deploy, $runtime);

        if ($runtime !== $deploy && PHP_OS_FAMILY !== 'Windows') {
            $hasRunner = is_string($runner) && $runner !== '' && is_executable($runner);
            $hasAllow = is_string($allow) && ($allow === '1' || strcasecmp($allow, 'true') === 0);
            if (!$hasRunner && !$hasAllow) {
                $this->markTestSkipped('Cross-identity health check runner/sudo required.');
            }
        }

        $backups = new BackupService($root, $factory->paths()->backupRoot(), $factory->paths()->privilegedRoot());
        $rp = $backups->createRecoveryPoint($config, '0.1.0-alpha.2', []);
        $this->assertIsArray($rp['meta']['fs_metadata'] ?? null);
        $this->assertArrayHasKey('public/index.php', $rp['meta']['fs_metadata']);

        $bundle = UpdateBundleFactory::build(
            dirname(__DIR__),
            $root . '/storage/updates/bundle',
            '0.1.0-alpha.3',
            'alpha',
            5,
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        UpdateBundleFactory::writePublicKey($config['update']['public_key_path'], $bundle['public']);
        $plan = $factory->planner()->prepareFromBundle(
            $config,
            $bundle['zip'],
            $bundle['manifest'],
            $bundle['signature'],
            'offline'
        );
        $factory->engine()->apply($config, $plan);
        $mirror = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
        $this->assertSame('succeeded', $mirror['phase'] ?? null);

        // Damage permissions as umask would after a naive zip extract, then rollback.
        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($root . '/public/index.php', 0600);
        }

        $result = $factory->rollback()->rollback($config, warnSubsequentChanges: true, confirmDestructive: true);
        $this->assertSame('rolled_back', $result['status'] ?? null);
        $this->assertSame('0.1.0-alpha.2', $result['restored_version'] ?? null);

        $journal = $factory->state()->read();
        $this->assertSame('rolled_back', $journal['phase'] ?? null);
        $mirrorAfter = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
        $this->assertSame('rolled_back', $mirrorAfter['phase'] ?? null, 'Admin mirror must follow journal');

        $this->assertTrue(is_readable($root . '/public/index.php'));
        if (PHP_OS_FAMILY !== 'Windows' && $runtime !== $deploy && function_exists('posix_getpwnam')) {
            $pw = posix_getpwnam($runtime);
            if (is_array($pw)) {
                $this->assertSame((int) $pw['gid'], (int) filegroup($root . '/public/index.php'));
            }
        }
        $maint = $factory->maintenance()->status();
        $this->assertFalse((bool) ($maint['enabled'] ?? true));
    }

    #[Group('sqlite')]
    public function testAclCaptureAndRestoreRoundTrip(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
            $this->markTestSkipped('POSIX required.');
        }
        $lines = [];
        $code = 1;
        exec('command -v setfacl 2>/dev/null', $lines, $code);
        if ($code !== 0) {
            $this->markTestSkipped('setfacl required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $public = $root . '/public';
        // FoundationHarness already seeds public/; create only when missing (no mkdir warning).
        if (!is_dir($public) && !mkdir($public, 0755, true) && !is_dir($public)) {
            $this->fail('Unable to create public directory for ACL test');
        }
        $this->assertDirectoryExists($public);
        $index = $public . '/index.php';
        file_put_contents($index, "<?php\n");
        chmod($index, 0640);
        $aclUser = getenv('SECDESK_TEST_ACL_USER') ?: (function_exists('posix_getpwuid')
            ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '')
            : '');
        if ($aclUser === '') {
            $this->markTestSkipped('No ACL user.');
        }
        // Named user ACL entry (Caddy-like); self-user is fine for round-trip coverage.
        exec('setfacl -m ' . escapeshellarg('u:' . $aclUser . ':r') . ' ' . escapeshellarg($index), $out, $aclCode);
        if ($aclCode !== 0) {
            $this->markTestSkipped('setfacl -m failed in harness.');
        }
        $meta = new FilesystemMetadata();
        $entry = $meta->captureEntry($index);
        $this->assertNotNull($entry);
        $this->assertNotNull($entry['acl']);
        $this->assertStringContainsString('user:' . $aclUser . ':', (string) $entry['acl']);
        // Strip ACL then restore from capture.
        exec('setfacl -b ' . escapeshellarg($index));
        chmod($index, 0600);
        $meta->applyMap($root, ['public/index.php' => $entry]);
        $after = [];
        exec('getfacl -p ' . escapeshellarg($index) . ' 2>/dev/null', $after, $getCode);
        $this->assertSame(0, $getCode);
        $this->assertStringContainsString('user:' . $aclUser . ':', implode("\n", $after));
        $perms = fileperms($index);
        $this->assertNotFalse($perms);
        $this->assertSame($entry['mode'] & 0777, $perms & 0777);
    }

    #[Group('sqlite')]
    public function testChmodFailureIsNotIgnored(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $public = $root . '/public';
        // FoundationHarness already seeds public/; create only when missing (no mkdir warning).
        if (!is_dir($public) && !mkdir($public, 0755, true) && !is_dir($public)) {
            $this->fail('Unable to create public directory for chmod-failure test');
        }
        $this->assertDirectoryExists($public);
        file_put_contents($public . '/index.php', "<?php\n");
        $meta = new FilesystemMetadata();
        $this->expectException(\RuntimeException::class);
        $euid = function_exists('posix_geteuid') ? (int) posix_geteuid() : -1;
        if ($euid === 0) {
            // Root can chgrp freely — force fail-closed via invalid ACL text / setfacl.
            $lines = [];
            $code = 1;
            exec('command -v setfacl 2>/dev/null', $lines, $code);
            if ($code !== 0) {
                $this->markTestSkipped('setfacl required for root fail-closed coverage.');
            }
            $meta->applyMap($root, [
                'public/index.php' => [
                    'mode' => 0640,
                    'uid' => null,
                    'gid' => null,
                    'acl' => "invalid-acl-entry\n",
                    'is_dir' => false,
                ],
            ]);
            return;
        }
        // Non-root cannot chgrp to an arbitrary foreign gid — must fail closed.
        $meta->applyMap($root, [
            'public/index.php' => [
                'mode' => 0640,
                'uid' => null,
                'gid' => 1,
                'acl' => null,
                'is_dir' => false,
            ],
        ]);
    }

    #[Group('sqlite')]
    public function testFailedHealthCheckPreventsFalseRollbackSuccess(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permission poison required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $root = $harness->root();
        $installed = $harness->installSqlite('FailHcAdmin', 'FailHcAdminPassword12!');
        $deploy = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'root')
            : 'root';
        $runtimeEnv = getenv('SECDESK_CORE_RUNTIME_USER') ?: getenv('SECDESK_TEST_RUNTIME_USER');
        $runtime = (is_string($runtimeEnv) && $runtimeEnv !== '') ? $runtimeEnv : $deploy;
        $runner = getenv('SECDESK_HEALTH_CHECK_RUNNER');
        $allow = getenv('SECDESK_HEALTH_CHECK_ALLOW_SUDO');
        $config = $installed['config'];
        $config['app']['version'] = '0.1.0-alpha.2';
        $config['update'] = [
            'channel' => 'alpha',
            'online_enabled' => false,
            'public_key_path' => $root . '/config/keys/secdesk-release.pub',
            'privileged_root' => $root . '/var/secdesk-update',
            'drain_seconds' => 1,
            'runtime_user' => $runtime,
            'deploy_user' => $deploy,
            'health_check_runner' => (is_string($runner) && $runner !== '') ? $runner : null,
            'health_check_allow_sudo' => is_string($allow)
                && ($allow === '1' || strcasecmp($allow, 'true') === 0),
            'health_check_php' => (static function (): ?string {
                $php = getenv('SECDESK_HEALTH_CHECK_PHP');
                return (is_string($php) && $php !== '') ? $php : null;
            })(),
        ];
        file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
        $this->materializeVendor($root);
        $factory = new UpdateServiceFactory($root, $config, $installed['pdo']);
        $factory->provisionPrivilegedWorkspace();
        DualIdentityLayout::apply($root, $deploy, $runtime);

        if ($runtime !== $deploy) {
            $hasRunner = is_string($runner) && $runner !== '' && is_executable($runner);
            $hasAllow = is_string($allow) && ($allow === '1' || strcasecmp($allow, 'true') === 0);
            if (!$hasRunner && !$hasAllow) {
                $this->markTestSkipped('Cross-identity health check runner/sudo required.');
            }
        }

        $backups = new BackupService($root, $factory->paths()->backupRoot(), $factory->paths()->privilegedRoot());
        $rp = $backups->createRecoveryPoint($config, '0.1.0-alpha.2', []);
        $metaPath = $rp['path'] . '/meta.json';
        $meta = json_decode((string) file_get_contents($metaPath), true);
        $this->assertIsArray($meta);
        $this->assertIsArray($meta['fs_metadata'] ?? null);
        // Poison restored front-controller so runtime health check must fail (AlmaLinux class of bug).
        // 0000 is unreadable even to the owner — mirrors deploy:deploy 0640 when runtime differs.
        $meta['fs_metadata']['public/index.php'] = [
            'mode' => 0000,
            'uid' => null,
            'gid' => null,
            'acl' => null,
            'is_dir' => false,
        ];
        file_put_contents(
            $metaPath,
            json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n"
        );

        $bundle = UpdateBundleFactory::build(
            dirname(__DIR__),
            $root . '/storage/updates/bundle',
            '0.1.0-alpha.3',
            'alpha',
            5,
            UpdateBundleFactory::successfulMarkerFiles('0.1.0-alpha.3')
        );
        UpdateBundleFactory::writePublicKey($config['update']['public_key_path'], $bundle['public']);
        $plan = $factory->planner()->prepareFromBundle(
            $config,
            $bundle['zip'],
            $bundle['manifest'],
            $bundle['signature'],
            'offline'
        );
        $factory->engine()->apply($config, $plan);

        // Point journal at poisoned recovery point (apply created its own RP; replace path/id).
        $journal = $factory->state()->read();
        $journal['recovery_id'] = $rp['id'];
        $journal['recovery_path'] = $rp['path'];
        $factory->state()->write($journal);

        try {
            $factory->rollback()->rollback($config, warnSubsequentChanges: true, confirmDestructive: true);
            $this->fail('Rollback must not report success when runtime health check fails');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Recovery engine failed', $e->getMessage());
        }
        $journalAfter = $factory->state()->read();
        $this->assertSame('manual_recovery', $journalAfter['phase'] ?? null);
        $mirrorAfter = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
        $this->assertSame('manual_recovery', $mirrorAfter['phase'] ?? null);
        $maint = $factory->maintenance()->status();
        $this->assertTrue((bool) ($maint['enabled'] ?? false));
        $this->assertDirectoryExists($rp['path']);
    }

    #[Group('sqlite')]
    public function testRestrictiveUmaskDirectoryBecomesRuntimeTraversable(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            $this->markTestSkipped('POSIX required.');
        }
        $harness = $this->harness;
        $this->assertNotNull($harness);
        $name = (string) (posix_getpwuid((int) posix_geteuid())['name'] ?? '');
        $this->assertNotSame('', $name);
        // Use a fresh path: the real Views/networks tree is already copied into the harness.
        $relative = 'app/Views/umask-repair-probe';
        $dir = $harness->root() . '/' . $relative;
        if (is_dir($dir)) {
            $this->fail('probe directory must not already exist');
        }
        $previous = umask(0077);
        try {
            if (!mkdir($dir, 0750, true) && !is_dir($dir)) {
                $this->fail('mkdir failed');
            }
            clearstatcache(true, $dir);
            $this->assertSame(0700, fileperms($dir) & 0777);
            (new FilesystemMetadata())->ensureRuntimeDirectory($dir, $relative, [
                'update' => ['runtime_user' => $name],
            ]);
            clearstatcache(true, $dir);
            $this->assertSame(0750, fileperms($dir) & 0777);
        } finally {
            umask($previous);
        }
    }

    private function materializeVendor(string $root): void
    {
        $vendor = $root . '/vendor';
        $source = dirname(__DIR__) . '/vendor';
        if (is_link($vendor)) {
            unlink($vendor);
        }
        if (is_dir($vendor) && is_file($vendor . '/composer/autoload_real.php')) {
            return;
        }
        if (!is_dir($source)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $dest = $vendor . '/' . str_replace('\\', '/', $it->getSubPathName());
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0755, true);
                }
                continue;
            }
            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0755, true);
            }
            copy($item->getPathname(), $dest);
        }
    }
}
