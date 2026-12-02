<?php

declare(strict_types=1);

/**
 * Standalone SecDesk maintenance page (no autoload — survives application code replacement).
 * Reads authoritative privileged maintenance.json only.
 */

$root = dirname(__DIR__);
$privileged = $root . '/var/secdesk-update';
$configFile = $root . '/config/config.php';
if (is_file($configFile) && !is_link($configFile)) {
    /** @var mixed $config */
    $config = @include $configFile;
    if (is_array($config) && isset($config['update']['privileged_root']) && is_string($config['update']['privileged_root']) && $config['update']['privileged_root'] !== '') {
        $privileged = rtrim(str_replace('\\', '/', $config['update']['privileged_root']), '/');
    }
}

$stateFile = $privileged . '/maintenance.json';
$enabled = false;
$reason = 'SecDesk is temporarily unavailable for maintenance.';
$phase = null;
if (!is_file($stateFile) || is_link($stateFile)) {
    if (is_dir($privileged)) {
        $enabled = true;
        $reason = 'Authoritative maintenance file missing (fail closed).';
        $phase = 'fail_closed';
    }
} else {
    $raw = file_get_contents($stateFile);
    if (!is_string($raw) || $raw === '') {
        $enabled = true;
        $reason = 'Maintenance state unreadable (fail closed).';
        $phase = 'fail_closed';
    } else {
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('enabled', $data)) {
            $enabled = true;
            $reason = 'Maintenance state invalid (fail closed).';
            $phase = 'fail_closed';
        } elseif (!empty($data['enabled'])) {
            $enabled = true;
            if (!empty($data['reason']) && is_string($data['reason'])) {
                $reason = $data['reason'];
            }
            $phase = isset($data['phase']) && is_string($data['phase']) ? $data['phase'] : null;
        }
    }
}

if (!$enabled) {
    header('Location: /');
    exit;
}

http_response_code(503);
header('Content-Type: text/html; charset=UTF-8');
header('Retry-After: 120');
header('Cache-Control: no-store');
$safeReason = htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$safePhase = $phase !== null ? htmlspecialchars($phase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SecDesk maintenance</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #111; color: #eee; margin: 0; }
        main { max-width: 40rem; margin: 15vh auto; padding: 1.5rem; }
        h1 { font-size: 1.4rem; }
        p { line-height: 1.5; color: #ccc; }
        code { color: #9cf; }
    </style>
</head>
<body>
<main>
    <h1>SecDesk is in maintenance mode</h1>
    <p><?= $safeReason ?></p>
    <?php if ($safePhase !== '') : ?>
        <p>Phase: <code><?= $safePhase ?></code></p>
    <?php endif; ?>
    <p>This page is local to SecDesk and does not affect other hosted applications.</p>
</main>
</body>
</html>
