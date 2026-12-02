<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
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
    public function rollback(
        array $config,
        bool $warnSubsequentChanges = true,
        bool $confirmDestructive = false,
        ?UpdateLock $heldLock = null,
    ): array {
        $lock = $heldLock !== null ? UpdateLock::fromHeld($heldLock) : new UpdateLock($this->paths->lockPath());
        $ownsLock = $heldLock === null;
        if ($ownsLock) {
            $lock->acquire();
        }
        try {
            $journal = $this->state->journal();
            $state = $journal->read();
            $phase = (string) ($state['phase'] ?? '');
            if (
                $warnSubsequentChanges
                && in_array($phase, [RecoveryJournal::PHASE_SUCCEEDED, RecoveryJournal::PHASE_IDLE, RecoveryJournal::PHASE_PREPARED], true)
                && !$confirmDestructive
            ) {
                throw new RuntimeException(
                    'Manual rollback after a successful update requires --confirm to acknowledge possible loss of later database changes.'
                );
            }

            $recoveryPath = (string) ($state['recovery_path'] ?? '');
            $recoveryId = (string) ($state['recovery_id'] ?? '');
            if ($recoveryId !== '') {
                PathGuard::assertRecoveryId($recoveryId);
            }
            if (($recoveryPath === '' || !is_dir($recoveryPath)) && $recoveryId !== '') {
                $candidate = $this->paths->recoveryDir($recoveryId);
                if (is_dir($candidate)) {
                    $recoveryPath = $candidate;
                }
            }
            if ($recoveryPath === '' || !is_dir($recoveryPath)) {
                $this->maintenance->enable('Rollback requested but recovery point is missing.', 'manual_recovery');
                $journal->update([
                    'phase' => RecoveryJournal::PHASE_MANUAL_RECOVERY,
                    'error' => 'Recovery point not found',
                ]);
                throw new RuntimeException('Recovery point not found for rollback.');
            }
            PathGuard::assertNoSymlinkAncestors($recoveryPath);
            if ($recoveryId !== '') {
                $expected = $this->paths->backupRoot();
                $realRecovery = realpath($recoveryPath);
                $realBackup = realpath($expected);
                if ($realRecovery === false || $realBackup === false || !str_starts_with($realRecovery, $realBackup)) {
                    throw new RuntimeException('Recovery path escapes privileged backup root.');
                }
            }

            $metaRaw = file_get_contents($recoveryPath . '/meta.json');
            if (!is_string($metaRaw)) {
                throw new RuntimeException('Recovery metadata missing.');
            }
            $meta = json_decode($metaRaw, true);
            if (!is_array($meta)) {
                throw new RuntimeException('Recovery metadata invalid.');
            }
            (new BackupService($this->paths->root(), $this->paths->backupRoot(), $this->paths->privilegedRoot()))
                ->verifyRecoveryPoint($recoveryPath, $meta);

            $this->maintenance->enable('SecDesk rollback in progress', 'rollback');
            $journal->update([
                'phase' => RecoveryJournal::PHASE_ROLLING_BACK,
                'recovery_id' => $meta['id'] ?? $recoveryId,
                'recovery_path' => $recoveryPath,
            ]);

            $incoming = is_array($state['incoming_files'] ?? null) ? $state['incoming_files'] : [];
            $previous = is_array($meta['previous_files'] ?? null) ? $meta['previous_files'] : [];

            $this->restoreZip($recoveryPath . '/application.zip', $this->paths->root());
            if (!copy($recoveryPath . '/config.php', $this->paths->root() . '/config/config.php')) {
                throw new RuntimeException('Unable to restore configuration.');
            }
            $this->restoreOwnership($this->paths->root() . '/config/config.php', $meta);
            $this->restoreZip($recoveryPath . '/storage.zip', $this->paths->root());

            // Remove files introduced by the failed/new update that were not in the previous inventory.
            $this->removeIntroducedFiles($incoming, $previous);

            $driver = (string) ($meta['driver'] ?? 'sqlite');
            if ($driver === 'sqlite') {
                $this->restoreSqlite($config, $recoveryPath . '/database.sqlite', $meta);
            } else {
                $this->restoreMariadb($config, $recoveryPath . '/database.sql', $meta);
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
            try {
                $this->repository?->record(
                    (string) ($state['target_version'] ?? ''),
                    $version,
                    'rollback',
                    'rolled_back',
                    (string) ($meta['id'] ?? $recoveryId),
                    ['warning' => $result['warning']]
                );
            } catch (\Throwable) {
                // Audit/history failure must not block recovery.
            }
            $journal->write([
                'phase' => RecoveryJournal::PHASE_ROLLED_BACK,
                'result' => $result,
                'recovery_id' => $meta['id'] ?? $recoveryId,
                'recovery_path' => $recoveryPath,
                'from_version' => $state['from_version'] ?? null,
                'target_version' => $state['target_version'] ?? null,
            ]);
            $this->maintenance->disable();
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->maintenance->enable(
                    'Rollback failed. Keep maintenance enabled until manual recovery completes.',
                    'manual_recovery'
                );
                $this->state->journal()->update([
                    'phase' => RecoveryJournal::PHASE_MANUAL_RECOVERY,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable) {
                // Keep throwing the original failure.
            }
            throw $e;
        } finally {
            if ($ownsLock) {
                $lock->release();
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $meta
     */
    private function restoreSqlite(array $config, string $backupDb, array $meta): void
    {
        $path = (string) ($config['database']['sqlite']['path'] ?? '');
        if ($path === '') {
            /** @var mixed $restored */
            $restored = require $this->paths->root() . '/config/config.php';
            if (is_array($restored)) {
                $path = (string) ($restored['database']['sqlite']['path'] ?? '');
            }
        }
        if ($path === '') {
            throw new RuntimeException('SQLite path missing during rollback.');
        }
        // Close any live handles by forcing a fresh copy after unlinking WAL/SHM.
        $dir = dirname($path);
        PathGuard::assertSafeDirectory($dir, true, 0750);
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file) || is_link($file)) {
                if (!@unlink($file)) {
                    throw new RuntimeException('Unable to remove live SQLite file before restore: ' . $file);
                }
            }
        }
        if (!copy($backupDb, $path)) {
            throw new RuntimeException('Unable to restore SQLite database.');
        }
        $this->restoreOwnership($path, $meta);
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $integrity = $pdo->query('PRAGMA integrity_check');
        $result = $integrity !== false ? (string) $integrity->fetchColumn() : '';
        if ($result !== 'ok') {
            throw new RuntimeException('Restored SQLite database failed integrity check.');
        }
        $pdo = null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $meta
     */
    private function restoreMariadb(array $config, string $dumpFile, array $meta): void
    {
        $db = $config['database']['mariadb'] ?? [];
        if (!is_array($db)) {
            /** @var mixed $restored */
            $restored = require $this->paths->root() . '/config/config.php';
            $db = is_array($restored['database']['mariadb'] ?? null) ? $restored['database']['mariadb'] : [];
        }
        $database = (string) ($meta['mariadb_database'] ?? ($db['database'] ?? ''));
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $port = (int) ($db['port'] ?? 3306);
        $user = (string) ($db['username'] ?? '');
        $password = (string) ($db['password'] ?? '');
        if ($database === '' || !preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new RuntimeException('Refusing MariaDB restore without a dedicated safe database name.');
        }
        $client = $this->findBinary(['mariadb', 'mysql']);
        if ($client === null) {
            throw new RuntimeException('mariadb/mysql client is required for restore.');
        }

        // Drop all base tables in the dedicated database before restore so failed-migration tables disappear.
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'');
        if ($tables !== false) {
            while ($row = $tables->fetch(PDO::FETCH_NUM)) {
                $table = (string) $row[0];
                if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    throw new RuntimeException('Unsafe table name during MariaDB restore.');
                }
                $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $pdo = null;

        $args = [
            $client,
            '--host=' . $host,
            '--port=' . (string) $port,
            '--user=' . $user,
            '--one-database',
            $database,
        ];
        $env = array_filter(array_merge($_ENV, $_SERVER, $password !== '' ? ['MYSQL_PWD' => $password] : []), static fn ($v): bool => is_string($v));
        $descriptor = [
            0 => ['file', $dumpFile, 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($args, $descriptor, $pipes, null, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start MariaDB restore process.');
        }
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('MariaDB restore failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
    }

    /**
     * @param array<string, string> $incoming
     * @param array<string, string> $previous
     */
    private function removeIntroducedFiles(array $incoming, array $previous): void
    {
        foreach ($incoming as $relative => $_hash) {
            if (!is_string($relative) || $relative === '' || isset($previous[$relative])) {
                continue;
            }
            if (str_contains($relative, '..') || str_starts_with($relative, '/') || str_starts_with($relative, 'storage/')) {
                continue;
            }
            $absolute = $this->paths->root() . '/' . $relative;
            if (is_file($absolute) && !is_link($absolute)) {
                @unlink($absolute);
            }
        }
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function restoreOwnership(string $path, array $meta): void
    {
        $modes = is_array($meta['file_modes'] ?? null) ? $meta['file_modes'] : [];
        $info = $modes[$path] ?? null;
        if (!is_array($info)) {
            // Try basename match for sqlite path differences.
            foreach ($modes as $recorded => $candidate) {
                if (is_array($candidate) && basename((string) $recorded) === basename($path)) {
                    $info = $candidate;
                    break;
                }
            }
        }
        if (!is_array($info)) {
            return;
        }
        if (isset($info['mode']) && is_int($info['mode'])) {
            @chmod($path, $info['mode']);
        }
        if (PHP_OS_FAMILY !== 'Windows' && isset($info['uid'], $info['gid']) && function_exists('chown') && function_exists('chgrp')) {
            if (is_int($info['uid'])) {
                @chown($path, $info['uid']);
            }
            if (is_int($info['gid'])) {
                @chgrp($path, $info['gid']);
            }
        }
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
                    $destUser = $targetRoot . '/' . $posix;
                    if (is_file($destUser)) {
                        continue;
                    }
                }
                // Preserve standalone maintenance page during partial restores if present.
                if ($posix === 'public/maintenance.php' && is_file($targetRoot . '/public/maintenance.php')) {
                    // Still restore from backup for true rollback.
                }
                $dest = $targetRoot . '/' . $posix;
                if (is_link($dest)) {
                    throw new RuntimeException('Refusing to restore over symlink: ' . $posix);
                }
                $dir = dirname($dest);
                PathGuard::assertSafeDirectory($dir, true, 0750);
                $in = $zip->getStream($name);
                if ($in === false) {
                    throw new RuntimeException('Unable to read recovery entry.');
                }
                $tmp = $dest . '.restore-' . bin2hex(random_bytes(4));
                $out = fopen($tmp, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new RuntimeException('Unable to restore file.');
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if (!rename($tmp, $dest)) {
                    @unlink($tmp);
                    throw new RuntimeException('Unable to publish restored file.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @param list<string> $names
     */
    private function findBinary(array $names): ?string
    {
        foreach ($names as $name) {
            $lines = [];
            $code = 0;
            exec((PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ') . escapeshellarg($name) . ' 2>NUL', $lines, $code);
            if ($code === 0 && isset($lines[0]) && trim($lines[0]) !== '') {
                return trim($lines[0]);
            }
        }
        return null;
    }
}
