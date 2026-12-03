<?php

declare(strict_types=1);

/**
 * Privileged health-check script (deploy-installed under privileged_root/tools/).
 * Must never be written into web-writable storage.
 *
 * Modes:
 *   --ready <root> <runtimeUser>
 *   <root> <expectedVersion> <expectedSchemaVersion> <runtimeUser>
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$readyMode = ($argv[1] ?? '') === '--ready';
if ($readyMode) {
    $root = $argv[2] ?? '';
    $expectedRuntimeUser = $argv[3] ?? '';
} else {
    $root = $argv[1] ?? '';
    $expectedVersion = $argv[2] ?? '';
    $expectedSchema = (int) ($argv[3] ?? 0);
    $expectedRuntimeUser = $argv[4] ?? '';
}

if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "invalid root\n");
    exit(2);
}

$uid = function_exists('posix_geteuid') ? (int) posix_geteuid() : null;
$userName = null;
if ($uid !== null && function_exists('posix_getpwuid')) {
    $pwSelf = posix_getpwuid($uid);
    $userName = is_array($pwSelf) ? (string) ($pwSelf['name'] ?? '') : null;
}

if ($expectedRuntimeUser !== '' && function_exists('posix_geteuid') && function_exists('posix_getpwnam')) {
    $pw = posix_getpwnam($expectedRuntimeUser);
    if (!is_array($pw) || (int) $pw['uid'] !== (int) posix_geteuid()) {
        fwrite(STDERR, "runtime identity mismatch; expected user {$expectedRuntimeUser}\n");
        exit(12);
    }
}

if ($readyMode) {
    $probe = $root . '/storage/logs/.health-ready-' . getmypid();
    if (@file_put_contents($probe, 'ok') === false) {
        fwrite(STDERR, "storage not writable by runtime identity\n");
        exit(11);
    }
    @unlink($probe);
    fwrite(STDOUT, json_encode([
        'ready' => true,
        'uid' => $uid,
        'user' => $userName,
        'runtime_user' => $expectedRuntimeUser,
    ], JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

$autoload = $root . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "autoload missing\n");
    exit(3);
}
require $autoload;

$configFile = $root . '/config/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config missing\n");
    exit(4);
}
/** @var mixed $config */
$config = require $configFile;
if (!is_array($config)) {
    fwrite(STDERR, "config invalid\n");
    exit(5);
}
$version = (string) ($config['app']['version'] ?? '');
if ($version !== $expectedVersion) {
    fwrite(STDERR, "version mismatch\n");
    exit(6);
}
foreach (['app/Application.php', 'public/index.php', 'config/config.php', 'vendor/autoload.php'] as $relative) {
    $path = $root . '/' . $relative;
    if (!is_readable($path)) {
        fwrite(STDERR, "not readable by runtime identity: $relative\n");
        exit(7);
    }
    $perms = @fileperms($path);
    $mode = is_int($perms) ? ($perms & 0777) : 0;
    // Code/config must not be group/other-writable. Owner may be deploy (== runtime in single-identity CI).
    if (($mode & 022) !== 0) {
        fwrite(STDERR, "code/config must not be group/other-writable: $relative\n");
        exit(13);
    }
    $owner = function_exists('fileowner') ? @fileowner($path) : false;
    if (
        is_int($owner)
        && function_exists('posix_geteuid')
        && $owner !== (int) posix_geteuid()
        && is_writable($path)
    ) {
        fwrite(STDERR, "code/config must not be writable by runtime identity: $relative\n");
        exit(13);
    }
    $lint = [];
    $code = 0;
    // Prefer PATH php when identity-switched (PHP_BINARY may be unreadable to that user).
    exec('php -l ' . escapeshellarg($path) . ' 2>&1', $lint, $code);
    if ($code !== 0) {
        fwrite(STDERR, "syntax failed $relative\n");
        exit(7);
    }
}
$pdo = (new SecDesk\Database\ConnectionFactory())->createFromConfig($config);
$pdo->query('SELECT 1')?->fetchColumn();
$migrations = SecDesk\Database\MigrationManager::fromProjectRoot($root);
$driver = (string) ($config['database']['driver'] ?? 'sqlite');
$current = $migrations->currentVersion($pdo);
if ($current < $expectedSchema) {
    fwrite(STDERR, "schema behind\n");
    exit(8);
}
$migrations->verifyApplied($pdo, $migrations->loadMigrations($driver));
if (!class_exists(SecDesk\Application::class)) {
    fwrite(STDERR, "application class missing\n");
    exit(9);
}
$app = new SecDesk\Application($root);
if (!$app instanceof SecDesk\Application) {
    fwrite(STDERR, "bootstrap failed\n");
    exit(10);
}
$probe = $root . '/storage/logs/.health-probe-' . getmypid();
if (@file_put_contents($probe, 'ok') === false) {
    fwrite(STDERR, "storage not writable by runtime identity\n");
    exit(11);
}
@unlink($probe);

fwrite(STDOUT, json_encode([
    'passed' => [
        'autoload',
        'php_syntax',
        'app_version',
        'database_connectivity',
        'schema_version',
        'bootstrap',
        'runtime_permissions',
        'runtime_identity',
    ],
    'uid' => $uid,
    'user' => $userName,
]) . "\n");
exit(0);
