<?php

declare(strict_types=1);

use SecDesk\Application;

$root = dirname(__DIR__);

// Maintenance gate before loading application code heavily — still needs autoload for normal path.
$maintenanceFile = $root . '/storage/updates/maintenance.json';
if (is_file($maintenanceFile)) {
    $raw = file_get_contents($maintenanceFile);
    if (is_string($raw) && $raw !== '') {
        $state = json_decode($raw, true);
        if (is_array($state) && !empty($state['enabled'])) {
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            $path = parse_url($uri, PHP_URL_PATH);
            $path = is_string($path) ? $path : '/';
            // Allow the standalone maintenance page and static assets during apply/rollback.
            $allowed = $path === '/maintenance.php'
                || str_starts_with($path, '/assets/');
            if (!$allowed) {
                require __DIR__ . '/maintenance.php';
                exit;
            }
        }
    }
}

require $root . '/vendor/autoload.php';

$app = new Application($root);
$app->run();
