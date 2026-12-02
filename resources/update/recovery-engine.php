<?php

declare(strict_types=1);

/**
 * Independently installable SecDesk recovery engine (no vendor/autoload required).
 * Deploy copies this file into update.privileged_root/tools/recovery-engine.php before mutating code.
 *
 * Usage:
 *   php recovery-engine.php --root=APP --privileged-root=PRIV status
 *   php recovery-engine.php --root=APP --privileged-root=PRIV recover
 *   php recovery-engine.php --root=APP --privileged-root=PRIV rollback --confirm
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

/**
 * @param list<string> $argv
 * @return array{command:string,options:array<string,string|bool>}
 */
function secdesk_recovery_parse_argv(array $argv): array
{
    $command = 'status';
    $options = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $parts = explode('=', substr($arg, 2), 2);
            $options[$parts[0]] = $parts[1] ?? true;
        } elseif (!str_starts_with($arg, '-')) {
            $command = $arg;
        }
    }
    return ['command' => $command, 'options' => $options];
}

/**
 * @return array<string, mixed>
 */
function secdesk_recovery_read_json(string $path): array
{
    if (!is_file($path) || is_link($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function secdesk_recovery_assert_no_symlink_ancestors(string $path): void
{
    $current = $path;
    for ($i = 0; $i < 64; $i++) {
        if (is_link($current)) {
            throw new RuntimeException('Symlink rejected: ' . $current);
        }
        $parent = dirname($current);
        if ($parent === $current) {
            break;
        }
        $current = $parent;
    }
}

function secdesk_recovery_write_json(string $path, array $data): void
{
    secdesk_recovery_assert_no_symlink_ancestors(dirname($path));
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create directory for ' . $path);
    }
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        throw new RuntimeException('JSON encode failed');
    }
    $tmp = $path . '.partial-' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to write ' . $path);
    }
    chmod($path, 0640);
}

/**
 * @param resource $handle
 */
function secdesk_recovery_flock_wait($handle, int $operation, int $seconds): void
{
    $deadline = time() + max(1, $seconds);
    do {
        if (flock($handle, $operation | LOCK_NB)) {
            return;
        }
        usleep(200000);
    } while (time() <= $deadline);
    throw new RuntimeException('Timed out waiting for recovery lock');
}

/**
 * @return array{update:resource,writers:resource}
 */
function secdesk_recovery_acquire_locks(string $privileged, int $drainSeconds): array
{
    $updateLock = $privileged . '/update.lock';
    $writersLock = $privileged . '/writers.lock';
    foreach ([$updateLock, $writersLock] as $path) {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Pre-provisioned lock missing: ' . $path);
        }
        secdesk_recovery_assert_no_symlink_ancestors($path);
    }
    $update = fopen($updateLock, 'r+');
    $writers = fopen($writersLock, 'r+');
    if ($update === false || $writers === false) {
        throw new RuntimeException('Unable to open recovery locks (deploy identity required).');
    }
    secdesk_recovery_flock_wait($update, LOCK_EX, 5);
    secdesk_recovery_flock_wait($writers, LOCK_EX, $drainSeconds);
    return ['update' => $update, 'writers' => $writers];
}

/**
 * @param array{update:?resource,writers:?resource} $locks
 */
function secdesk_recovery_release_locks(array $locks): void
{
    foreach (['writers', 'update'] as $key) {
        if (isset($locks[$key]) && is_resource($locks[$key])) {
            flock($locks[$key], LOCK_UN);
            fclose($locks[$key]);
        }
    }
}

function secdesk_recovery_set_maintenance(string $privileged, bool $enabled, string $reason, string $phase): void
{
    secdesk_recovery_write_json($privileged . '/maintenance.json', [
        'enabled' => $enabled,
        'reason' => $enabled ? $reason : null,
        'phase' => $enabled ? $phase : null,
        'since' => $enabled ? gmdate('c') : null,
    ]);
}

