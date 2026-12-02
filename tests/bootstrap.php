<?php

declare(strict_types=1);

$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "Composer autoload not found. Run: composer install\n");
    exit(1);
}

require $autoload;

// Surface PHP 8.5+ deprecations during the test suite (CI fails via failOnDeprecation).
error_reporting(E_ALL);
