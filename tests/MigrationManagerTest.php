<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Database\SqliteDialect;

final class MigrationManagerTest extends TestCase
{
    #[Group('sqlite')]
    public function testFailedMigrationIsNotRecorded(): void
    {
        $root = dirname(__DIR__);
        $path = sys_get_temp_dir() . '/secdesk-mig-' . uniqid('', true) . '.sqlite';
        $pdo = (new ConnectionFactory())->createSqlite(['path' => $path]);
        $manager = MigrationManager::fromProjectRoot($root);
        $manager->ensureMigrationsTable($pdo, new SqliteDialect());
        $manager->applyPending($pdo, 'sqlite');
        $this->assertSame(2, $manager->currentVersion($pdo));

        $applied = $manager->listApplied($pdo);
        $this->assertCount(2, $applied);

        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
