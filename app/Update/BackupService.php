<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
use ZipArchive;

/**
 * Creates verified recovery points before updates.
 */
final class BackupService
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly string $backupRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return array{id:string,path:string,meta:array<string,mixed>}
     */
    public function createRecoveryPoint(array $config, string $installedVersion, PDO $pdo): array
    {
        if (!is_dir($this->backupRoot) && !mkdir($this->backupRoot, 0750, true) && !is_dir($this->backupRoot)) {
            throw new RuntimeException('Unable to create backup root.');
        }
        $id = 'rp-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(4));
        $dir = $this->backupRoot . DIRECTORY_SEPARATOR . $id;
        if (!mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create recovery point directory.');
        }

        $codeZip = $dir . DIRECTORY_SEPARATOR . 'application.zip';
        $this->zipPaths($codeZip, [
            'app' => $this->projectRoot . '/app',
            'bin' => $this->projectRoot . '/bin',
            'database' => $this->projectRoot . '/database',
            'lang' => $this->projectRoot . '/lang',
            'public' => $this->projectRoot . '/public',
            'vendor' => $this->projectRoot . '/vendor',
            'composer.json' => $this->projectRoot . '/composer.json',
            'composer.lock' => $this->projectRoot . '/composer.lock',
        ], excludeUserIni: true);

        $configSrc = $this->projectRoot . '/config/config.php';
        if (!is_file($configSrc) || !copy($configSrc, $dir . '/config.php')) {
            throw new RuntimeException('Unable to back up configuration.');
        }

        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        if ($driver === 'sqlite') {
            $this->backupSqlite($config, $dir . '/database.sqlite');
        } elseif ($driver === 'mariadb') {
            $this->backupMariadb($pdo, $dir . '/database.sql');
        } else {
            throw new RuntimeException('Unsupported database driver for backup.');
        }

        $storageZip = $dir . DIRECTORY_SEPARATOR . 'storage.zip';
        $this->zipPaths($storageZip, [
            'storage' => $this->projectRoot . '/storage',
        ], excludeUserIni: false, excludeBackupRoot: $this->backupRoot);

        $meta = [
            'id' => $id,
            'created_at' => gmdate('c'),
            'installed_version' => $installedVersion,
            'driver' => $driver,
            'application_sha256' => hash_file('sha256', $codeZip),
            'config_sha256' => hash_file('sha256', $dir . '/config.php'),
            'storage_sha256' => hash_file('sha256', $storageZip),
            'database_file' => $driver === 'sqlite' ? 'database.sqlite' : 'database.sql',
        ];
        $dbFile = $dir . '/' . $meta['database_file'];
        $meta['database_sha256'] = hash_file('sha256', $dbFile);
        foreach (['application_sha256', 'config_sha256', 'storage_sha256', 'database_sha256'] as $key) {
            if (!is_string($meta[$key]) || strlen($meta[$key]) !== 64) {
                throw new RuntimeException('Recovery point verification hash missing: ' . $key);
            }
        }
        $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($metaJson) || file_put_contents($dir . '/meta.json', $metaJson) === false) {
            throw new RuntimeException('Unable to write recovery metadata.');
        }
        return ['id' => $id, 'path' => $dir, 'meta' => $meta];
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function verifyRecoveryPoint(string $dir, array $meta): void
    {
        $checks = [
            'application.zip' => $meta['application_sha256'] ?? null,
            'config.php' => $meta['config_sha256'] ?? null,
            'storage.zip' => $meta['storage_sha256'] ?? null,
            (string) ($meta['database_file'] ?? '') => $meta['database_sha256'] ?? null,
        ];
        foreach ($checks as $file => $expected) {
            if (!is_string($expected) || $file === '') {
                throw new RuntimeException('Recovery metadata incomplete.');
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals($expected, $hash)) {
                throw new RuntimeException('Recovery point failed verification: ' . $file);
            }
        }
    }

    /**
     * @param array<string, string> $map logical => absolute
     */
    private function zipPaths(
        string $zipPath,
        array $map,
        bool $excludeUserIni,
        ?string $excludeBackupRoot = null,
    ): void {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create backup archive.');
        }
        try {
            foreach ($map as $logical => $absolute) {
                if (is_file($absolute)) {
                    $zip->addFile($absolute, str_replace('\\', '/', $logical));
                    continue;
                }
                if (!is_dir($absolute)) {
                    throw new RuntimeException('Missing backup source: ' . $logical);
                }
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
                );
                /** @var \SplFileInfo $file */
                foreach ($iterator as $file) {
                    if (!$file->isFile()) {
                        continue;
                    }
                    $path = $file->getPathname();
                    if ($excludeUserIni && strcasecmp($file->getFilename(), '.user.ini') === 0) {
                        continue;
                    }
                    if ($excludeBackupRoot !== null) {
                        $real = realpath($path);
                        $backupReal = realpath($excludeBackupRoot);
                        if ($real !== false && $backupReal !== false && str_starts_with($real, $backupReal)) {
                            continue;
                        }
                    }
                    // Skip update staging locks inside storage backups of update runtime? keep them.
                    $relative = substr($path, strlen($absolute) + 1);
                    $entry = str_replace('\\', '/', $logical . '/' . $relative);
                    $zip->addFile($path, $entry);
                }
            }
        } finally {
            $zip->close();
        }
        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            throw new RuntimeException('Backup archive is empty.');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function backupSqlite(array $config, string $destination): void
    {
        $path = (string) ($config['database']['sqlite']['path'] ?? '');
        if ($path === '' || !is_file($path)) {
            throw new RuntimeException('SQLite database file not found for backup.');
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout=5000');
        // Consistent backup including WAL.
        $pdo->exec('PRAGMA wal_checkpoint(FULL)');
        try {
            $pdo->exec("VACUUM INTO " . $pdo->quote($destination));
        } catch (\Throwable) {
            // Fallback for older SQLite without VACUUM INTO.
            if (!copy($path, $destination)) {
                throw new RuntimeException('Unable to copy SQLite database.');
            }
            foreach (['-wal', '-shm'] as $suffix) {
                if (is_file($path . $suffix)) {
                    @copy($path . $suffix, $destination . $suffix);
                }
            }
        }
        if (!is_file($destination)) {
            throw new RuntimeException('SQLite backup was not created.');
        }
    }

    private function backupMariadb(PDO $pdo, string $destination): void
    {
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'');
        if ($tables === false) {
            throw new RuntimeException('Unable to list MariaDB tables.');
        }
        $fh = fopen($destination, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Unable to write MariaDB dump.');
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n");
        while ($row = $tables->fetch(PDO::FETCH_NUM)) {
            $table = (string) $row[0];
            $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`');
            if ($create === false) {
                fclose($fh);
                throw new RuntimeException('Unable to read CREATE TABLE for ' . $table);
            }
            $createRow = $create->fetch(PDO::FETCH_ASSOC);
            fwrite($fh, 'DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . "`;\n");
            fwrite($fh, (string) ($createRow['Create Table'] ?? '') . ";\n");
            $data = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');
            if ($data === false) {
                fclose($fh);
                throw new RuntimeException('Unable to read table data: ' . $table);
            }
            while ($dataRow = $data->fetch(PDO::FETCH_ASSOC)) {
                $cols = [];
                $vals = [];
                foreach ($dataRow as $col => $val) {
                    $cols[] = '`' . str_replace('`', '``', (string) $col) . '`';
                    if ($val === null) {
                        $vals[] = 'NULL';
                    } else {
                        $vals[] = $pdo->quote((string) $val);
                    }
                }
                fwrite(
                    $fh,
                    'INSERT INTO `' . str_replace('`', '``', $table) . '` (' . implode(',', $cols)
                    . ') VALUES (' . implode(',', $vals) . ");\n"
                );
            }
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
    }
}
