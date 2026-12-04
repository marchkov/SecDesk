<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Repositories\UpdateRepository;

/**
 * Privileged installation pipeline shared by online and offline sources.
 */
final class UpdateEngine
{
    /** @var array<string, mixed>|null */
    private ?array $installConfig = null;

    /** @var list<string> */
    private const MANAGED_TOP_LEVEL = [
        'app',
        'bin',
        'database',
        'docs',
        'lang',
        'resources',
        'vendor',
        'composer.json',
        'composer.lock',
        'CHANGELOG.md',
        'README.md',
        'LICENSE',
        'THIRD_PARTY_NOTICES.md',
        'ARCHITECTURE.md',
        'REQUIREMENTS.md',
        'SECURITY.md',
        'DATABASE.md',
        'CONTEXT.md',
        'AGENTS.md',
        'STATUS.md',
        'ROADMAP.md',
    ];

    public function __construct(
        private readonly UpdatePaths $paths,
        private readonly PackageVerifier $verifier,
        private readonly BackupService $backups,
        private readonly MaintenanceService $maintenance,
        private readonly ConfigurationMigrator $configMigrator,
        private readonly HealthCheckService $health,
        private readonly UpdateStateStore $state,
        private readonly ?UpdateRepository $repository = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public function apply(array $config, array $plan, bool $allowDowngrade = false): array
    {
        $lock = new UpdateLock($this->paths->lockPath());
        $lock->acquire();
        try {
            return $this->applyLocked($config, $plan, $allowDowngrade, $lock);
        } finally {
            $lock->release();
        }
    }

    /**
     * Resume interrupted update if journal requires recovery. Status must not call this.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    public function recoverIfNeeded(array $config, ?UpdateLock $heldLock = null, ?WriterGate $heldWriterGate = null): ?array
    {
        $journal = $this->state->journal();
        if (!$journal->needsRecovery()) {
            return null;
        }
        $rollback = new RollbackService($this->paths, $this->maintenance, $this->state, $this->repository);
        return $rollback->recoverJournal($config, $heldLock, $heldWriterGate);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function applyLocked(array $config, array $plan, bool $allowDowngrade, UpdateLock $lock): array
    {
        $planId = PathGuard::assertPlanId((string) ($plan['id'] ?? ''));
        $installed = (string) ($config['app']['version'] ?? '');
        $channel = ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable'));
        $drainSeconds = (int) ($config['update']['drain_seconds'] ?? 15);

        // Containment + driver + health-check gates before journal/maintenance/drain mutations.
        $this->assertMariaDbUpdaterAllowed($config);
        $workspace = new PrivilegedWorkspace($this->paths, $config);
        if (!PrivilegedWorkspace::isProvisioned($this->paths->privilegedRoot())) {
            throw new RuntimeException(
                'Privileged updater workspace is not provisioned. Run: php bin/update.php provision'
            );
        }
        $workspace->assertWorkspaceHardened();
        // Install the on-disk recovery engine before any mutation so rollback cannot
        // keep running a stale privileged copy from an earlier provision.
        $workspace->refreshBundledTools();
        $this->health->assertReady($config);

        $inboxPackage = (string) ($plan['inbox_package'] ?? $plan['package'] ?? '');
        $inboxManifest = (string) ($plan['inbox_manifest'] ?? $plan['manifest'] ?? '');
        $inboxSignature = (string) ($plan['inbox_signature'] ?? $plan['signature'] ?? '');
        if ($inboxPackage === '' || $inboxManifest === '' || $inboxSignature === '') {
            throw new RuntimeException('Prepared plan is missing inbox artifact paths.');
        }

        // Copy inbox bytes into exclusive trusted staging before any privileged verification.
        PathGuard::assertPlanId($planId);
        $trustedDir = $this->paths->trustedStagingRoot() . '/' . $planId . '-' . bin2hex(random_bytes(4));
        PathGuard::assertSafeDirectory($trustedDir, true, 0750);
        $package = $trustedDir . '/package.zip';
        $manifestPath = $trustedDir . '/manifest.json';
        $signature = $trustedDir . '/manifest.json.sig';
        PathGuard::assertRegularFileUnder($inboxPackage, $this->paths->inboxRoot());
        PathGuard::assertRegularFileUnder($inboxManifest, $this->paths->inboxRoot());
        PathGuard::assertRegularFileUnder($inboxSignature, $this->paths->inboxRoot());
        PathGuard::exclusiveCopy($inboxPackage, $package);
        PathGuard::exclusiveCopy($inboxManifest, $manifestPath);
        PathGuard::exclusiveCopy($inboxSignature, $signature);

        $errors = (new UpdatePlanner($this->paths, $this->verifier))->preflight(
            $config,
            (int) (filesize($package) ?: 0),
            null,
            false,
        );
        if ($errors !== []) {
            throw new RuntimeException('Privileged preflight failed: ' . implode(' ', $errors));
        }

        $verified = $this->verifier->verifyBundle(
            $package,
            $manifestPath,
            $signature,
            $installed,
            $channel,
            $allowDowngrade
        );
        $manifest = $verified['manifest'];

        $journal = $this->state->journal();
        $this->maintenance->enable('SecDesk update in progress', 'draining');
        $journal->write([
            'phase' => RecoveryJournal::PHASE_DRAINING,
            'plan_id' => $planId,
            'plan' => $plan,
            'target_version' => $manifest->version,
            'from_version' => $installed,
            'incoming_files' => $manifest->files,
        ]);

        $writers = new WriterGate($this->paths->writersLockPath());
        $extractDir = $this->paths->extractRoot() . '/' . $planId . '-' . bin2hex(random_bytes(4));
        $recovery = null;
        try {
            try {
                $this->maintenance->drainWriters($writers, $drainSeconds);
            } catch (\Throwable $e) {
                $journal->update(['phase' => RecoveryJournal::PHASE_FAILED_BEFORE_BACKUP, 'error' => $e->getMessage()]);
                $this->maintenance->disable();
                throw $e;
            }

            $journal->update(['phase' => RecoveryJournal::PHASE_BACKUP]);
            $this->maintenance->enable('SecDesk update in progress', 'backup');
            try {
                $this->assertWritableForUpdate();
                $previousInventory = $this->loadInstalledInventory();
                // Close DB connections before backup/restore windows by not retaining PDO.
                $recovery = $this->backups->createRecoveryPoint($config, $installed, $previousInventory);
                $this->backups->verifyRecoveryPoint($recovery['path'], $recovery['meta']);
            } catch (\Throwable $e) {
                $journal->update([
                    'phase' => RecoveryJournal::PHASE_FAILED_BEFORE_BACKUP,
                    'error' => $e->getMessage(),
                ]);
                $this->maintenance->disable();
                throw $e;
            }

            $journal->update([
                'phase' => RecoveryJournal::PHASE_APPLYING,
                'recovery_id' => $recovery['id'],
                'recovery_path' => $recovery['path'],
                'incoming_files' => $manifest->files,
            ]);
            $this->maintenance->enable('SecDesk update in progress', 'applying');

            $this->deleteTree($extractDir);
            PathGuard::assertSafeDirectory($extractDir, true, 0750);

            // Verify+extract the same protected trusted bytes only.
            $this->verifier->extractVerified($package, $manifest, $extractDir);
            $packageRoot = $this->resolvePackageRoot($extractDir, $manifest->version);
            $previousManifestFiles = $previousInventory;
            $this->installConfig = $config;
            try {
                $this->installManagedFiles($packageRoot, $manifest, $previousManifestFiles);
            } finally {
                $this->installConfig = null;
            }
            $defaults = [];
            $example = $packageRoot . '/config/config.example.php';
            if (is_file($example)) {
                /** @var mixed $ex */
                $ex = require $example;
                $defaults = is_array($ex) ? $ex : [];
            }
            $config = $this->configMigrator->migrate($defaults, $manifest->version);
            $this->ensureConfigReadableByRuntime($config);

