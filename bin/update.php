<?php

declare(strict_types=1);

/**
 * Privileged SecDesk updater CLI.
 *
 * Commands:
 *   php bin/update.php provision
 *   php bin/update.php status
 *   php bin/update.php check [--offline]
 *   php bin/update.php prepare --version=X.Y.Z [--offline] [--allow-downgrade]
 *   php bin/update.php apply --plan=upd-... [--allow-downgrade]
 *   php bin/update.php rollback --confirm [--force]
 *   php bin/update.php recover
 *
 * Prefer a dedicated least-privilege deploy identity (not root, not PHP-FPM).
 * Run `provision` once after alpha.3 bootstrap. Web/PHP-FPM must not run apply/rollback/recover.
 *
 * If autoload is broken, use: php bin/update-recover.php --root=APP recover
 * (executes only privileged_root/tools/recovery-engine.php).
 */

use SecDesk\Update\PathGuard;
use SecDesk\Update\RecoveryJournal;
use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseInfo;
use SecDesk\Update\UpdateLock;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\WebStatusStore;

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "bin/update.php must be run from the CLI.\n");
    exit(1);
}

$argv = $_SERVER['argv'] ?? [];
$command = $argv[1] ?? 'status';
/** @var list<string> $optionArgs */
$optionArgs = array_values(array_map(static fn ($v): string => (string) $v, array_slice($argv, 2)));
$options = parseOptions($optionArgs);

// Standalone recovery path when vendor is broken — privileged engine only.
if (in_array($command, ['recover', 'rollback'], true) && !is_file($root . '/vendor/autoload.php')) {
    passthru(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/update-recover.php') . ' '
        . implode(' ', array_map('escapeshellarg', array_slice($argv, 1))),
        $code
    );
    exit(is_int($code) ? $code : 1);
}

require $root . '/vendor/autoload.php';

$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config/config.php not found. For emergency SQLite rollback use bin/update-recover.php --root=...\n");
    exit(1);
}

/** @var array<string, mixed> $config */
$config = require $configFile;
$factory = new UpdateServiceFactory($root, $config, null);
$factory->requireTokenAbsentFromConfig();
$paths = $factory->paths();

