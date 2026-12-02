<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Repositories\UpdateRepository;
use ZipArchive;

final class RollbackService
{
    public function __construct(
        private readonly UpdatePaths $paths,
        private readonly MaintenanceService $maintenance,
        private readonly UpdateStateStore $state,
        private readonly ?UpdateRepository $repository = null,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function rollback(array $config, bool $warnSubsequentChanges = true): array
    {
        $lock = new UpdateLock($this->paths->lockPath());
        $lock->acquire();
        try {
            $state = $this->state->read();
            $recoveryPath = (string) ($state['recovery_path'] ?? '');
            $recoveryId = (string) ($state['recovery_id'] ?? '');
            if ($recoveryPath === '' || !is_dir($recoveryPath)) {
                // Try locate by id under backup root
                if ($recoveryId !== '') {
                    $candidate = $this->paths->backupRoot() . '/' . $recoveryId;
                    if (is_dir($candidate)) {
                        $recoveryPath = $candidate;
                    }
                }
            }
            if ($recoveryPath === '' || !is_dir($recoveryPath)) {
                $this->maintenance->enable('Rollback requested but recovery point is missing.', 'manual_recovery');
                throw new RuntimeException('Recovery point not found for rollback.');
            }
            $metaRaw = file_get_contents($recoveryPath . '/meta.json');
            if (!is_string($metaRaw)) {
                throw new RuntimeException('Recovery metadata missing.');
            }
            $meta = json_decode($metaRaw, true);
            if (!is_array($meta)) {
                throw new RuntimeException('Recovery metadata invalid.');
            }
            (new BackupService($this->paths->root(), $this->paths->backupRoot()))
                ->verifyRecoveryPoint($recoveryPath, $meta);

            $this->maintenance->enable('SecDesk rollback in progress', 'rollback');
            $this->restoreZip($recoveryPath . '/application.zip', $this->paths->root());
            if (!copy($recoveryPath . '/config.php', $this->paths->root() . '/config/config.php')) {
                throw new RuntimeException('Unable to restore configuration.');
            }
            $this->restoreZip($recoveryPath . '/storage.zip', $this->paths->root());

            $driver = (string) ($meta['driver'] ?? 'sqlite');
            if ($driver === 'sqlite') {
                $this->restoreSqlite($config, $recoveryPath . '/database.sqlite');
            } else {
                $this->restoreMariadb($config, $recoveryPath . '/database.sql');
            }

            /** @var mixed $restored */
            $restored = require $this->paths->root() . '/config/config.php';
            if (!is_array($restored)) {
                throw new RuntimeException('Restored configuration is invalid.');
            }
            $version = (string) ($restored['app']['version'] ?? ($meta['installed_version'] ?? ''));
            $result = [
                'status' => 'rolled_back',
                'restored_version' => $version,
                'recovery_id' => $meta['id'] ?? $recoveryId,
                'warning' => $warnSubsequentChanges
                    ? 'Manual rollback after resumed operation may discard later database changes.'
                    : null,
            ];
            $this->state->write([
                'phase' => 'rolled_back',
                'result' => $result,
                'updated_at' => gmdate('c'),
            ]);
            $this->repository?->record(
                (string) ($state['target_version'] ?? ''),
                $version,
                'rollback',
                'rolled_back',
                (string) ($meta['id'] ?? $recoveryId),
                ['warning' => $result['warning']]
            );
            $this->maintenance->disable();
            return $result;
        } catch (\Throwable $e) {
            $this->maintenance->enable(
                'Rollback failed. Keep maintenance enabled until manual recovery completes.',
                'manual_recovery'
            );
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function restoreSqlite(array $config, string $backupDb): void
    {
        $path = (string) ($config['database']['sqlite']['path'] ?? '');
        if ($path === '') {
            // Prefer restored config path
            /** @var mixed $restored */
            $restored = require $this->paths->root() . '/config/config.php';
            if (is_array($restored)) {
                $path = (string) ($restored['database']['sqlite']['path'] ?? '');
            }
        }
        if ($path === '') {
            throw new RuntimeException('SQLite path missing during rollback.');
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        if (!copy($backupDb, $path)) {
            throw new RuntimeException('Unable to restore SQLite database.');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function restoreMariadb(array $config, string $dumpFile): void
    {
        $pdo = (new ConnectionFactory())->createFromConfig($config);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $sql = file_get_contents($dumpFile);
        if (!is_string($sql) || $sql === '') {
            throw new RuntimeException('MariaDB dump is empty.');
        }
        // Split on ;\n boundaries carefully enough for our dump format.
        foreach (preg_split('/;\s*\n/', $sql) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            $pdo->exec($statement);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private function restoreZip(string $zipPath, string $targetRoot): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to open recovery archive.');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name) || str_ends_with($name, '/')) {
                    continue;
                }
                $posix = str_replace('\\', '/', $name);
                if (str_contains($posix, '..') || str_starts_with($posix, '/')) {
                    throw new RuntimeException('Unsafe path in recovery archive.');
                }
                if (strcasecmp(basename($posix), '.user.ini') === 0) {
                    // Prefer keeping live host .user.ini if present; still restore if missing.
                    $destUser = $targetRoot . '/' . $posix;
                    if (is_file($destUser)) {
                        continue;
                    }
                }
                $dest = $targetRoot . '/' . $posix;
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    mkdir($dir, 0750, true);
                }
                $in = $zip->getStream($name);
                if ($in === false) {
                    throw new RuntimeException('Unable to read recovery entry.');
                }
                $out = fopen($dest, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new RuntimeException('Unable to restore file.');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
            }
        } finally {
            $zip->close();
        }
    }
}
