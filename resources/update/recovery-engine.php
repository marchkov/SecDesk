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
 * Authoritative journal write + Admin web status mirror (storage/updates/status.json).
 *
 * @param array<string, mixed> $data
 */
function secdesk_recovery_write_journal(string $root, string $privileged, array $data): void
{
    $data['updated_at'] = gmdate('c');
    secdesk_recovery_write_json($privileged . '/journal.json', $data);
    $mirrorPath = $root . '/storage/updates/status.json';
    $plan = is_array($data['plan'] ?? null) ? $data['plan'] : null;
    $mirror = [
        'phase' => $data['phase'] ?? 'idle',
        'plan_id' => $plan['id'] ?? ($data['plan_id'] ?? null),
        'from_version' => $data['from_version'] ?? null,
        'target_version' => $data['target_version'] ?? null,
        'recovery_id' => $data['recovery_id'] ?? null,
        'updated_at' => $data['updated_at'] ?? gmdate('c'),
        'result' => $data['result'] ?? null,
        'error' => isset($data['error']) ? (string) $data['error'] : null,
        'plan' => $plan !== null ? [
            'id' => $plan['id'] ?? null,
            'version' => $plan['version'] ?? null,
            'channel' => $plan['channel'] ?? null,
            'source' => $plan['source'] ?? null,
            'status' => $plan['status'] ?? null,
        ] : null,
        'authoritative' => false,
        'note' => 'Web status mirror only. Privileged journal is authoritative.',
    ];
    try {
        $dir = dirname($mirrorPath);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            return;
        }
        secdesk_recovery_write_json($mirrorPath, $mirror);
    } catch (Throwable) {
        // Mirror must not block privileged recovery, but callers verify phase via journal.
    }
}

/**
 * @param array<string, mixed> $info
 */
function secdesk_recovery_chmod_chgrp(string $path, array $info): void
{
    if (isset($info['mode']) && is_int($info['mode'])) {
        $mode = $info['mode'] & 07777;
        clearstatcache(true, $path);
        $perms = fileperms($path);
        if ($perms === false || (($perms & 07777) !== $mode)) {
            if (!@chmod($path, $mode)) {
                throw new RuntimeException('chmod failed for ' . $path);
            }
            clearstatcache(true, $path);
            $perms = fileperms($path);
            if ($perms === false || (($perms & 0777) !== ($mode & 0777))) {
                throw new RuntimeException('chmod verification failed for ' . $path);
            }
        }
    }
    if (PHP_OS_FAMILY === 'Windows' || !function_exists('chgrp')) {
        return;
    }
    if (isset($info['gid']) && is_int($info['gid'])) {
        clearstatcache(true, $path);
        $current = @filegroup($path);
        if (!is_int($current) || $current !== $info['gid']) {
            if (!@chgrp($path, $info['gid'])) {
                throw new RuntimeException('chgrp failed for ' . $path . ' gid=' . $info['gid']);
            }
            clearstatcache(true, $path);
            $got = @filegroup($path);
            if (!is_int($got) || $got !== $info['gid']) {
                throw new RuntimeException('chgrp verification failed for ' . $path);
            }
        }
    }
    if (
        isset($info['uid']) && is_int($info['uid'])
        && function_exists('posix_geteuid') && function_exists('chown')
        && ((int) posix_geteuid() === 0 || (int) posix_geteuid() === $info['uid'])
    ) {
        if (!@chown($path, $info['uid'])) {
            if ((int) posix_geteuid() === 0) {
                throw new RuntimeException('chown failed for ' . $path);
            }
        }
    }
    if (isset($info['acl']) && is_string($info['acl']) && $info['acl'] !== '') {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['setfacl', '--set-file=-', $path], $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Unable to start setfacl for ' . $path);
        }
        fwrite($pipes[0], $info['acl']);
        fclose($pipes[0]);
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new RuntimeException('setfacl failed for ' . $path . ': ' . trim($stderr));
        }
    }
}

/**
 * @param array<string, mixed> $meta
 * @param array<string, mixed> $config
 * @param array<string, true> $restoredFiles
 */
