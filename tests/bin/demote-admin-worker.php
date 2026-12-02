<?php

/**
 * Worker for concurrent last-admin demotion tests.
 * Usage: php demote-admin-worker.php <sqlite-path|mariadb> <userId> <displayName> [delayMs]
 */

declare(strict_types=1);

use SecDesk\Authorization\Role;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\DestructiveMariadb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$engine = $argv[1] ?? '';
$userId = (int) ($argv[2] ?? 0);
$display = (string) ($argv[3] ?? 'Admin');
$delayMs = (int) ($argv[4] ?? 0);

if ($userId < 1) {
    fwrite(STDERR, "invalid-user\n");
    exit(2);
}

if ($delayMs > 0) {
    usleep($delayMs * 1000);
}

try {
    if ($engine === 'mariadb') {
        $pdo = DestructiveMariadb::connect();
    } else {
        $pdo = (new ConnectionFactory())->createSqlite(['path' => $engine]);
    }
    $users = new UserRepository($pdo);
    $users->updateProfileGuardingLastAdmin($userId, $display, Role::VIEWER, true);
    fwrite(STDOUT, "ok\n");
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDOUT, 'fail:' . $exception->getMessage() . "\n");
    exit(1);
}