            $journal->update(['phase' => RecoveryJournal::PHASE_MIGRATING]);
            $this->maintenance->enable('SecDesk update in progress', 'migrating');

            $pdo = (new ConnectionFactory())->createFromConfig($config);
            $migrations = MigrationManager::fromProjectRoot($this->paths->root());
            $driver = (string) ($config['database']['driver'] ?? 'sqlite');
            $migrations->applyPending($pdo, $driver);
            $schema = $migrations->currentVersion($pdo);
            if ($schema < $manifest->schemaVersion) {
                throw new RuntimeException('Database schema did not reach the required release schema version.');
            }
            $pdo = null;

            $journal->update(['phase' => RecoveryJournal::PHASE_HEALTH]);
            $this->health->verify($config, $manifest->version, $manifest->schemaVersion);

            $journal->update(['phase' => RecoveryJournal::PHASE_COMMITTING]);
            $result = [
                'status' => 'succeeded',
                'from_version' => $installed,
                'to_version' => $manifest->version,
                'recovery_id' => $recovery['id'],
                'schema_version' => $schema,
            ];
            // Inventory + privileged tools + journal success before clearing maintenance
            // (crash window → recover completes commit and republishes inventory).
            $this->storeInstalledInventory($manifest->files);
            $workspace->refreshBundledTools();
            $journal->write([
                'phase' => RecoveryJournal::PHASE_SUCCEEDED,
                'result' => $result,
                'recovery_id' => $recovery['id'],
                'recovery_path' => $recovery['path'],
                'from_version' => $installed,
                'target_version' => $manifest->version,
                'incoming_files' => $manifest->files,
                'plan_id' => $planId,
            ]);
            try {
                $this->repository?->record(
                    $installed,
                    $manifest->version,
                    (string) ($plan['source'] ?? 'unknown'),
                    'succeeded',
                    $recovery['id'],
                    ['package_sha256' => $verified['package_sha256']]
                );
            } catch (\Throwable) {
                // History write must not undo a successful install.
            }
            $this->maintenance->disable();
            return $result;
        } catch (\Throwable $e) {
            $recoveryId = is_array($recovery) ? (string) ($recovery['id'] ?? '') : '';
            $recoveryPath = is_array($recovery) ? (string) ($recovery['path'] ?? '') : '';
            if ($recoveryId === '') {
                try {
                    $this->maintenance->disable();
                } catch (\Throwable) {
                }
                throw $e;
            }
            $journal->update([
                'phase' => RecoveryJournal::PHASE_FAILED_NEEDS_ROLLBACK,
                'error' => $e->getMessage(),
                'recovery_id' => $recoveryId,
                'recovery_path' => $recoveryPath,
                'from_version' => $installed,
                'target_version' => $manifest->version,
                'incoming_files' => $manifest->files,
            ]);
            try {
                $this->repository?->record(
                    $installed,
                    $manifest->version,
                    (string) ($plan['source'] ?? 'unknown'),
                    'failed',
                    $recoveryId,
                    ['error' => $e->getMessage()]
                );
            } catch (\Throwable) {
                // ignore
            }
            $rollback = new RollbackService($this->paths, $this->maintenance, $this->state, $this->repository);
            try {
                $rollback->rollback(
                    $config,
                    warnSubsequentChanges: false,
                    confirmDestructive: true,
                    heldLock: $lock,
                    heldWriterGate: $writers
                );
            } catch (\Throwable $rollbackError) {
                $this->maintenance->enable(
                    'Update failed and rollback failed. Manual recovery required. See docs/updater.md.',
                    'manual_recovery'
                );
                $journal->update([
                    'phase' => RecoveryJournal::PHASE_MANUAL_RECOVERY,
                    'error' => 'Update: ' . $e->getMessage() . ' Rollback: ' . $rollbackError->getMessage(),
                ]);
                throw new RuntimeException(
                    'Update failed: ' . $e->getMessage()
                    . ' Rollback failed: ' . $rollbackError->getMessage(),
                    0,
                    $e
                );
            }
            throw new RuntimeException('Update failed and was rolled back: ' . $e->getMessage(), 0, $e);
        } finally {
            $writers->release();
            $this->deleteTree($extractDir);
        }
    }

    private function assertWritableForUpdate(): void
    {
        foreach (['app', 'bin', 'vendor', 'public', 'database', 'resources'] as $dir) {
            $path = $this->paths->root() . '/' . $dir;
            if (!is_dir($path)) {
                continue;
            }
            if (!is_writable($path)) {
                throw new RuntimeException('Insufficient permissions to update: ' . $dir);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function assertMariaDbUpdaterAllowed(array $config): void
    {
        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        if ($driver !== 'mariadb') {
            return;
        }
        $allow = getenv('SECDESK_ALLOW_MARIADB_UPDATE');
        if (is_string($allow) && ($allow === '1' || strcasecmp($allow, 'true') === 0)) {
            return;
        }
        throw new RuntimeException(
            'MariaDB apply/rollback is disabled until verified on a disposable host. '
            . 'Use SQLite for updater UAT, or set SECDESK_ALLOW_MARIADB_UPDATE=1 to override.'
        );
    }

    /**
     * Ensure migrated config.php is group-readable by update.runtime_user for health checks.
     *
     * @param array<string, mixed> $config
     */
    private function ensureConfigReadableByRuntime(array $config): void
    {
        $configPath = $this->paths->root() . '/config/config.php';
        if (!is_file($configPath)) {
            return;
        }
        @chmod($configPath, 0640);
        $runtime = $config['update']['runtime_user'] ?? null;
        if (!is_string($runtime) || $runtime === '') {
            return;
        }
        $configDir = dirname($configPath);
        @chmod($configDir, 0750);

        // Never fall back to world-readable config. Dual-identity requires deploy∈runtime group
        // (or root) so chgrp can assign the PHP-FPM group for 0640 group-read.
        if (!function_exists('chgrp') || !function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
            return;
        }
        $pw = posix_getpwnam($runtime);
        if (!is_array($pw)) {
            throw new RuntimeException(
                'update.runtime_user does not resolve; cannot assign config group for health checks.'
            );
        }
        if ((int) $pw['uid'] === (int) posix_geteuid()) {
            return;
        }
        $gid = (int) $pw['gid'];
        $current = function_exists('filegroup') ? @filegroup($configPath) : false;
        if (is_int($current) && $current === $gid) {
            @chgrp($configDir, $gid);
            return;
        }
        $grouped = @chgrp($configPath, $gid);
        @chgrp($configDir, $gid);
        $after = function_exists('filegroup') ? @filegroup($configPath) : false;
        if ($grouped !== true && !(is_int($after) && $after === $gid)) {
            throw new RuntimeException(
                'Unable to chgrp config.php to update.runtime_user=' . $runtime
                . ' (gid ' . $gid . '). Add the deploy user to that group '
                . '(or run provision/apply as root); world-readable config is not permitted.'
            );
        }
    }

    /**
     * Previous signed release inventory (privileged). Empty on first updater-managed release.
     *
     * @return array<string, string>
     */
    private function loadInstalledInventory(): array
    {
        $path = $this->paths->privilegedRoot() . '/installed-inventory.json';
        if (!is_file($path) || is_link($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $files = [];
        foreach ($data as $relative => $hash) {
            if (is_string($relative) && is_string($hash) && $relative !== '' && preg_match('/^[a-f0-9]{64}$/', $hash) === 1) {
                $files[$relative] = $hash;
            }
        }
        return $files;
    }

    /**
     * @param array<string, string> $files
     */
    private function storeInstalledInventory(array $files): void
    {
        $path = $this->paths->privilegedRoot() . '/installed-inventory.json';
        $json = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode installed release inventory.');
        }
        if (is_link($path)) {
            throw new RuntimeException('Refusing to replace symlinked installed inventory.');
        }
        PathGuard::writeFileVerified($path, $json . "\n");
        chmod($path, 0640);
        $written = file_get_contents($path);
        if (!is_string($written) || !hash_equals(hash('sha256', $json . "\n"), hash('sha256', $written))) {
            throw new RuntimeException('Installed release inventory checksum mismatch after publish.');
        }
    }

    private function resolvePackageRoot(string $extractDir, string $version): string
    {
        $candidate = $extractDir . '/SecDesk-' . $version;
        if (is_dir($candidate)) {
            return $candidate;
        }
        // extractVerified writes inventory files directly under $extractDir (prefix stripped).
        if (
            is_dir($extractDir . '/app')
            || is_dir($extractDir . '/config')
            || is_dir($extractDir . '/docs')
            || is_file($extractDir . '/CHANGELOG.md')
            || is_file($extractDir . '/composer.json')
        ) {
            return $extractDir;
        }
        throw new RuntimeException('Extracted package root not found.');
    }

    /**
     * @param array<string, string> $previousFiles
     */
    private function installManagedFiles(string $packageRoot, ReleaseManifest $manifest, array $previousFiles): void
    {
        foreach (self::MANAGED_TOP_LEVEL as $item) {
            $src = $packageRoot . '/' . $item;
            $dst = $this->paths->root() . '/' . $item;
            if (!file_exists($src)) {
                continue;
            }
            if (is_dir($src)) {
                $this->replaceDirectory($src, $dst, $manifest, $previousFiles);
            } else {
                $this->copyFile($src, $dst);
            }
        }
        $publicSrc = $packageRoot . '/public';
        $publicDst = $this->paths->root() . '/public';
        if (is_dir($publicSrc)) {
            $this->syncPublic($publicSrc, $publicDst, $manifest, $previousFiles);
        }
        $example = $packageRoot . '/config/config.example.php';
        if (is_file($example)) {
            $this->copyFile($example, $this->paths->root() . '/config/config.example.php');
        }
        // Remove obsolete managed files only when a prior signed inventory is known.
        foreach ($previousFiles as $relative => $_hash) {
            if (isset($manifest->files[$relative])) {
                continue;
            }
            if (str_starts_with($relative, 'storage/') || $relative === 'config/config.php') {
                continue;
            }
            if (strcasecmp(basename($relative), '.user.ini') === 0) {
                continue;
            }
            $absolute = $this->paths->root() . '/' . $relative;
            if (is_file($absolute) && !is_link($absolute)) {
                @unlink($absolute);
            }
        }
    }

    /**
     * @param array<string, string> $previousFiles
     */
    private function replaceDirectory(string $src, string $dst, ReleaseManifest $manifest, array $previousFiles): void
    {
        if (is_dir($dst)) {
            $this->deleteManagedInventoryFiles($dst, $manifest);
        }
        $this->ensureDirectory($dst);
        $this->copyTree($src, $dst);
        unset($previousFiles);
    }

    private function deleteManagedInventoryFiles(string $dst, ReleaseManifest $manifest): void
    {
        $dstReal = realpath($dst);
        $rootReal = realpath($this->paths->root());
        if ($dstReal === false || $rootReal === false) {
            return;
        }
        foreach ($manifest->files as $relative => $_hash) {
            $absolute = $this->paths->root() . '/' . $relative;
            if (is_link($absolute)) {
                continue;
            }
            $real = realpath($absolute);
            if ($real === false || !str_starts_with($real, $dstReal)) {
                continue;
            }
            if (is_file($real)) {
                @unlink($real);
            }
        }
    }

    /**
     * @param array<string, string> $previousFiles
     */
    private function syncPublic(string $src, string $dst, ReleaseManifest $manifest, array $previousFiles): void
    {
        $this->ensureDirectory($dst);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);
            $relativePosix = str_replace('\\', '/', $relative);
            if (strcasecmp(basename($relativePosix), '.user.ini') === 0) {
                continue;
            }
            // Keep host maintenance page if package omits it mid-swap; prefer package copy when present.
            $target = $dst . '/' . $relative;
            if ($file->isDir()) {
                $this->ensureDirectory($target);
                continue;
            }
            if (is_link($target)) {
                throw new RuntimeException('Refusing to overwrite public symlink: ' . $relativePosix);
            }
            $this->copyFile($file->getPathname(), $target);
        }
        unset($manifest, $previousFiles);
    }

    private function copyTree(string $src, string $dst): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);
            $target = $dst . '/' . $relative;
            if ($file->isLink()) {
                throw new RuntimeException('Refusing to copy symlink from package.');
            }
            if ($file->isDir()) {
                $this->ensureDirectory($target);
                continue;
            }
            $this->copyFile($file->getPathname(), $target);
        }
    }

    private function copyFile(string $src, string $dst): void
    {
        $this->ensureDirectory(dirname($dst));
        $meta = new FilesystemMetadata();
        $preserved = is_file($dst) && !is_link($dst) ? $meta->captureEntry($dst) : null;
        $tmp = $dst . '.partial-' . bin2hex(random_bytes(4));
        if (!copy($src, $tmp)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to copy file to ' . $dst);
        }
        $root = $this->paths->root();
        $relative = ltrim(
            str_replace(
                '\\',
                '/',
                substr(str_replace('\\', '/', $dst), strlen(rtrim(str_replace('\\', '/', $root), '/')))
            ),
            '/'
        );
        $config = is_array($this->installConfig) ? $this->installConfig : [];
        try {
            // Restore/harden metadata on the staging file before publishing.
            if (is_array($preserved) && is_int($preserved['mode'] ?? null)) {
                $meta->applyMap(dirname($tmp), [
                    basename($tmp) => [
                        'mode' => $preserved['mode'],
                        'uid' => $preserved['uid'],
                        'gid' => $preserved['gid'],
                        'acl' => $preserved['acl'],
                        'is_dir' => false,
                    ],
                ]);
            } else {
                $meta->applyDualIdentityDefaultsForAbsolute($tmp, $relative, $config);
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
        if (!rename($tmp, $dst)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to publish file to ' . $dst);
        }
        (new FilesystemMetadata())->inheritSecurityContext($dst);
    }

    /**
     * Create a managed directory and make it traversable by the runtime user.
     * Existing directories are repaired when umask left them owner-only, and
     * their SELinux label is aligned with the parent when SELinux is active.
     */
    private function ensureDirectory(string $absolute): void
    {
        $root = rtrim(str_replace('\\', '/', $this->paths->root()), '/');
        $target = rtrim(str_replace('\\', '/', $absolute), '/');
        if ($target === '' || $target === $root) {
            return;
        }
        $missing = [];
        $cursor = $target;
        while ($cursor !== $root && !is_dir($cursor)) {
            $missing[] = $cursor;
            $parent = str_replace('\\', '/', dirname($cursor));
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }
        if (!is_dir($target)) {
            PathGuard::assertSafeDirectory($absolute, true, 0750);
        }
        $meta = new FilesystemMetadata();
        $config = is_array($this->installConfig) ? $this->installConfig : [];
        $paths = $missing === [] ? [$target] : array_reverse($missing);
        foreach ($paths as $created) {
            if (!is_dir($created) || is_link($created)) {
                continue;
            }
            $relative = ltrim(substr(str_replace('\\', '/', $created), strlen($root)), '/');
            $meta->ensureRuntimeDirectory($created, $relative, $config);
        }
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($path);
    }
}
