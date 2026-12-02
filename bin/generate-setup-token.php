<?php

declare(strict_types=1);

use SecDesk\Auth\PasswordHasher;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Services\ConfigWriter;
use SecDesk\Services\InstallerService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$installer = new InstallerService(
    $root,
    new ConnectionFactory(),
    MigrationManager::fromProjectRoot($root),
    new PasswordHasher(),
    new ConfigWriter($root . '/config/config.php'),
);

try {
    $token = $installer->generateSetupToken();
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Setup token (store securely, shown once):\n");
fwrite(STDOUT, $token . "\n");
fwrite(STDOUT, "Open /install and paste the token to continue.\n");
