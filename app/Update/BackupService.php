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
        private readonly string $privilegedRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, string>|null $previousInventory relative => sha256
     * @return array{id:string,path:string,meta:array<string,mixed>}
     */
    public function createRecoveryPoint(
        array $config,
        string $installedVersion,
        ?array $previousInventory = null,
    ): array {
        PathGuard::assertSafeDirectory($this->backupRoot, true, 0750);
        $id = 'rp-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(4));
        PathGuard::assertRecoveryId($id);
        $dir = $this->backupRoot . DIRECTORY_SEPARATOR . $id;
        PathGuard::assertSafeDirectory($dir, true, 0750);

        $codeZip = $dir . DIRECTORY_SEPARATOR . 'application.zip';
        // Every path the updater may replace must be present for rollback.
        $codeMap = [
            'app' => $this->projectRoot . '/app',
            'bin' => $this->projectRoot . '/bin',
            'database' => $this->projectRoot . '/database',
            'docs' => $this->projectRoot . '/docs',
            'lang' => $this->projectRoot . '/lang',
            'public' => $this->projectRoot . '/public',
            'resources' => $this->projectRoot . '/resources',
            'vendor' => $this->projectRoot . '/vendor',
            'composer.json' => $this->projectRoot . '/composer.json',
            'composer.lock' => $this->projectRoot . '/composer.lock',
            'CHANGELOG.md' => $this->projectRoot . '/CHANGELOG.md',
            'README.md' => $this->projectRoot . '/README.md',
            'LICENSE' => $this->projectRoot . '/LICENSE',
            'ARCHITECTURE.md' => $this->projectRoot . '/ARCHITECTURE.md',
            'REQUIREMENTS.md' => $this->projectRoot . '/REQUIREMENTS.md',
            'SECURITY.md' => $this->projectRoot . '/SECURITY.md',
            'DATABASE.md' => $this->projectRoot . '/DATABASE.md',
            'CONTEXT.md' => $this->projectRoot . '/CONTEXT.md',
            'AGENTS.md' => $this->projectRoot . '/AGENTS.md',
            'STATUS.md' => $this->projectRoot . '/STATUS.md',
            'ROADMAP.md' => $this->projectRoot . '/ROADMAP.md',
            'config/config.example.php' => $this->projectRoot . '/config/config.example.php',
        ];
        $existing = [];
        foreach ($codeMap as $logical => $absolute) {
            if (is_file($absolute) || is_dir($absolute)) {
                $existing[$logical] = $absolute;
            }
        }
        if ($existing === []) {
            throw new RuntimeException('No application paths available for recovery backup.');
        }
        $this->zipPaths($codeZip, $existing, excludeUserIni: true);

        $configSrc = $this->projectRoot . '/config/config.php';
        if (!is_file($configSrc) || is_link($configSrc) || !copy($configSrc, $dir . '/config.php')) {
            throw new RuntimeException('Unable to back up configuration.');
        }
        $this->assertCompleteFile($dir . '/config.php');

        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        if ($driver === 'sqlite') {
            $this->backupSqlite($config, $dir . '/database.sqlite');
        } elseif ($driver === 'mariadb') {
            $this->backupMariadb($config, $dir . '/database.sql');
        } else {
            throw new RuntimeException('Unsupported database driver for backup.');
        }

        $storageZip = $dir . DIRECTORY_SEPARATOR . 'storage.zip';
        $this->zipPaths(
            $storageZip,
            ['storage' => $this->projectRoot . '/storage'],
            excludeUserIni: false,
            excludeAbsoluteRoots: [
                $this->backupRoot,
                $this->privilegedRoot,
                $this->projectRoot . '/storage/updates',
                $this->sqlitePath($config),
            ],
        );

        $meta = [
            'id' => $id,
            'created_at' => gmdate('c'),
            'installed_version' => $installedVersion,
            'driver' => $driver,
            'application_sha256' => hash_file('sha256', $codeZip),
            'config_sha256' => hash_file('sha256', $dir . '/config.php'),
            'storage_sha256' => hash_file('sha256', $storageZip),
            'database_file' => $driver === 'sqlite' ? 'database.sqlite' : 'database.sql',
            'previous_files' => $previousInventory ?? [],
            'file_modes' => $this->captureModes([
                $this->projectRoot . '/config/config.php',
                $this->sqlitePath($config),
            ]),
        ];
        if ($driver === 'mariadb') {
            $meta['mariadb_database'] = (string) ($config['database']['mariadb']['database'] ?? '');
        }
        $dbFile = $dir . '/' . $meta['database_file'];
        $meta['database_sha256'] = hash_file('sha256', $dbFile);
        foreach (['application_sha256', 'config_sha256', 'storage_sha256', 'database_sha256'] as $key) {
            if (!is_string($meta[$key]) || strlen($meta[$key]) !== 64) {
                throw new RuntimeException('Recovery point verification hash missing: ' . $key);
            }
        }
        $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($metaJson)) {
            throw new RuntimeException('Unable to encode recovery metadata.');
        }
        PathGuard::writeFileVerified($dir . '/meta.json', $metaJson . "\n");
        $this->assertCompleteFile($dir . '/meta.json');
        return ['id' => $id, 'path' => $dir, 'meta' => $meta];
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function verifyRecoveryPoint(string $dir, array $meta): void
    {
        PathGuard::assertNoSymlinkAncestors($dir);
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
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('Recovery artifact missing: ' . $file);
            }
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals($expected, $hash)) {
                throw new RuntimeException('Recovery point failed verification: ' . $file);
            }
        }
    }

    /**
     * @param array<string, string> $map logical => absolute
     * @param list<string|null> $excludeAbsoluteRoots
     */
    private function zipPaths(
        string $zipPath,
        array $map,
        bool $excludeUserIni,
        array $excludeAbsoluteRoots = [],
    ): void {
        $excludeReals = [];
        foreach ($excludeAbsoluteRoots as $root) {
            if (!is_string($root) || $root === '') {
                continue;
            }
            foreach ([$root, $root . '-wal', $root . '-shm'] as $candidate) {
                $real = realpath($candidate);
                if ($real !== false) {
                    $excludeReals[] = $real;
                } elseif (is_file($candidate) || is_dir($candidate)) {
                    $excludeReals[] = str_replace('\\', '/', $candidate);
                }
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create backup archive.');
        }
        $added = 0;
        try {
            foreach ($map as $logical => $absolute) {
                if (is_link($absolute)) {
                    throw new RuntimeException('Refusing to archive symlink source: ' . $logical);
                }
                if (is_file($absolute)) {
                    if (!$zip->addFile($absolute, str_replace('\\', '/', $logical))) {
                        throw new RuntimeException('Unable to add file to backup archive.');
                    }
                    $added++;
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
                    $path = $file->getPathname();
                    if ($file->isLink()) {
                        continue;
                    }
                    if (!$file->isFile()) {
                        continue;
                    }
                    if ($excludeUserIni && strcasecmp($file->getFilename(), '.user.ini') === 0) {
                        continue;
                    }
                    if ($this->isExcluded($path, $excludeReals)) {
                        continue;
                    }
                    // Skip updater runtime under storage/updates entirely.
                    $posix = str_replace('\\', '/', $path);
                    if (str_contains($posix, '/storage/updates/')) {
                        continue;
                    }
                    $relative = substr($path, strlen($absolute) + 1);
                    $entry = str_replace('\\', '/', $logical . '/' . $relative);
                    if (!$zip->addFile($path, $entry)) {
                        throw new RuntimeException('Unable to add archive entry: ' . $entry);
                    }
                    $added++;
                }
            }
        } finally {
            if ($zip->close() !== true) {
                throw new RuntimeException('Unable to finalize backup archive.');
            }
        }
        if (!is_file($zipPath) || filesize($zipPath) === 0 || $added === 0) {
            throw new RuntimeException('Backup archive is empty or incomplete.');
        }
        $this->assertCompleteFile($zipPath);
    }

    /**
     * @param list<string> $excludeReals
     */
    private function isExcluded(string $path, array $excludeReals): bool
    {
        $real = realpath($path);
        $normalized = $real !== false ? $real : str_replace('\\', '/', $path);
        foreach ($excludeReals as $root) {
            $rootTrimmed = rtrim($root, '/\\');
            $normalizedPosix = str_replace('\\', '/', $normalized);
            $rootPosix = rtrim(str_replace('\\', '/', $root), '/');
            if (
                $normalized === $root
                || str_starts_with($normalized, $rootTrimmed . DIRECTORY_SEPARATOR)
                || str_starts_with($normalizedPosix, $rootPosix . '/')
            ) {
                return true;
            }
        }
        $base = basename($path);
        if (str_ends_with($base, '-wal') || str_ends_with($base, '-shm')) {
            return true;
        }
        if (preg_match('/\.sqlite(-\w+)?$/i', $base) === 1) {
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function backupSqlite(array $config, string $destination): void
    {
        $path = $this->sqlitePath($config);
        if ($path === '' || !is_file($path) || is_link($path)) {
            throw new RuntimeException('SQLite database file not found for backup.');
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout=5000');
        $pdo->exec('PRAGMA wal_checkpoint(FULL)');
        try {
            $pdo->exec('VACUUM INTO ' . $pdo->quote($destination));
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'SQLite VACUUM INTO failed; live-file-copy fallback is not permitted: ' . $e->getMessage(),
                0,
                $e
            );
        }
        $pdo = null;
        if (!is_file($destination)) {
            throw new RuntimeException('SQLite backup was not created.');
        }
        $this->assertCompleteFile($destination);
        $verify = new PDO('sqlite:' . $destination);
        $verify->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $integrity = $verify->query('PRAGMA integrity_check');
        $result = $integrity !== false ? (string) $integrity->fetchColumn() : '';
        if ($result !== 'ok') {
            throw new RuntimeException('SQLite backup failed integrity check.');
        }
        $verify = null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function backupMariadb(array $config, string $destination): void
    {
        $db = $config['database']['mariadb'] ?? [];
        if (!is_array($db)) {
            throw new RuntimeException('MariaDB configuration missing.');
        }
        $database = (string) ($db['database'] ?? '');
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $port = (int) ($db['port'] ?? 3306);
        $user = (string) ($db['username'] ?? '');
        $password = (string) ($db['password'] ?? '');
        if ($database === '' || $user === '') {
            throw new RuntimeException('MariaDB database/username required for backup.');
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new RuntimeException('MariaDB database name contains unsafe characters.');
        }

        $dumpBin = $this->findBinary(['mariadb-dump', 'mysqldump']);
        if ($dumpBin === null) {
            throw new RuntimeException('mariadb-dump/mysqldump is required for consistent MariaDB backups.');
        }

        $args = [
            $dumpBin,
            '--host=' . $host,
            '--port=' . (string) $port,
            '--user=' . $user,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            '--add-drop-table',
            '--default-character-set=utf8mb4',
            '--result-file=' . $destination,
            '--databases',
            $database,
        ];
        $env = null;
        if ($password !== '') {
            // Avoid argv password exposure where possible.
            $env = array_merge($_ENV, $_SERVER, ['MYSQL_PWD' => $password]);
            // Filter non-string env values.
            $env = array_filter($env, static fn ($v): bool => is_string($v));
        }

        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($args, $descriptor, $pipes, null, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start MariaDB dump process.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 || !is_file($destination) || filesize($destination) === 0) {
            throw new RuntimeException('MariaDB dump failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
        $this->assertCompleteFile($destination);
    }

    /**
     * @param list<string> $names
     */
    private function findBinary(array $names): ?string
    {
        foreach ($names as $name) {
            $which = stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'where' : 'command -v';
            $cmd = $which . ' ' . escapeshellarg($name);
            $lines = [];
            $code = 0;
            exec($cmd . ' 2>NUL', $lines, $code);
            if ($code === 0 && isset($lines[0]) && is_string($lines[0]) && $lines[0] !== '') {
                return trim($lines[0]);
            }
            // POSIX fallback
            $lines = [];
            exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $lines, $code);
            if ($code === 0 && isset($lines[0]) && trim($lines[0]) !== '') {
                return trim($lines[0]);
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function sqlitePath(array $config): string
    {
        return (string) ($config['database']['sqlite']['path'] ?? '');
    }

    /**
     * @param list<string|null> $paths
     * @return array<string, array{mode:?int,uid:?int,gid:?int}>
     */
    private function captureModes(array $paths): array
    {
        $out = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '' || !file_exists($path)) {
                continue;
            }
            $perms = fileperms($path);
            $owner = function_exists('fileowner') ? @fileowner($path) : null;
            $group = function_exists('filegroup') ? @filegroup($path) : null;
            $out[$path] = [
                'mode' => $perms !== false ? ($perms & 0777) : null,
                'uid' => is_int($owner) ? $owner : null,
                'gid' => is_int($group) ? $group : null,
            ];
        }
        return $out;
    }

    private function assertCompleteFile(string $path): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) === 0) {
            throw new RuntimeException('Incomplete backup write: ' . $path);
        }
    }
}