function secdesk_recovery_verify_point(string $dir, array $meta): void
{
    secdesk_recovery_assert_no_symlink_ancestors($dir);
    $checks = [
        'application.zip' => $meta['application_sha256'] ?? null,
        'config.php' => $meta['config_sha256'] ?? null,
        'storage.zip' => $meta['storage_sha256'] ?? null,
        (string) ($meta['database_file'] ?? '') => $meta['database_sha256'] ?? null,
    ];
    foreach ($checks as $file => $expected) {
        if (!is_string($expected) || $file === '') {
            throw new RuntimeException('Recovery metadata incomplete');
        }
        $path = $dir . '/' . $file;
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Missing recovery artifact: ' . $file);
        }
        $hash = hash_file('sha256', $path);
        if (!is_string($hash) || !hash_equals($expected, $hash)) {
            throw new RuntimeException('Recovery checksum mismatch: ' . $file);
        }
    }
}

function secdesk_recovery_extract_zip(string $zipPath, string $targetRoot, ?array $expectedFiles = null): array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Unable to open ' . $zipPath);
    }
    $restored = [];
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || str_ends_with($name, '/')) {
                continue;
            }
            $posix = str_replace('\\', '/', $name);
            if (str_contains($posix, '..') || str_starts_with($posix, '/')) {
                throw new RuntimeException('Unsafe recovery path');
            }
            // Never resurrect ephemeral PHP sessions / tmp / updater inbox from archives.
            $rel = str_starts_with($posix, 'storage/') ? substr($posix, strlen('storage/')) : $posix;
            $top = explode('/', $rel, 2)[0];
            if (
                in_array($top, ['sessions', 'tmp', 'temp', 'cache', 'caches', 'updates', 'install'], true)
                || str_starts_with(basename($posix), 'sess_')
                || basename($posix) === '.secdesk-empty-persistent'
            ) {
                continue;
            }
            if (strcasecmp(basename($posix), '.user.ini') === 0 && is_file($targetRoot . '/' . $posix)) {
                continue;
            }
            $dest = $targetRoot . '/' . $posix;
            if (is_link($dest)) {
                throw new RuntimeException('Refusing to restore over symlink: ' . $posix);
            }
            $dir = dirname($dest);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create ' . $dir);
            }
            $in = $zip->getStream($name);
            $tmp = $dest . '.restore-' . bin2hex(random_bytes(4));
            $out = fopen($tmp, 'wb');
            if ($in === false || $out === false) {
                throw new RuntimeException('restore stream failed');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            if (!rename($tmp, $dest)) {
                @unlink($tmp);
                throw new RuntimeException('Unable to publish restored file');
            }
            $restored[$posix] = true;
        }
    } finally {
        $zip->close();
    }
    if (is_array($expectedFiles) && $expectedFiles !== []) {
        foreach ($expectedFiles as $relative => $_hash) {
            if (!is_string($relative) || isset($restored[$relative])) {
                continue;
            }
            // Expected inventory entries that are directories or optional may be absent as files.
        }
    }
    return $restored;
}

/**
 * @param array<string, true> $restoredFromBackup paths restored from application.zip
 */
function secdesk_recovery_remove_introduced(
    string $root,
    array $incoming,
    array $previous,
    array $restoredFromBackup = [],
): void {
    foreach ($incoming as $relative => $_hash) {
        if (!is_string($relative) || $relative === '' || isset($previous[$relative])) {
            continue;
        }
        if (isset($restoredFromBackup[$relative])) {
            continue;
        }
        if (str_contains($relative, '..') || str_starts_with($relative, '/') || str_starts_with($relative, 'storage/')) {
            continue;
        }
        $absolute = $root . '/' . $relative;
        if (is_file($absolute) && !is_link($absolute)) {
            @unlink($absolute);
        }
    }
}

function secdesk_recovery_restore_modes(string $path, array $meta): void
{
    $modes = is_array($meta['file_modes'] ?? null) ? $meta['file_modes'] : [];
    $info = $modes[$path] ?? null;
    if (!is_array($info)) {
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
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('chown') && function_exists('chgrp')) {
        if (isset($info['uid']) && is_int($info['uid'])) {
            @chown($path, $info['uid']);
        }
        if (isset($info['gid']) && is_int($info['gid'])) {
            @chgrp($path, $info['gid']);
        }
    }
}

