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
        $this->assertSame(4, $manager->currentVersion($pdo));

        $applied = $manager->listApplied($pdo);
        $this->assertCount(4, $applied);

        // Tampering with an applied checksum must fail closed.
        $pdo->exec("UPDATE schema_migrations SET checksum = 'deadbeef' WHERE version = 1");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('checksum mismatch');
        try {
            $manager->applyPending($pdo, 'sqlite');
        } finally {
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    #[Group('sqlite')]
    public function testFailingMigrationIsNotRecordedAsApplied(): void
    {
        $dir = sys_get_temp_dir() . '/secdesk-migdef-' . bin2hex(random_bytes(4));
        mkdir($dir . '/sqlite', 0770, true);
        mkdir($dir . '/mariadb', 0770, true);
        $good = <<<'PHP'
<?php
return ['version' => 1, 'name' => 'ok', 'sql' => ['CREATE TABLE t (id INTEGER PRIMARY KEY)']];
PHP;
        $bad = <<<'PHP'
<?php
return ['version' => 2, 'name' => 'bad', 'sql' => ['CREATE TABLE t (id INTEGER PRIMARY KEY)', 'THIS IS NOT SQL']];
PHP;
        file_put_contents($dir . '/sqlite/001_ok.php', $good);
        file_put_contents($dir . '/sqlite/002_bad.php', $bad);
        file_put_contents($dir . '/mariadb/001_ok.php', $good);
        file_put_contents($dir . '/mariadb/002_bad.php', $bad);

        $path = sys_get_temp_dir() . '/secdesk-migfail-' . uniqid('', true) . '.sqlite';
        $pdo = (new ConnectionFactory())->createSqlite(['path' => $path]);
        $manager = new MigrationManager($dir . '/sqlite', $dir . '/mariadb');

        // Version 1 + failing version 2 are both pending; applyPending must stop without recording v2.
        try {
            $manager->applyPending($pdo, 'sqlite');
            $this->fail('Expected failing migration to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('failed and was not recorded', $exception->getMessage());
            $this->assertSame(1, $manager->currentVersion($pdo));
        }

        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach (glob($dir . '/sqlite/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($dir . '/mariadb/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir . '/sqlite');
        @rmdir($dir . '/mariadb');
        @rmdir($dir);
    }
}
