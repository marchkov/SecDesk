<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
use ZipArchive;

/**
 * Creates verified recovery points before updates.
 *
 * Recovery artifacts are deploy/root private (dirs 0700, files 0600) from creation.
 * Storage archives follow StorageBackupPolicy (ephemeral excluded; unreadable persistent fails closed).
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
        $this->ensurePrivateBackupRoot();
        $id = 'rp-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(4));
        PathGuard::assertRecoveryId($id);
        $finalDir = $this->backupRoot . DIRECTORY_SEPARATOR . $id;
        $partialDir = $finalDir . '.partial';
        if (is_dir($partialDir) || is_dir($finalDir)) {
            throw new RuntimeException('Recovery point directory already exists for id ' . $id);
        }
        PathGuard::assertSafeDirectory($partialDir, true, 0700);
        $this->privatizePath($partialDir);

        try {
            $codeZip = $partialDir . DIRECTORY_SEPARATOR . 'application.zip';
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
                'THIRD_PARTY_NOTICES.md' => $this->projectRoot . '/THIRD_PARTY_NOTICES.md',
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
            $this->zipPaths($codeZip, $existing, excludeUserIni: true, allowEmpty: false);

            $configSrc = $this->projectRoot . '/config/config.php';
            $configDst = $partialDir . '/config.php';
            if (!is_file($configSrc) || is_link($configSrc) || !copy($configSrc, $configDst)) {
                throw new RuntimeException('Unable to back up configuration.');
            }
            $this->privatizePath($configDst);
            $this->assertCompleteFile($configDst);

            $driver = (string) ($config['database']['driver'] ?? 'sqlite');
            if ($driver === 'sqlite') {
                $this->backupSqlite($config, $partialDir . '/database.sqlite');
            } elseif ($driver === 'mariadb') {
                $this->backupMariadb($config, $partialDir . '/database.sql');
            } else {
                throw new RuntimeException('Unsupported database driver for backup.');
            }

            $storageZip = $partialDir . DIRECTORY_SEPARATOR . 'storage.zip';
            $this->zipPaths(
                $storageZip,
                ['storage' => $this->projectRoot . '/storage'],
                excludeUserIni: false,
                allowEmpty: true,
                applyStoragePolicy: true,
                excludeAbsoluteRoots: [
                    $this->backupRoot,
                    $this->privilegedRoot,
                    $this->projectRoot . '/storage/updates',
                    $this->sqlitePath($config),
                ],
            );

            $inventory = $this->snapshotInstalledInventory($partialDir, $previousInventory);
            $meta = [
                'id' => $id,
                'created_at' => gmdate('c'),
                'installed_version' => $installedVersion,
                'driver' => $driver,
                'application_sha256' => hash_file('sha256', $codeZip),
                'config_sha256' => hash_file('sha256', $configDst),
                'storage_sha256' => hash_file('sha256', $storageZip),
                'database_file' => $driver === 'sqlite' ? 'database.sqlite' : 'database.sql',
                'previous_files' => $inventory['files'],
                'installed_inventory' => $inventory['state'],
                'file_modes' => $this->captureModes([
                    $this->projectRoot . '/config/config.php',
                    $this->sqlitePath($config),
                ]),
                'fs_metadata' => (new FilesystemMetadata())->captureProject($this->projectRoot, $config),
                'schema_version' => $this->detectSchemaVersion($config),
                'storage_policy' => 'persistent_v1',
            ];
            if ($driver === 'mariadb') {
                $meta['mariadb_database'] = (string) ($config['database']['mariadb']['database'] ?? '');
            }
            $dbFile = $partialDir . '/' . $meta['database_file'];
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
            $metaPath = $partialDir . '/meta.json';
            PathGuard::writeFileVerified($metaPath, $metaJson . "\n");
            $this->privatizePath($metaPath);
            $this->assertCompleteFile($metaPath);
            $this->verifyRecoveryPoint($partialDir, $meta);

            if (!rename($partialDir, $finalDir)) {
                throw new RuntimeException('Unable to publish verified recovery point ' . $id);
            }
            $this->privatizePath($finalDir);
            return ['id' => $id, 'path' => $finalDir, 'meta' => $meta];
        } catch (\Throwable $e) {
            $this->quarantineIncomplete($partialDir, $id, $e->getMessage());
            throw $e;
        }
    }

    /**
     * Move or mark an incomplete recovery directory so it cannot be selected for rollback.
     * Never deletes previously verified recovery points.
     */
    public function quarantineIncomplete(string $dir, string $id, string $reason): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $base = basename($dir);
        if (!str_ends_with($base, '.partial') && !str_starts_with($base, 'rp-')) {
            return;
        }
        // Never touch a published verified point.
        $published = $this->backupRoot . DIRECTORY_SEPARATOR . $id;
        if (is_dir($published) && realpath($dir) === realpath($published)) {
            return;
        }
        $failed = $this->backupRoot . DIRECTORY_SEPARATOR . $id . '.failed';
        if (is_dir($failed)) {
            $failed .= '-' . bin2hex(random_bytes(3));
        }
        $note = $dir . DIRECTORY_SEPARATOR . 'INCOMPLETE.txt';
        @file_put_contents(
            $note,
            'Incomplete recovery point quarantined at ' . gmdate('c') . "\n" . $reason . "\n"
        );
        $this->privatizePath($note);
        if (!@rename($dir, $failed)) {
            // Last resort: leave .partial in place (still rejected by isSelectableRecoveryPoint).
            return;
        }
        $this->privatizePath($failed);
    }

    public static function isSelectableRecoveryPoint(string $dir): bool
    {
        $base = basename($dir);
        if (preg_match(PathGuard::RECOVERY_ID_PATTERN, $base) !== 1) {
            return false;
        }
        if (str_contains($base, '.partial') || str_contains($base, '.failed')) {
            return false;
        }
        if (!is_dir($dir) || is_link($dir) || !is_file($dir . '/meta.json')) {
            return false;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $meta
     */
    public function verifyRecoveryPoint(string $dir, array $meta): void
    {
        if (!self::isSelectableRecoveryPoint($dir) && !str_ends_with(basename($dir), '.partial')) {
            throw new RuntimeException('Recovery point is not selectable: ' . basename($dir));
        }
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
        $this->verifyInstalledInventorySnapshot($dir, $meta);
    }

    /**
     * Copy the privileged installed inventory, or record its absence.
     * The supplied map must match the file. A mismatch fails closed.
     *
     * @param array<string, string>|null $supplied
     * @return array{files:array<string, string>, state:array{present:bool, sha256?:string}}
     */
    private function snapshotInstalledInventory(string $partialDir, ?array $supplied): array
    {
        $source = $this->privilegedRoot . DIRECTORY_SEPARATOR . 'installed-inventory.json';
        if (is_link($source)) {
            throw new RuntimeException('Refusing to snapshot a symlinked installed inventory.');
        }
        $files = [];
        $state = ['present' => false];
        if (is_file($source)) {
            $raw = file_get_contents($source);
            if (!is_string($raw) || $raw === '') {
                throw new RuntimeException('Unable to read installed inventory for the recovery snapshot.');
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new RuntimeException('installed-inventory.json is corrupt; refusing to snapshot.');
            }
            $files = $this->normalizeInventoryMap($decoded);
            $hash = hash('sha256', $raw);
            $dest = $partialDir . DIRECTORY_SEPARATOR . 'installed-inventory.json';
            PathGuard::writeFileVerified($dest, $raw);
            $this->privatizePath($dest);
            $this->assertCompleteFile($dest);
            $state = ['present' => true, 'sha256' => $hash];
        } elseif (file_exists($source)) {
            throw new RuntimeException('Installed inventory path is not a regular file.');
        }

        if ($supplied !== null) {
            $normalized = $this->normalizeInventoryMap($supplied);
            if ($normalized != $files) {
                throw new RuntimeException(
                    'Refusing recovery point: supplied previous inventory does not match installed-inventory.json.'
                );
            }
        }

        return ['files' => $files, 'state' => $state];
    }

    /**
     * @param array<mixed> $files
     * @return array<string, string>
     */
    private function normalizeInventoryMap(array $files): array
    {
        $out = [];
        foreach ($files as $relative => $hash) {
            if (!is_string($relative) || !is_string($hash) || ctype_digit($relative)) {
                continue;
            }
            $relative = str_replace('\\', '/', $relative);
            $hash = strtolower($hash);
            if (
                $relative === ''
                || str_contains($relative, '..')
                || str_starts_with($relative, '/')
                || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
            ) {
                continue;
            }
            $out[$relative] = $hash;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function verifyInstalledInventorySnapshot(string $dir, array $meta): void
    {
        if (!array_key_exists('installed_inventory', $meta)) {
            return;
        }
        $state = $meta['installed_inventory'];
        if (!is_array($state) || !array_key_exists('present', $state) || !is_bool($state['present'])) {
            throw new RuntimeException('Recovery installed_inventory metadata is invalid.');
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'installed-inventory.json';
        if ($state['present'] === true) {
            $expected = $state['sha256'] ?? null;
            if (!is_string($expected) || preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
                throw new RuntimeException('Recovery installed inventory checksum is missing.');
            }
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('Recovery artifact missing: installed-inventory.json');
            }
            $hash = hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals($expected, $hash)) {
                throw new RuntimeException('Recovery point failed verification: installed-inventory.json');
            }
            return;
        }
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Recovery point recorded inventory absence but a snapshot file exists.');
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
        bool $allowEmpty = false,
        bool $applyStoragePolicy = false,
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

        $tmpZip = $zipPath . '.partial-' . bin2hex(random_bytes(4));
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create backup archive.');
        }
        $added = 0;
        try {
            foreach ($map as $logical => $absolute) {
                if (is_link($absolute)) {
                    throw new RuntimeException('Refusing to archive symlink source: ' . $logical);
                }
                if (is_file($absolute)) {
                    $this->assertReadablePersistent($absolute, $logical, $applyStoragePolicy, '');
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
                    if ($file->isLink() || !$file->isFile()) {
                        continue;
                    }
                    if ($excludeUserIni && strcasecmp($file->getFilename(), '.user.ini') === 0) {
                        continue;
                    }
                    if ($this->isExcluded($path, $excludeReals)) {
                        continue;
                    }
                    $posix = str_replace('\\', '/', $path);
                    if (str_contains($posix, '/storage/updates/')) {
                        continue;
                    }
                    $relative = substr($path, strlen($absolute) + 1);
                    $relativePosix = str_replace('\\', '/', $relative);
                    if ($applyStoragePolicy && StorageBackupPolicy::isEphemeralRelative($relativePosix)) {
                        continue;
                    }
                    $entry = str_replace('\\', '/', $logical . '/' . $relative);
                    $this->assertReadablePersistent($path, $entry, $applyStoragePolicy, $relativePosix);
                    if (!$zip->addFile($path, $entry)) {
                        throw new RuntimeException('Unable to add archive entry: ' . $entry);
                    }
                    $added++;
                }
            }
            // Valid empty persistent archive (all storage ephemeral/excluded).
            if ($allowEmpty && $added === 0) {
                if (!$zip->addFromString('storage/.secdesk-empty-persistent', "# no persistent storage files\n")) {
                    throw new RuntimeException('Unable to create empty persistent storage archive.');
                }
                $added++;
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($tmpZip);
            throw $e;
        }
        if ($zip->close() !== true) {
            @unlink($tmpZip);
            throw new RuntimeException('Unable to finalize backup archive.');
        }
        if (!is_file($tmpZip) || filesize($tmpZip) === 0) {
            @unlink($tmpZip);
            throw new RuntimeException('Backup archive is missing or empty after finalize.');
        }
        if (!$allowEmpty && $added === 0) {
            @unlink($tmpZip);
            throw new RuntimeException('Backup archive is empty or incomplete.');
        }
        if (!rename($tmpZip, $zipPath)) {
            @unlink($tmpZip);
            throw new RuntimeException('Unable to publish backup archive.');
        }
        $this->privatizePath($zipPath);
        $this->assertCompleteFile($zipPath);
    }

    private function assertReadablePersistent(
        string $path,
        string $label,
        bool $applyStoragePolicy,
        string $relativePosix,
    ): void {
        if ($applyStoragePolicy && $relativePosix !== '' && StorageBackupPolicy::isEphemeralRelative($relativePosix)) {
            return;
        }
        if (!is_readable($path)) {
            $owner = function_exists('fileowner') ? @fileowner($path) : null;
            $perms = @fileperms($path);
            $mode = is_int($perms) ? substr(sprintf('%o', $perms), -4) : '????';
            throw new RuntimeException(
                'Persistent storage file is not readable by the deploy identity during backup: '
                . $label
                . ' (mode=' . $mode
                . ', uid=' . (is_int($owner) ? (string) $owner : '?')
                . '). Ephemeral paths such as storage/sessions are excluded; '
                . 'unreadable persistent data fails closed.'
            );
        }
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
        $this->privatizePath($destination);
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
            $env = array_merge($_ENV, $_SERVER, ['MYSQL_PWD' => $password]);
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
        $this->privatizePath($destination);
        $this->assertCompleteFile($destination);
    }

    /**
     * @param list<string> $names
     */
    private function findBinary(array $names): ?string
    {
        foreach ($names as $name) {
            $lines = [];
            $code = 0;
            exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $lines, $code);
            if ($code === 0 && isset($lines[0]) && trim($lines[0]) !== '') {
                return trim($lines[0]);
            }
            if (stripos(PHP_OS_FAMILY, 'Windows') === 0) {
                $lines = [];
                exec('where ' . escapeshellarg($name) . ' 2>NUL', $lines, $code);
                if ($code === 0 && isset($lines[0]) && is_string($lines[0]) && $lines[0] !== '') {
                    return trim($lines[0]);
                }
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

    private function ensurePrivateBackupRoot(): void
    {
        PathGuard::assertSafeDirectory($this->backupRoot, true, 0700);
        $this->privatizePath($this->backupRoot);
    }

    private function privatizePath(string $path): void
    {
        if (!file_exists($path) || is_link($path)) {
            return;
        }
        if (is_dir($path)) {
            @chmod($path, 0700);
            return;
        }
        @chmod($path, 0600);
    }

    private function assertCompleteFile(string $path): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) === 0) {
            throw new RuntimeException('Incomplete backup write: ' . $path);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function detectSchemaVersion(array $config): int
    {
        try {
            $pdo = (new \SecDesk\Database\ConnectionFactory())->createFromConfig($config);
            return \SecDesk\Database\MigrationManager::fromProjectRoot($this->projectRoot)->currentVersion($pdo);
        } catch (\Throwable) {
            return 0;
        }
    }
}