function secdesk_recovery_apply_fs_metadata(string $root, array $meta, array $config, array $restoredFiles): void
{
    $map = is_array($meta['fs_metadata'] ?? null) ? $meta['fs_metadata'] : [];
    $runtime = (string) ($config['update']['runtime_user'] ?? '');
    $runtimeGid = null;
    if ($runtime !== '' && function_exists('posix_getpwnam')) {
        $pw = posix_getpwnam($runtime);
        if (is_array($pw)) {
            $runtimeGid = (int) $pw['gid'];
        }
    }

    // Apply captured directory metadata (shortest path first).
    $dirs = [];
    $files = [];
    foreach ($map as $relative => $info) {
        if (!is_string($relative) || !is_array($info)) {
            continue;
        }
        if (!empty($info['is_dir'])) {
            $dirs[$relative] = $info;
        } else {
            $files[$relative] = $info;
        }
    }
    uksort($dirs, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
    foreach ($dirs as $relative => $info) {
        $path = $root . '/' . $relative;
        if (is_dir($path) && !is_link($path)) {
            secdesk_recovery_chmod_chgrp($path, $info);
        }
    }
    foreach ($files as $relative => $info) {
        $path = $root . '/' . $relative;
        if (is_file($path) && !is_link($path)) {
            secdesk_recovery_chmod_chgrp($path, $info);
        }
    }

    // Dual-identity defaults for restored files missing from the map.
    foreach (array_keys($restoredFiles) as $relative) {
        if (isset($map[$relative])) {
            continue;
        }
        $path = $root . '/' . $relative;
        if (!is_file($path) || is_link($path)) {
            continue;
        }
        $posix = str_replace('\\', '/', $relative);
        if (str_starts_with($posix, 'storage/')) {
            $mode = 0660;
        } elseif ($posix === 'config/config.php' || str_starts_with($posix, 'config/')) {
            $mode = 0640;
        } else {
            $mode = 0640;
        }
        $info = ['mode' => $mode, 'gid' => $runtimeGid];
        secdesk_recovery_chmod_chgrp($path, $info);
    }

    // Always harden config.php / sqlite from file_modes or defaults.
    secdesk_recovery_restore_modes($root . '/config/config.php', $meta);
}

/**
 * @param array<string, mixed> $config
 */
function secdesk_recovery_run_health_check(string $root, string $privileged, array $config, string $expectedVersion, int $schemaVersion): void
{
    $script = $privileged . '/tools/health-check.php';
    if (!is_file($script) || is_link($script)) {
        throw new RuntimeException('Privileged health-check.php missing after restore');
    }
    $runtime = (string) ($config['update']['runtime_user'] ?? '');
    if ($runtime === '') {
        throw new RuntimeException('update.runtime_user required for post-rollback health check');
    }
    $php = (string) ($config['update']['health_check_php'] ?? '');
    if ($php === '' || !is_file($php)) {
        $php = PHP_BINARY;
    }
    if (!is_file($php)) {
        $php = 'php';
    }
    $args = [$php, $script, $root, $expectedVersion, (string) $schemaVersion, $runtime];
    $sameUser = false;
    if (function_exists('posix_geteuid') && function_exists('posix_getpwnam')) {
        $pw = posix_getpwnam($runtime);
        $sameUser = is_array($pw) && (int) $pw['uid'] === (int) posix_geteuid();
    }
    $cmd = $args;
    if (!$sameUser) {
        $runner = $config['update']['health_check_runner'] ?? null;
        $allowSudo = $config['update']['health_check_allow_sudo'] ?? false;
        $allow = is_bool($allowSudo)
            ? $allowSudo
            : (is_string($allowSudo) && ($allowSudo === '1' || strcasecmp($allowSudo, 'true') === 0));
        if (is_string($runner) && $runner !== '') {
            $cmd = array_merge([$runner], $args);
        } elseif ($allow) {
            if (!str_starts_with($php, '/')) {
                throw new RuntimeException('health_check_php must be absolute for sudo health check');
            }
            $cmd = array_merge(['sudo', '-n', '-u', $runtime, '--'], $args);
        } else {
            throw new RuntimeException(
                'Post-rollback health check cannot switch to runtime_user=' . $runtime
            );
        }
    }
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $descriptors, $pipes, $root);
    if (!is_resource($proc)) {
        throw new RuntimeException('Unable to start post-rollback health check');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException(
            'Post-rollback health check failed: ' . trim($stderr !== '' ? $stderr : $stdout)
        );
    }
    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded) || !isset($decoded['passed']) || !is_array($decoded['passed'])) {
        throw new RuntimeException('Post-rollback health check returned invalid output');
    }
    if (function_exists('posix_getpwnam')) {
        $pw = posix_getpwnam($runtime);
        $reported = $decoded['uid'] ?? null;
        if (is_array($pw) && (is_int($reported) || (is_string($reported) && ctype_digit($reported)))) {
            if ((int) $reported !== (int) $pw['uid']) {
                throw new RuntimeException('Post-rollback health check UID mismatch');
            }
        }
    }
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
    if (array_key_exists('installed_inventory', $meta)) {
        $state = $meta['installed_inventory'];
        if (!is_array($state) || !array_key_exists('present', $state) || !is_bool($state['present'])) {
            throw new RuntimeException('Recovery installed_inventory metadata is invalid');
        }
        $inv = $dir . '/installed-inventory.json';
        if ($state['present'] === true) {
            $expectedInv = strtolower((string) ($state['sha256'] ?? ''));
            if (preg_match('/^[a-f0-9]{64}$/', $expectedInv) !== 1) {
                throw new RuntimeException('Recovery installed inventory checksum is missing');
            }
            if (!is_file($inv) || is_link($inv)) {
                throw new RuntimeException('Missing recovery artifact: installed-inventory.json');
            }
            $invHash = hash_file('sha256', $inv);
            if (!is_string($invHash) || !hash_equals($expectedInv, $invHash)) {
                throw new RuntimeException('Recovery checksum mismatch: installed-inventory.json');
            }
        } elseif (file_exists($inv) || is_link($inv)) {
            throw new RuntimeException('Recovery point recorded inventory absence but a snapshot file exists');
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
 * Privileged recovery tools under resources/update/ must never be unlinked by introduced cleanup
 * (they are restored from application.zip when present in the pre-update tree).
 *
 * @return list<string>
 */
function secdesk_recovery_protected_update_tool_basenames(): array
{
    return [
        'recovery-engine.php',
        'health-check.php',
        'secdesk-health-sudoers.almalinux.example',
    ];
}

function secdesk_recovery_normalize_inventory_path(string $relative): string
{
    $posix = str_replace('\\', '/', $relative);
    $posix = ltrim($posix, '/');
    while (str_starts_with($posix, './')) {
        $posix = substr($posix, 2);
    }
    return $posix;
}

/**
 * Accept path=>hash maps or list-of-paths inventories from journal/meta JSON.
 *
 * @return array<string, true>
 */
function secdesk_recovery_inventory_path_set(array $inventory): array
{
    $out = [];
    foreach ($inventory as $key => $value) {
        if (is_string($key) && $key !== '' && !ctype_digit((string) $key)) {
            $path = secdesk_recovery_normalize_inventory_path($key);
            if ($path !== '') {
                $out[$path] = true;
            }
            continue;
        }
        if (is_string($value) && $value !== '' && str_contains($value, '/')) {
            $path = secdesk_recovery_normalize_inventory_path($value);
            if ($path !== '') {
                $out[$path] = true;
            }
        }
    }
    return $out;
}

function secdesk_recovery_is_protected_update_tool(string $relative): bool
{
    $posix = secdesk_recovery_normalize_inventory_path($relative);
    if (!str_starts_with($posix, 'resources/update/')) {
        return false;
    }
    $base = basename($posix);
    return in_array($base, secdesk_recovery_protected_update_tool_basenames(), true);
}

/**
 * @param array<string, true> $restoredFromBackup
 * @return array<string, true>
 */
function secdesk_recovery_restored_path_set(array $restoredFromBackup): array
{
    $set = [];
    foreach ($restoredFromBackup as $path => $_flag) {
        if (!is_string($path) || $path === '') {
            continue;
        }
        $set[secdesk_recovery_normalize_inventory_path($path)] = true;
    }
    return $set;
}

/**
 * A previous-inventory entry protects a file only when the recovery archive
 * actually restored that path and the bytes match the recorded hash.
 * Stale entries (legacy points, or a snapshot of an already-wrong inventory)
 * do not protect files that were not in the backed-up tree.
 *
 * @param array<string, mixed> $previous
 * @param array<string, true> $restoredFromBackup
 * @return array<string, string> path => sha256
 */
function secdesk_recovery_trusted_previous(string $root, array $previous, array $restoredFromBackup): array
{
    $restored = secdesk_recovery_restored_path_set($restoredFromBackup);
    $trusted = [];
    foreach ($previous as $key => $value) {
        if (!is_string($key) || $key === '' || ctype_digit($key) || !is_string($value)) {
            continue;
        }
        $path = secdesk_recovery_normalize_inventory_path($key);
        $hash = strtolower($value);
        if ($path === '' || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1 || !isset($restored[$path])) {
            continue;
        }
        $absolute = $root . '/' . $path;
        if (!is_file($absolute) || is_link($absolute)) {
            continue;
        }
        $actual = hash_file('sha256', $absolute);
        if (!is_string($actual) || !hash_equals($hash, $actual)) {
            continue;
        }
        $trusted[$path] = $hash;
    }
    ksort($trusted);
    return $trusted;
}

/**
 * @param array<string, string> $files
 */
function secdesk_recovery_inventory_json(array $files): string
{
    $json = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode installed inventory');
    }
    return $json . "\n";
}

function secdesk_recovery_publish_inventory_bytes(string $dest, string $raw, string $expectedHash): void
{
    if (is_link($dest)) {
        throw new RuntimeException('Refusing to publish installed inventory over a symlink');
    }
    $dir = dirname($dest);
    if (!is_dir($dir) || is_link($dir)) {
        throw new RuntimeException('Privileged root missing for inventory restore');
    }
    $tmp = $dest . '.partial-' . bin2hex(random_bytes(8));
    $handle = fopen($tmp, 'wb');
    if ($handle === false) {
        throw new RuntimeException('Unable to create installed inventory temporary file');
    }
    $written = fwrite($handle, $raw);
    fflush($handle);
    if (function_exists('fsync')) {
        fsync($handle);
    }
    fclose($handle);
    if ($written !== strlen($raw)) {
        @unlink($tmp);
        throw new RuntimeException('Incomplete installed inventory write');
    }
    if (!rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to publish installed inventory');
    }
    chmod($dest, 0640);
    clearstatcache(true, $dest);
    if (!is_file($dest) || is_link($dest)) {
        throw new RuntimeException('Installed inventory missing after publish');
    }
    $got = hash_file('sha256', $dest);
    if (!is_string($got) || !hash_equals(strtolower($expectedHash), $got)) {
        throw new RuntimeException('Installed inventory checksum mismatch after publish');
    }
}

function secdesk_recovery_remove_installed_inventory(string $dest): void
{
    if (is_link($dest)) {
        throw new RuntimeException('Refusing to remove a symlinked installed inventory');
    }
    if (!file_exists($dest)) {
        return;
    }
    if (!is_file($dest) || !@unlink($dest)) {
        throw new RuntimeException('Unable to remove installed inventory');
    }
    clearstatcache(true, $dest);
    if (file_exists($dest) || is_link($dest)) {
        throw new RuntimeException('Installed inventory still present after removal');
    }
}

/**
 * @param array<string, string> $files
 */
function secdesk_recovery_publish_inventory_map(string $dest, array $files): void
{
    ksort($files);
    $raw = secdesk_recovery_inventory_json($files);
    secdesk_recovery_publish_inventory_bytes($dest, $raw, hash('sha256', $raw));
}

/**
 * Restore the pre-update installed inventory. Exact bytes when the snapshot
 * matches the restored tree. Stale snapshot entries are dropped. Absence is
 * removal of the file, not an empty document. Legacy points without a snapshot
 * are reconciled the same way and never rewritten from an unverified map.
 *
 * @param array<string, mixed> $meta
 * @param array<string, true> $restoredFromBackup
 */
function secdesk_recovery_restore_installed_inventory(
    string $privileged,
    string $recoveryPath,
    array $meta,
    string $root,
    array $restoredFromBackup,
): string {
    $dest = $privileged . '/installed-inventory.json';
    if (is_link($dest)) {
        throw new RuntimeException('Refusing to restore inventory over a symlink');
    }
    $state = $meta['installed_inventory'] ?? null;
    if (is_array($state) && array_key_exists('present', $state)) {
        if ($state['present'] === true) {
            $src = $recoveryPath . '/installed-inventory.json';
            $expected = strtolower((string) ($state['sha256'] ?? ''));
            if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
                throw new RuntimeException('Installed inventory snapshot checksum is missing');
            }
            if (!is_file($src) || is_link($src)) {
                throw new RuntimeException('Installed inventory snapshot missing');
            }
            $raw = file_get_contents($src);
            if (!is_string($raw) || !hash_equals($expected, hash('sha256', $raw))) {
                throw new RuntimeException('Installed inventory snapshot checksum mismatch');
            }
            $parsed = json_decode($raw, true);
            if (!is_array($parsed)) {
                throw new RuntimeException('Installed inventory snapshot is corrupt');
            }
            $verified = [];
            $stale = false;
            foreach ($parsed as $key => $hash) {
                if (!is_string($key) || $key === '' || ctype_digit($key) || !is_string($hash)) {
                    $stale = true;
                    continue;
                }
                $path = secdesk_recovery_normalize_inventory_path($key);
                $hash = strtolower($hash);
                if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
                    $stale = true;
                    continue;
                }
                $trusted = secdesk_recovery_trusted_previous($root, [$path => $hash], $restoredFromBackup);
                if (!isset($trusted[$path])) {
                    $stale = true;
                    continue;
                }
                $verified[$path] = $hash;
            }
            if ($stale) {
                if ($verified === []) {
                    secdesk_recovery_remove_installed_inventory($dest);
                    return 'reconciled_absent';
                }
                secdesk_recovery_publish_inventory_map($dest, $verified);
                return 'reconciled';
            }
            secdesk_recovery_publish_inventory_bytes($dest, $raw, $expected);
            return 'exact';
        }
        if ($state['present'] === false) {
            secdesk_recovery_remove_installed_inventory($dest);
            return 'absent';
        }
        throw new RuntimeException('installed_inventory.present is invalid');
    }

    $previous = is_array($meta['previous_files'] ?? null) ? $meta['previous_files'] : [];
    $trusted = secdesk_recovery_trusted_previous($root, $previous, $restoredFromBackup);
    if ($trusted === []) {
        secdesk_recovery_remove_installed_inventory($dest);
        return 'reconciled_absent';
    }
    secdesk_recovery_publish_inventory_map($dest, $trusted);
    return 'reconciled';
}

