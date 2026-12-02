<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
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
    /** @var list<string> */
    private const MANAGED_TOP_LEVEL = [
        'app',
        'bin',
        'database',
        'docs',
        'lang',
        'vendor',
        'composer.json',
        'composer.lock',
        'CHANGELOG.md',
        'README.md',
        'LICENSE',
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
            return $this->applyLocked($config, $plan, $allowDowngrade);
        } finally {
            $lock->release();
        }
    }

    /**
     * Resume interrupted update if state requires recovery.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    public function recoverIfNeeded(array $config): ?array
    {
        $state = $this->state->read();
        $phase = (string) ($state['phase'] ?? '');
        if ($phase === '' || in_array($phase, ['prepared', 'succeeded', 'rolled_back'], true)) {
            return null;
        }
        if ($phase === 'failed_needs_rollback' || $phase === 'applying' || $phase === 'migrating') {
            $rollback = new RollbackService($this->paths, $this->maintenance, $this->state, $this->repository);
            return $rollback->rollback($config, warnSubsequentChanges: false);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function applyLocked(array $config, array $plan, bool $allowDowngrade): array
    {
        $installed = (string) ($config['app']['version'] ?? '');
        $channel = ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable'));
        $package = (string) $plan['package'];
        $manifestPath = (string) $plan['manifest'];
        $signature = (string) $plan['signature'];

        // Privileged CLI must independently re-verify staged artifacts.
        $verified = $this->verifier->verifyBundle(
            $package,
            $manifestPath,
            $signature,
            $installed,
            $channel,
            $allowDowngrade
        );
        $manifest = $verified['manifest'];

        $this->maintenance->enable('SecDesk update in progress', 'backup');
        $this->state->write([
            'phase' => 'backup',
            'plan_id' => $plan['id'] ?? null,
            'target_version' => $manifest->version,
            'from_version' => $installed,
            'updated_at' => gmdate('c'),
        ]);

        $pdo = (new ConnectionFactory())->createFromConfig($config);
        $this->assertWritableForUpdate();
        $recovery = $this->backups->createRecoveryPoint($config, $installed, $pdo);
        $this->backups->verifyRecoveryPoint($recovery['path'], $recovery['meta']);

        $this->state->write([
            'phase' => 'applying',
            'plan_id' => $plan['id'] ?? null,
            'target_version' => $manifest->version,
            'from_version' => $installed,
            'recovery_id' => $recovery['id'],
            'recovery_path' => $recovery['path'],
            'updated_at' => gmdate('c'),
        ]);
        $this->maintenance->enable('SecDesk update in progress', 'applying');

        $extractDir = $this->paths->stagingRoot() . '/extract-' . ($plan['id'] ?? bin2hex(random_bytes(4)));
        $this->deleteTree($extractDir);
        if (!mkdir($extractDir, 0750, true) && !is_dir($extractDir)) {
            throw new RuntimeException('Unable to create extraction directory.');
        }

        try {
            $this->verifier->extractVerified($package, $manifest, $extractDir);
            $packageRoot = $this->resolvePackageRoot($extractDir, $manifest->version);
            $this->installManagedFiles($packageRoot, $manifest);
            $defaults = [];
            $example = $packageRoot . '/config/config.example.php';
            if (is_file($example)) {
                /** @var mixed $ex */
                $ex = require $example;
                $defaults = is_array($ex) ? $ex : [];
            }
            $config = $this->configMigrator->migrate($defaults, $manifest->version);

            $this->state->write([
                'phase' => 'migrating',
                'plan_id' => $plan['id'] ?? null,
                'target_version' => $manifest->version,
                'from_version' => $installed,
                'recovery_id' => $recovery['id'],
                'recovery_path' => $recovery['path'],
                'updated_at' => gmdate('c'),
            ]);
            $this->maintenance->enable('SecDesk update in progress', 'migrating');

            $pdo = (new ConnectionFactory())->createFromConfig($config);
            $migrations = MigrationManager::fromProjectRoot($this->paths->root());
            $driver = (string) ($config['database']['driver'] ?? 'sqlite');
            $migrations->applyPending($pdo, $driver);
            $schema = $migrations->currentVersion($pdo);
            if ($schema < $manifest->schemaVersion) {
                throw new RuntimeException('Database schema did not reach the required release schema version.');
            }

            $this->health->verify($config, $manifest->version, $manifest->schemaVersion);

            $result = [
                'status' => 'succeeded',
                'from_version' => $installed,
                'to_version' => $manifest->version,
                'recovery_id' => $recovery['id'],
                'schema_version' => $schema,
            ];
            $this->state->write([
                'phase' => 'succeeded',
                'result' => $result,
                'updated_at' => gmdate('c'),
            ]);
            $this->repository?->record(
                $installed,
                $manifest->version,
                (string) ($plan['source'] ?? 'unknown'),
                'succeeded',
                $recovery['id'],
                ['package_sha256' => $verified['package_sha256']]
            );
            $this->maintenance->disable();
            return $result;
        } catch (\Throwable $e) {
            $this->state->write([
                'phase' => 'failed_needs_rollback',
                'error' => $e->getMessage(),
                'recovery_id' => $recovery['id'] ?? null,
                'recovery_path' => $recovery['path'] ?? null,
                'from_version' => $installed,
                'target_version' => $manifest->version,
                'updated_at' => gmdate('c'),
            ]);
            $this->repository?->record(
                $installed,
                $manifest->version,
                (string) ($plan['source'] ?? 'unknown'),
                'failed',
                $recovery['id'] ?? null,
                ['error' => $e->getMessage()]
            );
            $rollback = new RollbackService($this->paths, $this->maintenance, $this->state, $this->repository);
            try {
                $rollback->rollback($config, warnSubsequentChanges: false);
            } catch (\Throwable $rollbackError) {
                $this->maintenance->enable(
                    'Update failed and rollback failed. Manual recovery required.',
                    'manual_recovery'
                );
                throw new RuntimeException(
                    'Update failed: ' . $e->getMessage()
                    . ' Rollback failed: ' . $rollbackError->getMessage(),
                    0,
                    $e
                );
            }
            throw new RuntimeException('Update failed and was rolled back: ' . $e->getMessage(), 0, $e);
        } finally {
            $this->deleteTree($extractDir);
        }
    }

    private function assertWritableForUpdate(): void
    {
        foreach (['app', 'bin', 'vendor', 'public', 'database'] as $dir) {
            $path = $this->paths->root() . '/' . $dir;
            if (!is_writable($path)) {
                throw new RuntimeException('Insufficient permissions to update: ' . $dir);
            }
        }
    }

    private function resolvePackageRoot(string $extractDir, string $version): string
    {
        $candidate = $extractDir . '/SecDesk-' . $version;
        if (is_dir($candidate)) {
            return $candidate;
        }
        // extractVerified already strips prefix into extractDir
        if (is_dir($extractDir . '/app')) {
            return $extractDir;
        }
        throw new RuntimeException('Extracted package root not found.');
    }

    private function installManagedFiles(string $packageRoot, ReleaseManifest $manifest): void
    {
        // Replace managed top-level trees from inventory; preserve config.php, storage, .user.ini.
        foreach (self::MANAGED_TOP_LEVEL as $item) {
            $src = $packageRoot . '/' . $item;
            $dst = $this->paths->root() . '/' . $item;
            if (!file_exists($src)) {
                continue;
            }
            if (is_dir($src)) {
                $this->replaceDirectory($src, $dst, $manifest);
            } else {
                $this->copyFile($src, $dst);
            }
        }
        // public assets except .user.ini
        $publicSrc = $packageRoot . '/public';
        $publicDst = $this->paths->root() . '/public';
        if (is_dir($publicSrc)) {
            $this->syncPublic($publicSrc, $publicDst);
        }
        // config.example.php only
        $example = $packageRoot . '/config/config.example.php';
        if (is_file($example)) {
            $this->copyFile($example, $this->paths->root() . '/config/config.example.php');
        }
    }

    private function replaceDirectory(string $src, string $dst, ReleaseManifest $manifest): void
    {
        if (is_dir($dst)) {
            // Remove only files that are listed in the NEW inventory under this tree,
            // then copy. Unmanaged files outside inventory are preserved when not overwritten.
            $this->deleteManagedInventoryFiles($dst, $manifest);
        } else {
            mkdir($dst, 0750, true);
        }
        $this->copyTree($src, $dst);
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
            $real = realpath($absolute);
            if ($real === false || !str_starts_with($real, $dstReal)) {
                continue;
            }
            if (is_file($real) && !is_link($real)) {
                @unlink($real);
            }
        }
    }

    private function syncPublic(string $src, string $dst): void
    {
        if (!is_dir($dst)) {
            mkdir($dst, 0750, true);
        }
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
            $target = $dst . '/' . $relative;
            if ($file->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0750, true);
                }
                continue;
            }
            $this->copyFile($file->getPathname(), $target);
        }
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
            if ($file->isDir()) {
                if (!is_dir($target)) {
                    mkdir($target, 0750, true);
                }
                continue;
            }
            $this->copyFile($file->getPathname(), $target);
        }
    }

    private function copyFile(string $src, string $dst): void
    {
        $dir = dirname($dst);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create directory for ' . $dst);
        }
        if (!copy($src, $dst)) {
            throw new RuntimeException('Unable to copy file to ' . $dst);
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
