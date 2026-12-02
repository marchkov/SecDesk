<?php

declare(strict_types=1);

/**
 * Standalone SecDesk maintenance page (independent of application code being replaced).
 * Checks privileged maintenance state first, then the web mirror. Invalid state fails closed.
 */

$root = dirname(__DIR__);
$candidates = [
    $root . '/var/secdesk-update/maintenance.json',
    $root . '/storage/updates/maintenance.json',
];
$enabled = false;
$reason = 'SecDesk is temporarily unavailable for maintenance.';
$phase = null;
$sawFile = false;
foreach ($candidates as $stateFile) {
    if (!is_file($stateFile) || is_link($stateFile)) {
        continue;
    }
    $sawFile = true;
    $raw = file_get_contents($stateFile);
    if (!is_string($raw) || $raw === '') {
        $enabled = true;
        $reason = 'Maintenance state unreadable (fail closed).';
        $phase = 'fail_closed';
        break;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !array_key_exists('enabled', $data)) {
        $enabled = true;
        $reason = 'Maintenance state invalid (fail closed).';
        $phase = 'fail_closed';
        break;
    }
    if (!empty($data['enabled'])) {
        $enabled = true;
        if (!empty($data['reason']) && is_string($data['reason'])) {
            $reason = $data['reason'];
        }
        $phase = isset($data['phase']) && is_string($data['phase']) ? $data['phase'] : null;
        break;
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
