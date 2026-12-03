<?php

/**
 * Disposable UAT helper. Not part of the release ZIP and not a product feature.
 *
 * Starts `apply` and SIGKILLs it only after the journal has reached a real
 * mutation phase (applying, migrating, or health) and a selectable recovery
 * point is on disk. A fixed sleep is not used.
 *
 * Usage:
 *   SECDESK_UAT_INTERRUPT=1 php bin/uat-interrupt-apply.php --root=/path/to/install --plan=upd-...
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$allow = getenv('SECDESK_UAT_INTERRUPT');
if (!is_string($allow) || ($allow !== '1' && strcasecmp($allow, 'true') !== 0)) {
    fwrite(STDERR, "Refusing to run without SECDESK_UAT_INTERRUPT=1. This helper is disposable UAT only.\n");
    exit(2);
}

$root = '';
$plan = '';
$rawArgv = $_SERVER['argv'] ?? [];
$cliArgs = is_array($rawArgv) ? $rawArgv : [];
foreach (array_slice($cliArgs, 1) as $arg) {
    if (!is_string($arg)) {
        continue;
    }
    if (str_starts_with($arg, '--root=')) {
        $root = substr($arg, 7);
    } elseif (str_starts_with($arg, '--plan=')) {
        $plan = substr($arg, 7);
    }
}

if ($root === '' || $plan === '' || !is_dir($root) || preg_match('/^upd-[A-Za-z0-9.\-]{1,96}$/', $plan) !== 1) {
    fwrite(STDERR, "Usage: SECDESK_UAT_INTERRUPT=1 php bin/uat-interrupt-apply.php --root=INSTALL --plan=upd-...\n");
    exit(2);
}

$root = rtrim(str_replace('\\', '/', $root), '/');
$update = $root . '/bin/update.php';
$journalPath = $root . '/var/secdesk-update/journal.json';
if (!is_file($update)) {
    fwrite(STDERR, "bin/update.php not found under {$root}\n");
    exit(2);
}

$cmd = [PHP_BINARY, $update, 'apply', '--plan=' . $plan];
$descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$process = proc_open($cmd, $descriptor, $pipes, $root);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start apply\n");
    exit(1);
}
fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

$deadline = time() + 180;
$signaled = false;
$observedPhase = '';
$recoveryId = '';
while (true) {
    $status = proc_get_status($process);
    if ($status['running'] !== true) {
        break;
    }
    $snapshot = uat_interrupt_read_mutation($root, $journalPath);
    if ($snapshot !== null) {
        $observedPhase = $snapshot['phase'];
        $recoveryId = $snapshot['recovery_id'];
        if ($status['pid'] > 0 && function_exists('posix_kill')) {
            posix_kill($status['pid'], 9);
        } else {
            proc_terminate($process, 9);
        }
        $signaled = true;
        break;
    }
    if (time() >= $deadline) {
        break;
    }
    usleep(50000);
}

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($process);

if (!$signaled) {
    fwrite(STDERR, "Apply ended before a mutating phase with a recovery point.\n");
    fwrite(STDERR, is_string($stderr) && $stderr !== '' ? $stderr : (is_string($stdout) ? $stdout : ''));
    exit(1);
}

$after = uat_interrupt_read_mutation($root, $journalPath);
if ($after === null) {
    $raw = is_file($journalPath) ? file_get_contents($journalPath) : '';
    fwrite(STDERR, "Process was killed but the journal is no longer a crash window.\n");
    fwrite(STDERR, is_string($raw) ? $raw : '');
    exit(1);
}

fwrite(STDOUT, json_encode([
    'interrupted' => true,
    'phase' => $after['phase'],
    'recovery_id' => $after['recovery_id'],
    'observed_phase' => $observedPhase,
    'recovery_id_at_signal' => $recoveryId,
    'next' => 'php bin/update.php recover',
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL);
exit(0);

/**
 * @return array{phase:string,recovery_id:string}|null
 */
function uat_interrupt_read_mutation(string $root, string $journalPath): ?array
{
    if (!is_file($journalPath) || is_link($journalPath)) {
        return null;
    }
    $raw = file_get_contents($journalPath);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $journal = json_decode($raw, true);
    if (!is_array($journal)) {
        return null;
    }
    $phase = $journal['phase'] ?? '';
    if (!is_string($phase) || !in_array($phase, ['applying', 'migrating', 'health'], true)) {
        return null;
    }
    $recoveryId = $journal['recovery_id'] ?? '';
    if (!is_string($recoveryId) || preg_match('/^rp-[A-Za-z0-9.\-]{1,96}$/', $recoveryId) !== 1) {
        return null;
    }
    $recoveryPath = $journal['recovery_path'] ?? '';
    if (!is_string($recoveryPath) || $recoveryPath === '') {
        $recoveryPath = $root . '/var/secdesk-update/recovery/' . $recoveryId;
    }
    $recoveryPath = rtrim(str_replace('\\', '/', $recoveryPath), '/');
    $base = basename($recoveryPath);
    if ($base !== $recoveryId || str_contains($base, '.partial') || str_contains($base, '.failed')) {
        return null;
    }
    foreach (['meta.json', 'application.zip', 'config.php'] as $name) {
        $file = $recoveryPath . '/' . $name;
        if (!is_file($file) || is_link($file)) {
            return null;
        }
    }
    $metaRaw = file_get_contents($recoveryPath . '/meta.json');
    if (!is_string($metaRaw) || $metaRaw === '') {
        return null;
    }
    $meta = json_decode($metaRaw, true);
    if (!is_array($meta) || ($meta['id'] ?? '') !== $recoveryId) {
        return null;
    }

    return ['phase' => $phase, 'recovery_id' => $recoveryId];
}
