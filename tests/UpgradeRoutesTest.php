<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Database\MigrationManager;
use SecDesk\Http\Request;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\FoundationHarness;

final class UpgradeRoutesTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $this->harness = new FoundationHarness();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_COOKIE = [];
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = '80';
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        $_SESSION = [];
    }

    #[Group('sqlite')]
    public function testSqliteSchema5UpgradeServesNewRoutes(): void
    {
        $installed = $this->installAtSchema5(fn (): array => $this->harness->installSqlite('UpgradeAdmin', 'UpgradePassword12!'));
        $this->assertIsArray($installed);
        $this->upgradeAndExercise($installed['pdo'], 'sqlite');
    }

    #[Group('mariadb')]
    public function testMariadbSchema5UpgradeServesNewRoutes(): void
    {
        $installed = $this->installAtSchema5(fn (): ?array => $this->harness->installMariadbOrNull('UpgradeAdmin', 'UpgradePassword12!'));
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for the schema upgrade route test.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->upgradeAndExercise($installed['pdo'], 'mariadb');
    }

    /**
     * @param callable(): (array{pdo:PDO, config:array<string,mixed>}|null) $install
     * @return array{pdo:PDO, config:array<string,mixed>}|null
     */
    private function installAtSchema5(callable $install): ?array
    {
        $root = $this->harness->root();
        $files = [
            $root . '/database/sqlite/migrations/006_nessus_import.php',
            $root . '/database/mariadb/migrations/006_nessus_import.php',
            $root . '/database/sqlite/migrations/007_page_size.php',
            $root . '/database/mariadb/migrations/007_page_size.php',
        ];
        $stash = [];
        foreach ($files as $file) {
            $dest = sys_get_temp_dir() . '/secdesk-m6-' . bin2hex(random_bytes(4)) . '.php';
            if (!rename($file, $dest)) {
                $this->fail('Unable to hold migration 6 aside.');
            }
            $stash[$file] = $dest;
        }
        try {
            $installed = $install();
        } finally {
            foreach ($stash as $file => $dest) {
                if (!is_file($file) && is_file($dest)) {
                    rename($dest, $file);
                }
            }
        }
        if ($installed === null) {
            return null;
        }
        $manager = MigrationManager::fromProjectRoot($root);
        $this->assertSame(5, $manager->currentVersion($installed['pdo']));
        return $installed;
    }

    private function upgradeAndExercise(PDO $pdo, string $driver): void
    {
        $manager = MigrationManager::fromProjectRoot($this->harness->root());
        $applied = $manager->applyPending($pdo, $driver);
        $this->assertSame([6, 7], $applied);
        $this->assertSame(7, $manager->currentVersion($pdo));

        $app = new Application($this->harness->root());
        $anonymous = $app->handle($this->request('GET', '/networks'));
        $this->assertSame(302, $anonymous->status(), $anonymous->body());
        $this->assertStringNotContainsString('The page could not be loaded.', $anonymous->body());

        $this->login($app, 'UpgradeAdmin', 'UpgradePassword12!');
        foreach (['/networks', '/hosts', '/vulnerabilities', '/scans', '/import'] as $path) {
            $response = $app->handle($this->request('GET', $path));
            $this->assertSame(200, $response->status(), $path . ' ' . $response->body());
            $this->assertStringContainsString('navbar-toggler', $response->body());
            $this->assertStringContainsString('sd-navbar', $response->body());
            $this->assertStringContainsString('Administrace', $response->body());
            $this->assertStringNotContainsString('The page could not be loaded.', $response->body());
            $this->assertStringNotContainsString('Stránku se nepodařilo načíst.', $response->body());
        }
        $networks = $app->handle($this->request('GET', '/networks'));
        $this->assertStringContainsString('aria-current="page"', $networks->body());
        $this->assertStringContainsString('href="/networks"', $networks->body());
        $primaryEnd = strpos($networks->body(), '</ul>');
        $this->assertNotFalse($primaryEnd);
        $primary = substr($networks->body(), 0, $primaryEnd);
        $this->assertStringNotContainsString('href="/admin/users"', $primary);
        $this->assertStringContainsString('href="/admin/users"', $networks->body());

        $this->logout($app);
        (new UserRepository($pdo))->create('upgradeviewer', 'Upgrade Viewer', (new PasswordHasher())->hash('ViewerPassword12'), Role::VIEWER);
        $this->login($app, 'upgradeviewer', 'ViewerPassword12');
        foreach (['/networks', '/hosts', '/vulnerabilities', '/scans'] as $path) {
            $allowed = $app->handle($this->request('GET', $path));
            $this->assertSame(200, $allowed->status(), $path . ' ' . $allowed->body());
        }
        $denied = $app->handle($this->request('GET', '/import'));
        $this->assertSame(403, $denied->status(), $denied->body());
        $this->assertStringContainsString('Přístup zamítnut.', $denied->body());
        $importNav = $app->handle($this->request('GET', '/networks'));
        $this->assertStringNotContainsString('href="/import"', $importNav->body());
        $this->assertStringNotContainsString('Administrace', $importNav->body());
    }

    private function login(Application $app, string $user, string $password): void
    {
        $app->handle($this->request('GET', '/login'));
        $response = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => $user,
            'password' => $password,
        ]));
        $this->assertSame(302, $response->status(), $response->body());
    }

    private function logout(Application $app): void
    {
        $app->handle($this->request('POST', '/logout', ['_csrf' => (new Csrf())->token()]));
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, array $body = []): Request
    {
        return new Request($method, $path, [], $body, [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_USER_AGENT' => 'phpunit',
            'REQUEST_METHOD' => $method,
            'HTTPS' => 'off',
            'SERVER_PORT' => '80',
        ], $_COOKIE);
    }
}