function secdesk_recovery_find_bin(array $names): ?string
{
    foreach ($names as $name) {
        $lines = [];
        $code = 0;
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ';
        exec($cmd . escapeshellarg($name) . ' 2>/dev/null', $lines, $code);
        if ($code === 0 && isset($lines[0]) && trim($lines[0]) !== '') {
            return trim($lines[0]);
        }
    }
    return null;
}

function secdesk_recovery_restore_sqlite(string $root, string $backupDb, array $meta, array $config): void
{
    $path = (string) ($config['database']['sqlite']['path'] ?? '');
    if ($path === '') {
        throw new RuntimeException('SQLite path missing');
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create SQLite directory');
    }
    foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
        if ((is_file($file) || is_link($file)) && !@unlink($file)) {
            throw new RuntimeException('Unable to remove live SQLite file: ' . $file);
        }
    }
    if (!copy($backupDb, $path)) {
        throw new RuntimeException('SQLite restore copy failed');
    }
    secdesk_recovery_restore_modes($path, $meta);
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $integrity = $pdo->query('PRAGMA integrity_check');
    $result = $integrity !== false ? (string) $integrity->fetchColumn() : '';
    if ($result !== 'ok') {
        throw new RuntimeException('Restored SQLite failed integrity check');
    }
}

function secdesk_recovery_restore_mariadb(array $config, string $dumpFile, array $meta): void
{
    $db = is_array($config['database']['mariadb'] ?? null) ? $config['database']['mariadb'] : [];
    $database = (string) ($meta['mariadb_database'] ?? ($db['database'] ?? ''));
    if ($database === '' || !preg_match('/^[A-Za-z0-9_]+$/', $database)) {
        throw new RuntimeException('Refusing MariaDB restore without dedicated database name');
    }
    $host = (string) ($db['host'] ?? '127.0.0.1');
    $port = (int) ($db['port'] ?? 3306);
    $user = (string) ($db['username'] ?? '');
    $password = (string) ($db['password'] ?? '');
    $client = secdesk_recovery_find_bin(['mariadb', 'mysql']);
    if ($client === null) {
        throw new RuntimeException('mariadb/mysql client required for MariaDB recovery');
    }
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
                throw new RuntimeException('Unsafe table name');
            }
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $pdo = null;

    $args = [$client, '--host=' . $host, '--port=' . (string) $port, '--user=' . $user, '--one-database', $database];
    $env = array_filter(
        array_merge($_ENV, $_SERVER, $password !== '' ? ['MYSQL_PWD' => $password] : []),
        static fn ($v): bool => is_string($v)
    );
    $descriptor = [0 => ['file', $dumpFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($args, $descriptor, $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start MariaDB restore');
    }
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('MariaDB restore failed: ' . trim($stderr !== '' ? $stderr : $stdout));
    }
}

/**
 * @param array<string, string|bool> $options
 * @return array<string, mixed>
 */