/**
 * Finish a committing crash window only when the new release inventory is durable.
 *
 * @param array<string, mixed> $journal
 */
function secdesk_recovery_publish_commit_inventory(string $privileged, array $journal): void
{
    $incoming = $journal['incoming_files'] ?? null;
    if (!is_array($incoming) || $incoming === []) {
        throw new RuntimeException('Committing crash window is missing incoming inventory');
    }
    $files = [];
    foreach ($incoming as $key => $hash) {
        if (!is_string($key) || $key === '' || ctype_digit($key) || !is_string($hash)) {
            throw new RuntimeException('Committing inventory entry is invalid');
        }
        $path = secdesk_recovery_normalize_inventory_path($key);
        $hash = strtolower($hash);
        if ($path === '' || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
            throw new RuntimeException('Committing inventory entry is invalid');
        }
        $files[$path] = $hash;
    }
    secdesk_recovery_publish_inventory_map($privileged . '/installed-inventory.json', $files);
}

/**
 * Remove release-introduced files that were not present in the pre-update signed inventory
 * and were not restored from application.zip. Dotfiles (e.g. resources/update/.uat-release-marker)
 * are included. Protected recovery tools under resources/update/ are never removed.
 *
 * @param array<string, mixed> $incoming
 * @param array<string, mixed> $previous
 * @param array<string, true> $restoredFromBackup paths restored from application.zip
 */
