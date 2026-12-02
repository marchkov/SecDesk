<?php

declare(strict_types=1);

use SecDesk\Services\ReleasePackageBuilder;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

/** @var list<string> $argv */
$argv = isset($_SERVER['argv']) && is_array($_SERVER['argv'])
    ? array_values(array_map(static fn (mixed $v): string => (string) $v, $_SERVER['argv']))
    : [];

if (isset($argv[1]) && in_array($argv[1], ['-h', '--help'], true)) {
    fwrite(STDOUT, "Usage: php bin/build-release-package.php [version] [output-dir]\n");
    exit(0);
}

$version = $argv[1] ?? null;
if (!is_string($version) || $version === '') {
    /** @var mixed $example */
    $example = require $root . '/config/config.example.php';
    $version = is_array($example) && isset($example['app']['version']) && is_string($example['app']['version'])
        ? $example['app']['version']
        : '0.1.0-alpha.1';
}

$outputDir = $argv[2] ?? ($root . DIRECTORY_SEPARATOR . 'dist');

try {
    $result = (new ReleasePackageBuilder())->build($root, $version, $outputDir);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'Built ' . $result['zip'] . PHP_EOL);
fwrite(STDOUT, 'Checksum ' . $result['sha256_file'] . PHP_EOL);
fwrite(STDOUT, 'SHA-256 ' . $result['sha256'] . PHP_EOL);
