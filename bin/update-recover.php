<?php

declare(strict_types=1);

/**
 * Thin wrapper that ONLY executes the independently installed privileged recovery engine.
 * Never embeds an alternate recovery implementation and never runs engines from storage/.
 *
 *   php bin/update-recover.php --root=APP [--privileged-root=PRIV] status|recover|rollback --confirm
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$cliArgv = $_SERVER['argv'] ?? [];
if (!is_array($cliArgv)) {
    $cliArgv = [];
}

$options = [];
$command = 'status';
foreach (array_slice($cliArgv, 1) as $arg) {
    if (!is_string($arg)) {
        continue;
    }
    if (str_starts_with($arg, '--')) {
        $parts = explode('=', substr($arg, 2), 2);
        $options[$parts[0]] = $parts[1] ?? true;
    } elseif (!str_starts_with($arg, '-')) {
        $command = $arg;
    }
}

$root = isset($options['root']) && is_string($options['root'])
    ? rtrim($options['root'], '/\\')
    : dirname(__DIR__);

$privileged = isset($options['privileged-root']) && is_string($options['privileged-root'])
    ? rtrim($options['privileged-root'], '/\\')
    : ((getenv('SECDESK_PRIVILEGED_ROOT') ?: '') !== ''
        ? (string) getenv('SECDESK_PRIVILEGED_ROOT')
        : $root . '/var/secdesk-update');

// Honor custom privileged_root from config when readable (authoritative path resolution).
$configFile = $root . '/config/config.php';
if ((!isset($options['privileged-root'])) && is_file($configFile) && !is_link($configFile)) {
    /** @var mixed $cfg */
    $cfg = require $configFile;
    if (is_array($cfg) && isset($cfg['update']['privileged_root']) && is_string($cfg['update']['privileged_root']) && $cfg['update']['privileged_root'] !== '') {
        $privileged = rtrim($cfg['update']['privileged_root'], '/\\');
    }
}

$engine = $privileged . '/tools/recovery-engine.php';
$posix = str_replace('\\', '/', $engine);
if (str_contains($posix, '/storage/') || !is_file($engine) || is_link($engine)) {
    fwrite(STDERR, "ERROR: Privileged recovery engine missing. As deploy user run: php bin/update.php provision\n");
    exit(1);
}

$args = [
    PHP_BINARY,
    $engine,
    '--root=' . $root,
    '--privileged-root=' . $privileged,
    $command,
];
foreach ($options as $key => $value) {
    if (in_array($key, ['root', 'privileged-root'], true)) {
        continue;
    }
    $args[] = is_bool($value) ? ('--' . $key) : ('--' . $key . '=' . $value);
}

$descriptor = [0 => STDIN, 1 => STDOUT, 2 => STDERR];
$process = proc_open($args, $descriptor, $pipes, $root);
if (!is_resource($process)) {
    fwrite(STDERR, "ERROR: Unable to start recovery engine\n");
    exit(1);
}
exit(proc_close($process));
