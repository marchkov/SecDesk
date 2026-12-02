<?php

declare(strict_types=1);

/**
 * Standalone recovery helper that does not require vendor/autoload, valid config, or a working DB
 * beyond optional MariaDB client tools. Prefer:
 *   php var/secdesk-update/tools/update-recover.php --root=/path/to/app
 * Copied into the privileged tools directory at the start of each apply.
 *
 * Commands:
 *   php bin/update-recover.php --root=APP status
 *   php bin/update-recover.php --root=APP rollback --confirm
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$options = [];
$command = 'status';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        $parts = explode('=', substr($arg, 2), 2);
        $options[$parts[0]] = $parts[1] ?? true;
    } elseif (!str_starts_with($arg, '-')) {
        $command = $arg;
    }
}

$root = isset($options['root']) && is_string($options['root']) ? rtrim($options['root'], '/\\') : dirname(__DIR__);
$privileged = isset($options['privileged-root']) && is_string($options['privileged-root'])
    ? rtrim($options['privileged-root'], '/\\')
    : $root . '/var/secdesk-update';
$journalPath = $privileged . '/journal.json';
$maintenancePath = $privileged . '/maintenance.json';
$webMaintenance = $root . '/storage/updates/maintenance.json';

function recover_read_json(string $path): array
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

function recover_write_maintenance(string $privilegedPath, string $webPath, bool $enabled, string $reason, string $phase): void
{
    $payload = json_encode([
        'enabled' => $enabled,
        'reason' => $reason,
        'phase' => $phase,
        'since' => gmdate('c'),
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
        throw new RuntimeException('encode failed');
    }
    foreach ([$privilegedPath, $webPath] as $path) {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $tmp = $path . '.partial';
        file_put_contents($tmp, $payload . "\n");
        rename($tmp, $path);
    }
}

function recover_extract_zip(string $zipPath, string $targetRoot): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Unable to open ' . $zipPath);
    }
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
            if (strcasecmp(basename($posix), '.user.ini') === 0 && is_file($targetRoot . '/' . $posix)) {
                continue;
            }
            $dest = $targetRoot . '/' . $posix;
            $dir = dirname($dest);
            if (!is_dir($dir)) {
                mkdir($dir, 0750, true);
            }
            $in = $zip->getStream($name);
            $out = fopen($dest, 'wb');
            if ($in === false || $out === false) {
                throw new RuntimeException('restore stream failed');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        }
    } finally {
        $zip->close();
    }
}

try {
    $journal = recover_read_json($journalPath);
    if ($command === 'status') {
        fwrite(STDOUT, json_encode([
            'root' => $root,
            'privileged_root' => $privileged,
            'journal' => $journal,
            'maintenance' => recover_read_json($maintenancePath),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        exit(0);
    }
    if ($command === 'recover') {
        $command = 'rollback';
        $options['confirm'] = true;
    }
    if ($command !== 'rollback') {
        throw new InvalidArgumentException('Use status|rollback|recover');
    }
    if (empty($options['confirm'])) {
        throw new RuntimeException('Standalone rollback requires --confirm');
    }
    $recoveryPath = (string) ($journal['recovery_path'] ?? '');
    $recoveryId = (string) ($journal['recovery_id'] ?? '');
    if ($recoveryPath === '' && $recoveryId !== '') {
        $recoveryPath = $privileged . '/recovery/' . $recoveryId;
    }
    if ($recoveryPath === '' || !is_dir($recoveryPath)) {
        recover_write_maintenance($maintenancePath, $webMaintenance, true, 'Recovery point missing', 'manual_recovery');
        throw new RuntimeException('Recovery point not found');
    }
    $meta = recover_read_json($recoveryPath . '/meta.json');
    if ($meta === []) {
        throw new RuntimeException('meta.json missing');
    }
    recover_write_maintenance($maintenancePath, $webMaintenance, true, 'Standalone rollback in progress', 'rollback');
    recover_extract_zip($recoveryPath . '/application.zip', $root);
    if (!copy($recoveryPath . '/config.php', $root . '/config/config.php')) {
        throw new RuntimeException('config restore failed');
    }
    recover_extract_zip($recoveryPath . '/storage.zip', $root);

    $driver = (string) ($meta['driver'] ?? 'sqlite');
    if ($driver === 'sqlite') {
        /** @var mixed $cfg */
        $cfg = require $root . '/config/config.php';
        $dbPath = is_array($cfg) ? (string) ($cfg['database']['sqlite']['path'] ?? '') : '';
        if ($dbPath === '') {
            throw new RuntimeException('sqlite path missing');
        }
        foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (!copy($recoveryPath . '/database.sqlite', $dbPath)) {
            throw new RuntimeException('sqlite restore failed');
        }
    } else {
        fwrite(STDERR, "MariaDB restore requires working config and mariadb client; run: php bin/update.php rollback --confirm\n");
        throw new RuntimeException('Use bin/update.php for MariaDB rollback when possible');
    }

    $tmpJournal = [
        'phase' => 'rolled_back',
        'recovery_id' => $meta['id'] ?? $recoveryId,
        'recovery_path' => $recoveryPath,
        'updated_at' => gmdate('c'),
        'result' => ['status' => 'rolled_back', 'via' => 'update-recover.php'],
    ];
    file_put_contents($journalPath, json_encode($tmpJournal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    recover_write_maintenance($maintenancePath, $webMaintenance, false, '', '');
    fwrite(STDOUT, json_encode($tmpJournal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
