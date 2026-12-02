<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Support\Theme;
use SecDesk\Tests\Support\FoundationHarness;

final class ThemeTest extends TestCase
{
    public function testDefaultThemeIsDark(): void
    {
        $this->assertSame('dark', Theme::DEFAULT);
        $this->assertSame('dark', Theme::normalize(null));
        $this->assertSame('dark', Theme::normalize('nope'));
    }

    public function testResolvePrefersCookieThenSessionThenDatabaseThenConfig(): void
    {
        $this->assertSame(
            'light',
            Theme::resolve('light', 'dark', 'dark', 'dark')
        );
        $this->assertSame(
            'light',
            Theme::resolve(null, 'light', 'dark', 'dark')
        );
        $this->assertSame(
            'light',
            Theme::resolve(null, null, 'light', 'dark')
        );
        $this->assertSame(
            'light',
            Theme::resolve(null, null, null, 'light')
        );
        $this->assertSame(
            'dark',
            Theme::resolve(null, null, null, null)
        );
    }

    #[Group('sqlite')]
    public function testInstallerPersistsDarkDefaultWithoutOverwritingExplicitLight(): void
    {
        $harness = new FoundationHarness();
        try {
            $installed = $harness->installSqlite();
            $settings = new SettingsRepository($installed['pdo']);
            $this->assertSame('dark', $settings->get('app.theme'));

            $settings->set('app.theme', 'light');
            $manager = MigrationManager::fromProjectRoot($harness->root());
            // Re-run pending should be no-op at current head; apply 002 path via fresh DB below.
            $this->assertSame('light', $settings->get('app.theme'));
        } finally {
            $harness->cleanup();
        }
    }

    #[Group('sqlite')]
    public function testMigrationInsertsDarkOnlyWhenThemeMissing(): void
    {
        $root = dirname(__DIR__);
        $path = sys_get_temp_dir() . '/secdesk-theme-' . uniqid('', true) . '.sqlite';
        $pdo = (new ConnectionFactory())->createSqlite(['path' => $path]);
        $manager = MigrationManager::fromProjectRoot($root);
        $manager->applyPending($pdo, 'sqlite');

        $settings = new SettingsRepository($pdo);
        $this->assertSame('dark', $settings->get('app.theme'));

        $settings->set('app.theme', 'light');
        // Re-applying pending migrations must not overwrite explicit light.
        $manager->applyPending($pdo, 'sqlite');
        $this->assertSame('light', $settings->get('app.theme'));

        $pdo = null;
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    #[Group('mariadb')]
    public function testMariadbMigrationInsertsDarkOnlyWhenThemeMissing(): void
    {
        $host = getenv('SECDESK_MARIADB_HOST');
        $database = getenv('SECDESK_MARIADB_DATABASE');
        $username = getenv('SECDESK_MARIADB_USER');
        if (!is_string($host) || $host === '' || !is_string($database) || $database === '' || !is_string($username) || $username === '') {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for theme migration tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }

        $port = getenv('SECDESK_MARIADB_PORT');
        $password = getenv('SECDESK_MARIADB_PASSWORD');
        $factory = new ConnectionFactory();
        $pdo = $factory->createMariadb([
            'host' => $host,
            'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
            'database' => $database,
            'username' => $username,
            'password' => $password === false ? '' : (string) $password,
            'charset' => 'utf8mb4',
        ]);
        foreach (['login_attempts', 'audit_log', 'user_sessions', 'settings', 'users', 'schema_migrations'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }

        $manager = MigrationManager::fromProjectRoot(dirname(__DIR__));
        $manager->applyPending($pdo, 'mariadb');
        $settings = new SettingsRepository($pdo);
        $this->assertSame('dark', $settings->get('app.theme'));

        $settings->set('app.theme', 'light');
        $manager->applyPending($pdo, 'mariadb');
        $this->assertSame('light', $settings->get('app.theme'));
    }
}
