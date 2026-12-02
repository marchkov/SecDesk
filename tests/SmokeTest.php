<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Database\ConnectionFactory;

final class SmokeTest extends TestCase
{
    public function testAutoloadResolvesConnectionFactory(): void
    {
        $this->assertTrue(class_exists(ConnectionFactory::class));
    }

    public function testExampleConfigHasRequiredSections(): void
    {
        $config = require dirname(__DIR__) . '/config/config.example.php';

        $this->assertIsArray($config);
        $this->assertArrayHasKey('app', $config);
        $this->assertArrayHasKey('database', $config);
        $this->assertArrayHasKey('security', $config);
        $this->assertArrayHasKey('paths', $config);
        $this->assertSame('sqlite', $config['database']['driver']);
        $this->assertFalse($config['app']['debug']);
    }

    public function testRequiredProjectDirectoriesExist(): void
    {
        $root = dirname(__DIR__);
        $directories = [
            'public',
            'app/Controllers',
            'app/Models',
            'app/Views',
            'app/Services',
            'app/Repositories',
            'app/Database',
            'app/Integrations',
            'config',
            'database/sqlite/migrations',
            'database/mariadb/migrations',
            'storage',
            'bin',
            'tests/fixtures',
        ];

        foreach ($directories as $directory) {
            $this->assertDirectoryExists($root . DIRECTORY_SEPARATOR . $directory);
        }
    }

    #[Group('sqlite')]
    public function testSqliteConnectionFactoryCreatesWorkingPdo(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secdesk-smoke-' . uniqid('', true) . '.sqlite';
        $pdo = null;

        try {
            $pdo = (new ConnectionFactory())->createSqlite(['path' => $path]);
            $this->assertInstanceOf(PDO::class, $pdo);

            $pdo->exec('CREATE TABLE smoke_check (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
            $statement = $pdo->prepare('INSERT INTO smoke_check (label) VALUES (:label)');
            $statement->execute(['label' => 'synthetic-fixture']);

            $labelStatement = $pdo->query('SELECT label FROM smoke_check LIMIT 1');
            $this->assertNotFalse($labelStatement);
            $this->assertSame('synthetic-fixture', $labelStatement->fetchColumn());

            $foreignKeyStatement = $pdo->query('PRAGMA foreign_keys');
            $this->assertNotFalse($foreignKeyStatement);
            $this->assertSame(1, (int) $foreignKeyStatement->fetchColumn());
        } finally {
            $pdo = null;
            gc_collect_cycles();

            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    #[Group('mariadb')]
    public function testMariadbConnectionWhenConfigured(): void
    {
        $dsn = getenv('SECDESK_MARIADB_DSN');
        $user = getenv('SECDESK_MARIADB_USER') ?: 'secdesk';
        $password = getenv('SECDESK_MARIADB_PASSWORD');
        if ($password === false) {
            $password = 'secdesk';
        }

        if (!is_string($dsn) || $dsn === '') {
            $this->markTestSkipped(
                'MariaDB smoke test skipped: set SECDESK_MARIADB_DSN (and optional USER/PASSWORD).'
            );
        }

        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('pdo_mysql extension is not available.');
        }

        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $pingStatement = $pdo->query('SELECT 1');
        $this->assertNotFalse($pingStatement);
        $this->assertSame(1, (int) $pingStatement->fetchColumn());
    }
}
