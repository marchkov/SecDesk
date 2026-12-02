<?php

declare(strict_types=1);

use SecDesk\Application;

$root = dirname(__DIR__);

// Maintenance gate before loading application code. Prefer privileged file when readable;
// web mirror keeps the gate working during code replacement. Invalid JSON fails closed.
$maintenanceCandidates = [
    $root . '/var/secdesk-update/maintenance.json',
    $root . '/storage/updates/maintenance.json',
];
$maintenanceEnabled = false;
foreach ($maintenanceCandidates as $maintenanceFile) {
    if (!is_file($maintenanceFile) || is_link($maintenanceFile)) {
        continue;
    }
    $raw = file_get_contents($maintenanceFile);
    if (!is_string($raw) || $raw === '') {
        $maintenanceEnabled = true;
        break;
    }
    $state = json_decode($raw, true);
    if (!is_array($state) || !array_key_exists('enabled', $state)) {
        $maintenanceEnabled = true;
        break;
    }
    if (!empty($state['enabled'])) {
        $maintenanceEnabled = true;
        break;
    }
}
if ($maintenanceEnabled) {
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? $path : '/';
    $allowed = $path === '/maintenance.php' || str_starts_with($path, '/assets/');
    if (!$allowed) {
        require __DIR__ . '/maintenance.php';
        exit;
    }
}

require $root . '/vendor/autoload.php';

$app = new Application($root);
$app->run();