try {
    match ($command) {
        'provision' => cmdProvision($factory),
        'status' => cmdStatus($factory, $config),
        'check' => cmdCheck($factory, $config, $options),
        'prepare' => cmdPrepare($factory, $config, $options),
        'apply' => cmdApply($factory, $config, $options),
        'rollback' => cmdRollback($factory, $config, $options),
        'recover' => cmdRecover($factory, $config),
        default => throw new InvalidArgumentException(
            "Unknown command '{$command}'. Use provision|status|check|prepare|apply|rollback|recover."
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

function cmdProvision(UpdateServiceFactory $factory): void
{
    $created = $factory->provisionPrivilegedWorkspace();
    fwrite(STDOUT, json_encode([
        'status' => 'provisioned',
        'privileged_root' => $factory->paths()->privilegedRoot(),
        'created' => $created,
        'note' => 'Ensure writers.lock is group-readable by the PHP-FPM runtime user (mode 0640, shared group, no group-write). Set update.runtime_user. See docs/updater.md deployment containment.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * Read-only status — never mutates or auto-recovers.
 *
 * @param array<string, mixed> $config
 */
function cmdStatus(UpdateServiceFactory $factory, array $config): void
{
    $journal = [];
    try {
        $journal = $factory->state()->read();
    } catch (Throwable $e) {
        $journal = ['error' => $e->getMessage()];
    }
    $web = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
    $payload = [
        'installed_version' => $config['app']['version'] ?? null,
        'channel' => ReleaseChannel::normalize((string) ($config['update']['channel'] ?? 'stable')),
        'online_enabled' => (bool) ($config['update']['online_enabled'] ?? false),
        'privileged_root' => $factory->paths()->privilegedRoot(),
        'maintenance' => $factory->maintenance()->status(),
        'journal' => $journal,
        'web_status' => $web,
        'public_key' => is_readable($factory->paths()->publicKeyPath($config)),
        'read_only' => true,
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
    // CLI prepare may also seed the privileged journal as prepared (not mutating install).
    $factory->state()->write([
        'phase' => RecoveryJournal::PHASE_PREPARED,
        'plan' => $plan,
        'plan_id' => $plan['id'],
        'target_version' => $plan['version'],
        'from_version' => $config['app']['version'] ?? null,
    ]);
    (new WebStatusStore($factory->paths()->webStatusPath()))->write([
        'phase' => RecoveryJournal::PHASE_PREPARED,
        'plan' => $plan,
        'plan_id' => $plan['id'],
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
    $planId = isset($options['plan']) && is_string($options['plan']) ? PathGuard::assertPlanId($options['plan']) : '';
    if ($planId === '') {
        throw new InvalidArgumentException('--plan=upd-... is required.');
    }

    $lock = new UpdateLock($factory->paths()->lockPath());
    $lock->acquire();
    try {
        $recovered = $factory->engine()->recoverIfNeeded($config, $lock);
        if ($recovered !== null) {
            fwrite(STDOUT, json_encode([
                'message' => 'Interrupted update recovered before apply.',
                'recovery' => $recovered,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        }

        $plan = resolvePlan($factory, $planId);
        $allowDowngrade = !empty($options['allow-downgrade']);
        // Re-run apply under the same process lock: engine acquires its own lock — release first.
    } finally {
        $lock->release();
    }

    $result = $factory->engine()->apply($config, $plan, $allowDowngrade);
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @return array<string, mixed>
 */
function resolvePlan(UpdateServiceFactory $factory, string $planId): array
{
    $journal = $factory->state()->read();
    $plan = is_array($journal['plan'] ?? null) ? $journal['plan'] : null;
    if (is_array($plan) && ($plan['id'] ?? null) === $planId) {
        return $plan;
    }
    $web = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
    $webPlan = is_array($web['plan'] ?? null) ? $web['plan'] : null;
    if (is_array($webPlan) && ($webPlan['id'] ?? null) === $planId) {
        return $webPlan;
    }
    // Reconstruct from inbox artifacts.
    $dir = $factory->paths()->planInboxDir($planId);
    $package = $dir . '/package.zip';
    $manifest = $dir . '/manifest.json';
    $signature = $dir . '/manifest.json.sig';
    if (!is_file($package) || !is_file($manifest) || !is_file($signature)) {
        throw new RuntimeException('Prepared plan not found in inbox or journal for id ' . $planId);
    }
    $raw = file_get_contents($manifest);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $version = is_array($data) ? (string) ($data['version'] ?? '') : '';
    return [
        'id' => $planId,
        'version' => $version,
        'channel' => is_array($data) ? (string) ($data['channel'] ?? 'stable') : 'stable',
        'source' => 'inbox',
        'inbox_package' => $package,
        'inbox_manifest' => $manifest,
        'inbox_signature' => $signature,
        'package' => $package,
        'manifest' => $manifest,
        'signature' => $signature,
        'package_sha256' => is_array($data) ? (string) ($data['package_sha256'] ?? '') : '',
        'schema_version' => is_array($data) ? (int) ($data['schema_version'] ?? 0) : 0,
        'created_at' => gmdate('c'),
        'status' => 'prepared',
    ];
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string|bool> $options
 */
function cmdRollback(UpdateServiceFactory $factory, array $config, array $options): void
{
    if (empty($options['confirm'])) {
        throw new RuntimeException('Rollback requires --confirm (may discard later database changes).');
    }
    $pdo = null;
    try {
        $pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
    } catch (Throwable) {
        $pdo = null;
    }
    $factory = new UpdateServiceFactory($factory->paths()->root(), $config, $pdo);
    $force = !empty($options['force']);
    $result = $factory->rollback()->rollback(
        $config,
        warnSubsequentChanges: !$force,
        confirmDestructive: true
    );
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

/**
 * @param array<string, mixed> $config
 */
function cmdRecover(UpdateServiceFactory $factory, array $config): void
{
    $pdo = null;
    try {
        $pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
    } catch (Throwable) {
        $pdo = null;
    }
    $factory = new UpdateServiceFactory($factory->paths()->root(), $config, $pdo);
    $lock = new UpdateLock($factory->paths()->lockPath());
    $lock->acquire();
    try {
        $recovered = $factory->engine()->recoverIfNeeded($config, $lock);
        if ($recovered === null) {
            fwrite(STDOUT, "No interrupted update to recover.\n");
            return;
        }
        fwrite(STDOUT, json_encode($recovered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    } finally {
        $lock->release();
    }
}