function secdesk_recovery_remove_introduced(
    string $root,
    array $incoming,
    array $previous,
    array $restoredFromBackup = [],
): void {
    $incomingSet = secdesk_recovery_inventory_path_set($incoming);
    $previousSet = secdesk_recovery_inventory_path_set($previous);
    $restoredSet = [];
    foreach (array_keys($restoredFromBackup) as $path) {
        if (is_string($path) && $path !== '') {
            $restoredSet[secdesk_recovery_normalize_inventory_path($path)] = true;
        }
    }

    foreach ($incomingSet as $relative => $_true) {
        if (isset($previousSet[$relative]) || isset($restoredSet[$relative])) {
            continue;
        }
        if (
            str_contains($relative, '..')
            || str_starts_with($relative, '/')
            || str_starts_with($relative, 'storage/')
        ) {
            continue;
        }
        if (secdesk_recovery_is_protected_update_tool($relative)) {
            continue;
        }
        if (strcasecmp(basename($relative), '.user.ini') === 0) {
            continue;
        }
        $absolute = $root . '/' . $relative;
        if (is_link($absolute)) {
            throw new RuntimeException('Refusing to remove introduced symlink: ' . $relative);
        }
        if (!is_file($absolute)) {
            continue;
        }
        if (!@unlink($absolute)) {
            throw new RuntimeException('Unable to remove introduced update file: ' . $relative);
        }
        if (is_file($absolute)) {
            throw new RuntimeException('Introduced update file still present after unlink: ' . $relative);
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
    secdesk_recovery_chmod_chgrp($path, $info);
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
            secdesk_recovery_write_journal($root, $privileged, [
                'phase' => 'idle',
                'note' => 'Recovered pre-mutation failure window',
            ]);
            return ['status' => 'cleared_pre_mutation', 'phase' => $phase];
        }
        if ($phase === 'committing') {
            // Success is not reported until the new release inventory is durable.
            try {
                secdesk_recovery_publish_commit_inventory($privileged, $journal);
                secdesk_recovery_write_journal($root, $privileged, array_merge($journal, [
                    'phase' => 'succeeded',
                    'note' => 'Completed committing crash window',
                ]));
                secdesk_recovery_set_maintenance($privileged, false, '', '');
            } catch (Throwable $e) {
                secdesk_recovery_set_maintenance(
                    $privileged,
                    true,
                    'Commit window could not publish installed inventory.',
                    'manual_recovery'
                );
                secdesk_recovery_write_journal($root, $privileged, array_merge($journal, [
                    'phase' => 'manual_recovery',
                    'error' => $e->getMessage(),
                ]));
                throw $e;
            }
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
        secdesk_recovery_write_journal($root, $privileged, array_merge($journal, [
            'phase' => 'rolling_back',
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
        $restoredStorage = secdesk_recovery_extract_zip($recoveryPath . '/storage.zip', $root);
        // Trust previous_files only where the backup restored matching bytes.
        // Zip-restored paths stay even when a stale inventory omitted them.
        $trustedPrevious = secdesk_recovery_trusted_previous($root, $previous, $restoredApp);
        secdesk_recovery_remove_introduced($root, $incoming, $trustedPrevious, $restoredApp);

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

        $allRestored = $restoredApp + $restoredStorage;
        $allRestored['config/config.php'] = true;
        secdesk_recovery_apply_fs_metadata($root, $meta, $cfg, $allRestored);

        $inventoryState = secdesk_recovery_restore_installed_inventory(
            $privileged,
            $recoveryPath,
            $meta,
            $root,
            $restoredApp
        );

        $version = (string) ($cfg['app']['version'] ?? ($meta['installed_version'] ?? ''));
        $schema = (int) ($meta['schema_version'] ?? 0);
        secdesk_recovery_run_health_check($root, $privileged, $cfg, $version, $schema);

        $result = [
            'status' => 'rolled_back',
            'restored_version' => $version,
            'recovery_id' => $meta['id'] ?? $recoveryId,
            'engine' => 'recovery-engine.php',
            'health' => 'passed',
            'inventory' => $inventoryState,
        ];
        secdesk_recovery_write_journal($root, $privileged, array_merge($journal, [
            'phase' => 'rolled_back',
            'result' => $result,
            'recovery_id' => $meta['id'] ?? $recoveryId,
            'recovery_path' => $recoveryPath,
            'error' => null,
        ]));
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
            secdesk_recovery_write_journal($root, $privileged, array_merge($journal, [
                'phase' => 'manual_recovery',
                'error' => $e->getMessage(),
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
