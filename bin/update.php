<?php

declare(strict_types=1);

/**
 * Privileged SecDesk updater CLI.
 *
 * Commands:
 *   php bin/update.php status
 *   php bin/update.php check [--offline]
 *   php bin/update.php prepare --version=X.Y.Z [--offline] [--allow-downgrade]
 *   php bin/update.php apply --plan=upd-... [--allow-downgrade]
 *   php bin/update.php rollback [--force]
 *
 * Web/PHP-FPM must not run apply/rollback. Stage via Admin → Updates, then run apply as the deploy user.
 */

use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseInfo;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\UpdateStateStore;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "bin/update.php must be run from the CLI.\n");
    exit(1);
}

$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config/config.php not found. Install SecDesk before updating.\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configFile;
$factory = new UpdateServiceFactory($root, $config, null);
$factory->requireTokenAbsentFromConfig();
$paths = $factory->paths();

$argv = $_SERVER['argv'] ?? [];
$command = $argv[1] ?? 'status';
/** @var list<string> $optionArgs */
$optionArgs = array_values(array_map(static fn ($v): string => (string) $v, array_slice($argv, 2)));
$options = parseOptions($optionArgs);

try {
    // Recover interrupted updates before other commands.
    if (in_array($command, ['status', 'apply', 'rollback', 'recover'], true)) {
        // Engine recovery needs PDO — reconnect via factory with connection.
        $pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
        $factory = new UpdateServiceFactory($root, $config, $pdo);
        $recovered = $factory->engine()->recoverIfNeeded($config);
        if ($recovered !== null && $command === 'recover') {
            fwrite(STDOUT, json_encode($recovered, JSON_PRETTY_PRINT) . PHP_EOL);
            exit(0);
        }
    }

    match ($command) {
        'status' => cmdStatus($factory, $config),
        'check' => cmdCheck($factory, $config, $options),
        'prepare' => cmdPrepare($factory, $config, $options),
        'apply' => cmdApply($factory, $config, $options),
        'rollback' => cmdRollback($factory, $config, $options),
        'recover' => fwrite(STDOUT, "No interrupted update to recover.\n") ?: null,
        default => throw new InvalidArgumentException(
            "Unknown command '{$command}'. Use status|check|prepare|apply|rollback|recover."
        ),
    };
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

/**
 * @param list<string> $args
 * @return array<string, string|bool>
 */
function parseOptions(array $args): array
{
    $out = [];
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--')) {
            $parts = explode('=', substr($arg, 2), 2);
            $out[$parts[0]] = $parts[1] ?? true;
        }
    }
    return $out;
}

/**
 * @param array<string, mixed> $config
 */
function cmdStatus(UpdateServiceFactory $factory, array $config): void
{
    $state = $factory->state()->read();
    $maintenance = $factory->maintenance()->status();
    $payload = [
        'installed_version' => $config['app']['version'] ?? null,
        'channel' => ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable')),
        'online_enabled' => (bool) ($config['update']['online_enabled'] ?? false),
        'maintenance' => $maintenance,
        'state' => $state,
        'public_key' => is_readable($factory->paths()->publicKeyPath($config)),
    ];
    fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string|bool> $options
 */
function cmdCheck(UpdateServiceFactory $factory, array $config, array $options): void
{
    $channel = ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable'));
    $offline = !empty($options['offline']);
    $releases = [];
    if ($offline) {
        $releases = $factory->offlineProvider()->listReleases($channel);
    } else {
        $online = $factory->onlineProvider();
        if ($online === null) {
            throw new RuntimeException('Online updates are disabled or not configured.');
        }
        $releases = $online->listReleases($channel);
    }
    $installed = (string) ($config['app']['version'] ?? '');
    $available = null;
    foreach ($releases as $release) {
        if ($available === null || $release->version > $available) {
            // Prefer VersionComparator
            $available = $release->version;
        }
    }
    $cmp = new SecDesk\Update\VersionComparator();
    $newest = null;
    foreach ($releases as $release) {
        if ($newest === null || $cmp->isNewer($release->version, $newest->version)) {
            $newest = $release;
        }
    }
    fwrite(STDOUT, json_encode([
        'installed' => $installed,
        'channel' => $channel,
        'source' => $offline ? 'offline' : 'github',
        'available' => $newest?->toArray(),
        'count' => count($releases),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string|bool> $options
 */
function cmdPrepare(UpdateServiceFactory $factory, array $config, array $options): void
{
    $version = isset($options['version']) && is_string($options['version']) ? $options['version'] : '';
    if ($version === '') {
        throw new InvalidArgumentException('--version= is required for prepare.');
    }
    $offline = !empty($options['offline']);
    $allowDowngrade = !empty($options['allow-downgrade']);
    $channel = ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable'));
    $provider = $offline ? $factory->offlineProvider() : $factory->onlineProvider();
    if ($provider === null) {
        throw new RuntimeException('No release provider available.');
    }
    $match = null;
    foreach ($provider->listReleases($channel) as $release) {
        if ($release->version === $version) {
            $match = $release;
            break;
        }
    }
    if (!$match instanceof ReleaseInfo) {
        throw new RuntimeException('Requested version was not found for the configured channel.');
    }
    $stage = $factory->paths()->stagingRoot() . '/fetch-' . bin2hex(random_bytes(4));
    $bundle = $provider->fetchBundle($match, $stage);
    $plan = $factory->planner()->prepareFromBundle(
        $config,
        $bundle['package'],
        $bundle['manifest'],
        $bundle['signature'],
        $provider->getName(),
        $allowDowngrade
    );
    $state = new UpdateStateStore($factory->paths()->statePath());
    $state->write([
        'phase' => 'prepared',
        'plan' => $plan,
        'updated_at' => gmdate('c'),
    ]);
    fwrite(STDOUT, json_encode([
        'message' => 'Update prepared. Run apply as the deploy user.',
        'plan' => $plan,
        'apply_command' => 'php bin/update.php apply --plan=' . $plan['id'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string|bool> $options
 */
function cmdApply(UpdateServiceFactory $factory, array $config, array $options): void
{
    $pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
    $factory = new UpdateServiceFactory($factory->paths()->root(), $config, $pdo);
    $planId = isset($options['plan']) && is_string($options['plan']) ? $options['plan'] : '';
    $state = $factory->state()->read();
    $plan = is_array($state['plan'] ?? null) ? $state['plan'] : null;
    if ($planId !== '' && is_array($plan) && ($plan['id'] ?? null) !== $planId) {
        throw new RuntimeException('Plan id does not match the prepared update state.');
    }
    if (!is_array($plan)) {
        throw new RuntimeException('No prepared plan. Run prepare first.');
    }
    $allowDowngrade = !empty($options['allow-downgrade']);
    $result = $factory->engine()->apply($config, $plan, $allowDowngrade);
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string|bool> $options
 */
function cmdRollback(UpdateServiceFactory $factory, array $config, array $options): void
{
    $pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
    $factory = new UpdateServiceFactory($factory->paths()->root(), $config, $pdo);
    $force = !empty($options['force']);
    $result = $factory->rollback()->rollback($config, warnSubsequentChanges: !$force);
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}