function secdesk_recovery_run(string $root, string $privileged, string $command, array $options): array
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $privileged = rtrim(str_replace('\\', '/', $privileged), '/');
    if ($privileged === '' || str_contains($privileged, '/storage/')) {
        throw new RuntimeException('Privileged root invalid or under storage/');
    }
    secdesk_recovery_assert_no_symlink_ancestors($privileged);
    $self = realpath(__FILE__);
    $tools = realpath($privileged . '/tools/recovery-engine.php');
    if ($self === false || ($tools !== false && $self !== $tools && !str_ends_with(str_replace('\\', '/', $self), '/resources/update/recovery-engine.php'))) {
        // Allow repo source or privileged tools copy only.
        $posixSelf = str_replace('\\', '/', (string) $self);
        if (!str_contains($posixSelf, '/resources/update/recovery-engine.php')
            && !str_contains($posixSelf, '/tools/recovery-engine.php')) {
            throw new RuntimeException('Recovery engine must run from resources/update or privileged tools copy');
        }
    }

    $journalPath = $privileged . '/journal.json';
    $journal = secdesk_recovery_read_json($journalPath);
    if ($command === 'status') {
        return [
            'root' => $root,
            'privileged_root' => $privileged,
            'journal' => $journal,
            'maintenance' => secdesk_recovery_read_json($privileged . '/maintenance.json'),
            'engine' => __FILE__,
        ];
    }

    if ($command === 'recover') {
        $phase = (string) ($journal['phase'] ?? 'idle');
        if (in_array($phase, ['idle', 'prepared', 'succeeded', 'rolled_back'], true)) {
            return ['status' => 'noop', 'phase' => $phase];
        }
        if (in_array($phase, ['draining', 'backup', 'failed_before_backup'], true)) {
            secdesk_recovery_set_maintenance($privileged, false, '', '');
            secdesk_recovery_write_json($journalPath, [
                'phase' => 'idle',
                'updated_at' => gmdate('c'),
                'note' => 'Recovered pre-mutation failure window',
            ]);
            return ['status' => 'cleared_pre_mutation', 'phase' => $phase];
        }
        if ($phase === 'committing') {
            // Success-before-inventory/maintenance: finish commit bookkeeping.
            secdesk_recovery_write_json($journalPath, array_merge($journal, [
                'phase' => 'succeeded',
                'updated_at' => gmdate('c'),
                'note' => 'Completed committing crash window',
            ]));
            secdesk_recovery_set_maintenance($privileged, false, '', '');
            return ['status' => 'completed_commit_window'];
        }
        $command = 'rollback';
        $options['confirm'] = true;
    }

    if ($command !== 'rollback') {
        throw new InvalidArgumentException('Use status|rollback|recover');
    }
    if (empty($options['confirm'])) {
        throw new RuntimeException('Rollback requires --confirm');
    }

    $drain = isset($options['drain-seconds']) ? (int) $options['drain-seconds'] : 15;
    $locksHeld = !empty($options['locks-held']);
    $locks = ['update' => null, 'writers' => null];
    if (!$locksHeld) {
        $locks = secdesk_recovery_acquire_locks($privileged, $drain);
    }
    try {
        secdesk_recovery_set_maintenance($privileged, true, 'SecDesk recovery in progress', 'rollback');
        $journal = secdesk_recovery_read_json($journalPath);
        secdesk_recovery_write_json($journalPath, array_merge($journal, [
            'phase' => 'rolling_back',
            'updated_at' => gmdate('c'),
        ]));

        $recoveryPath = (string) ($journal['recovery_path'] ?? '');
        $recoveryId = (string) ($journal['recovery_id'] ?? '');
        if ($recoveryPath === '' && $recoveryId !== '' && preg_match('/^rp-[A-Za-z0-9.\-]{1,96}$/', $recoveryId) === 1) {
            $recoveryPath = $privileged . '/recovery/' . $recoveryId;
        }
        if ($recoveryPath === '' || !is_dir($recoveryPath)) {
            secdesk_recovery_set_maintenance($privileged, true, 'Recovery point missing', 'manual_recovery');
            throw new RuntimeException('Recovery point not found');
        }
        $backupRoot = realpath($privileged . '/recovery');
        $realRecovery = realpath($recoveryPath);
        if ($backupRoot === false || $realRecovery === false || !str_starts_with($realRecovery, $backupRoot)) {
            throw new RuntimeException('Recovery path escapes privileged recovery root');
        }
        $rpBase = basename($realRecovery);
        if (
            preg_match('/^rp-[A-Za-z0-9.\-]{1,96}$/', $rpBase) !== 1
            || str_contains($rpBase, '.partial')
            || str_contains($rpBase, '.failed')
            || !is_file($recoveryPath . '/meta.json')
        ) {
            throw new RuntimeException(
                'Recovery point is incomplete or quarantined and cannot be used for rollback: ' . $rpBase
            );
        }
        $meta = secdesk_recovery_read_json($recoveryPath . '/meta.json');
        if ($meta === []) {
            throw new RuntimeException('meta.json missing');
        }
        secdesk_recovery_verify_point($recoveryPath, $meta);

        $incoming = is_array($journal['incoming_files'] ?? null) ? $journal['incoming_files'] : [];
        $previous = is_array($meta['previous_files'] ?? null) ? $meta['previous_files'] : [];

        $restoredApp = secdesk_recovery_extract_zip($recoveryPath . '/application.zip', $root);
        if (!copy($recoveryPath . '/config.php', $root . '/config/config.php')) {
            throw new RuntimeException('config restore failed');
        }
        secdesk_recovery_restore_modes($root . '/config/config.php', $meta);
        secdesk_recovery_extract_zip($recoveryPath . '/storage.zip', $root);
        // Skip paths restored from the pre-update backup — first-inventory rollbacks
        // would otherwise unlink base install files (e.g. app/Application.php) that
        // appear in incoming but not in an empty previous signed inventory.
        secdesk_recovery_remove_introduced($root, $incoming, $previous, $restoredApp);

        /** @var mixed $cfg */
        $cfg = require $root . '/config/config.php';
        if (!is_array($cfg)) {
            throw new RuntimeException('Restored config invalid');
        }
        $driver = (string) ($meta['driver'] ?? 'sqlite');
        if ($driver === 'sqlite') {
            secdesk_recovery_restore_sqlite($root, $recoveryPath . '/database.sqlite', $meta, $cfg);
        } elseif ($driver === 'mariadb') {
            secdesk_recovery_restore_mariadb($cfg, $recoveryPath . '/database.sql', $meta);
        } else {
            throw new RuntimeException('Unsupported driver');
        }

        $version = (string) ($cfg['app']['version'] ?? ($meta['installed_version'] ?? ''));
        $result = [
            'status' => 'rolled_back',
            'restored_version' => $version,
            'recovery_id' => $meta['id'] ?? $recoveryId,
            'engine' => 'recovery-engine.php',
        ];
        secdesk_recovery_write_json($journalPath, [
            'phase' => 'rolled_back',
            'result' => $result,
            'recovery_id' => $meta['id'] ?? $recoveryId,
            'recovery_path' => $recoveryPath,
            'updated_at' => gmdate('c'),
        ]);
        secdesk_recovery_set_maintenance($privileged, false, '', '');
        return $result;
    } catch (Throwable $e) {
        try {
            secdesk_recovery_set_maintenance(
                $privileged,
                true,
                'Rollback failed. Keep maintenance enabled until manual recovery completes.',
                'manual_recovery'
            );
            $journal = secdesk_recovery_read_json($journalPath);
            secdesk_recovery_write_json($journalPath, array_merge($journal, [
                'phase' => 'manual_recovery',
                'error' => $e->getMessage(),
                'updated_at' => gmdate('c'),
            ]));
        } catch (Throwable) {
        }
        throw $e;
    } finally {
        secdesk_recovery_release_locks($locks);
    }
}

// CLI entry when executed directly.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        $parsed = secdesk_recovery_parse_argv($argv);
        $options = $parsed['options'];
        $root = isset($options['root']) && is_string($options['root'])
            ? $options['root']
            : dirname(__DIR__, 2);
        // When installed under privileged/tools, default root is two levels up from tools only if layout matches.
        if (!isset($options['root']) && str_contains(str_replace('\\', '/', __FILE__), '/tools/recovery-engine.php')) {
            // Prefer --root; fall back to parent of var/
            $guess = dirname(__DIR__, 2);
            if (is_dir($guess . '/app') || is_dir($guess . '/public')) {
                $root = $guess;
            }
        }
        $privileged = isset($options['privileged-root']) && is_string($options['privileged-root'])
            ? $options['privileged-root']
            : (is_string(getenv('SECDESK_PRIVILEGED_ROOT') ?: null) && getenv('SECDESK_PRIVILEGED_ROOT') !== ''
                ? (string) getenv('SECDESK_PRIVILEGED_ROOT')
                : rtrim($root, '/\\') . '/var/secdesk-update');
        $result = secdesk_recovery_run($root, $privileged, $parsed['command'], $options);
        fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
