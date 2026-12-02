<?php

declare(strict_types=1);

$root = dirname(__DIR__);

/**
 * Resolve privileged root without autoload (survives mid-update code replacement).
 */
$privileged = $root . '/var/secdesk-update';
$configFile = $root . '/config/config.php';
if (is_file($configFile) && !is_link($configFile)) {
    /** @var mixed $config */
    $config = @include $configFile;
    if (is_array($config) && isset($config['update']['privileged_root']) && is_string($config['update']['privileged_root']) && $config['update']['privileged_root'] !== '') {
        $privileged = rtrim(str_replace('\\', '/', $config['update']['privileged_root']), '/');
    }
}

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$requestPath = parse_url($uri, PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';
$allowedDuringMaintenance = $requestPath === '/maintenance.php' || str_starts_with($requestPath, '/assets/');

/**
 * @return array{enabled:bool}
 */
$readMaintenance = static function (string $privilegedRoot): array {
    $path = $privilegedRoot . '/maintenance.json';
    if (!is_file($path) || is_link($path)) {
        // Provisioned trees without readable maintenance fail closed.
        if (
            is_file($privilegedRoot . '/.provisioned')
            || is_file($privilegedRoot . '/tools/recovery-engine.php')
        ) {
            return ['enabled' => true];
        }
        return ['enabled' => false];
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return ['enabled' => true];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !array_key_exists('enabled', $data)) {
        return ['enabled' => true];
    }
    return ['enabled' => !empty($data['enabled'])];
};

$provisioned = is_file($privileged . '/.provisioned')
    || is_file($privileged . '/tools/recovery-engine.php');

$writerHandle = null;
$lockPath = $privileged . '/writers.lock';
$serveMaintenance = static function () use ($allowedDuringMaintenance): void {
    if (!$allowedDuringMaintenance) {
        require __DIR__ . '/maintenance.php';
        exit;
    }
};

if ($provisioned) {
    // Fail closed: missing, symlink, or inaccessible writer lock.
    if (!is_file($lockPath) || is_link($lockPath)) {
        $serveMaintenance();
    } else {
        $writerHandle = @fopen($lockPath, 'r');
        if ($writerHandle === false) {
            $serveMaintenance();
        } else {
            $deadline = time() + 3;
            $got = false;
            do {
                if (flock($writerHandle, LOCK_SH | LOCK_NB)) {
                    $got = true;
                    break;
                }
                usleep(100000);
            } while (time() <= $deadline);
            if (!$got) {
                flock($writerHandle, LOCK_UN);
                fclose($writerHandle);
                $writerHandle = null;
                $serveMaintenance();
            }
        }
    }
}

try {
    $maintenance = $readMaintenance($privileged);
    if (!empty($maintenance['enabled']) && !$allowedDuringMaintenance) {
        require __DIR__ . '/maintenance.php';
        exit;
    }

    require $root . '/vendor/autoload.php';
    $app = new SecDesk\Application($root);
    $app->run();
} finally {
    if (is_resource($writerHandle)) {
        flock($writerHandle, LOCK_UN);
        fclose($writerHandle);
    }
}
