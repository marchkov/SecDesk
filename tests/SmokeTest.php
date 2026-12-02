<?php

declare(strict_types=1);

namespace SecDesk\Tests;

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

    public function testStorageGitignoreUsesDenyByDefaultAllowlist(): void
    {
        $gitignore = file_get_contents(dirname(__DIR__) . '/.gitignore');
        $this->assertNotFalse($gitignore);
        $this->assertStringContainsString('/storage/**', $gitignore);
        $this->assertStringContainsString('!/storage/.htaccess', $gitignore);
        $this->assertStringContainsString('!/storage/database/.gitkeep', $gitignore);
        $this->assertStringContainsString('!/storage/uploads/.gitkeep', $gitignore);
        $this->assertStringContainsString('!/storage/backups/.gitkeep', $gitignore);
        $this->assertStringContainsString('!/storage/logs/.gitkeep', $gitignore);
        $this->assertStringContainsString('!/storage/install/.gitkeep', $gitignore);
        $this->assertStringContainsString('!tests/fixtures/.gitkeep', $gitignore);
    }
}
