<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Http\Request;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\FoundationHarness;

final class FoundationHttpTest extends TestCase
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
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit';
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = '80';
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        $_SESSION = [];
        $_COOKIE = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        unset($GLOBALS['__secdesk_install_lock']);
    }

    #[Group('sqlite')]
    public function testSqliteHttpAuthRbacSessionsAndPreferences(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $this->runHttpSuite($installed['pdo']);
    }

    #[Group('mariadb')]
    public function testMariadbHttpAuthRbacSessionsAndPreferences(): void
    {
        $installed = $this->harness->installMariadbOrNull('Boss', 'BossPassword123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for Foundation HTTP tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->runHttpSuite($installed['pdo']);
    }

    private function runHttpSuite(\PDO $pdo): void
    {
        $app = new Application($this->harness->root());

        $response = $app->handle($this->request('GET', '/admin/users'));
        $this->assertSame(302, $response->status());
        $this->assertSame('/login', $response->headers()['Location'] ?? null);
        $this->assertSame('no-store, no-cache, must-revalidate, private', $response->headers()['Cache-Control'] ?? null);

        $loginPage = $app->handle($this->request('GET', '/login'));
        $this->assertSame(200, $loginPage->status());

        $badCsrf = $app->handle($this->request('POST', '/login', [
            '_csrf' => 'invalid',
            'username' => 'Boss',
            'password' => 'BossPassword123!',
        ]));
        $this->assertSame(400, $badCsrf->status());

        $failed = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'Boss',
            'password' => 'wrong-password-xx',
        ]));
        $this->assertSame(401, $failed->status());

        $before = session_id();
        $ok = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'Boss',
            'password' => 'BossPassword123!',
        ]));
        $this->assertSame(302, $ok->status());
        $this->assertSame('/dashboard', $ok->headers()['Location'] ?? null);
        $this->assertNotSame($before, session_id());

        $users = new UserRepository($pdo);
        $hasher = new PasswordHasher();
        $viewer = $users->create('viewer1', 'Viewer One', $hasher->hash('ViewerPassword12'), Role::VIEWER);
        $tech = $users->create('tech1', 'Tech One', $hasher->hash('TechPassword123'), Role::TECHNICIAN);

        $this->assertSame(200, $app->handle($this->request('GET', '/admin/users'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/admin/settings'))->status());

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'viewer1', 'ViewerPassword12');
        $this->assertSame(403, $app->handle($this->request('GET', '/admin/users'))->status());
        $this->assertSame(403, $app->handle($this->request('GET', '/admin/settings'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/dashboard'))->status());

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'tech1', 'TechPassword123');
        $this->assertSame(403, $app->handle($this->request('GET', '/admin/settings'))->status());
        $this->assertSame(403, $app->handle($this->request('GET', '/admin/users'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/dashboard'))->status());

        $settings = new SettingsRepository($pdo);
        $settings->set('app.theme', 'dark');

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'viewer1', 'ViewerPassword12');
        $themeResp = $app->handle($this->request('POST', '/preferences/theme', [
            '_csrf' => (new Csrf())->token(),
            'theme' => 'light',
            'redirect' => '/dashboard',
        ]));
        $this->assertSame(302, $themeResp->status());
        $localeResp = $app->handle($this->request('POST', '/preferences/locale', [
            '_csrf' => (new Csrf())->token(),
            'locale' => 'en',
            'redirect' => '/dashboard',
        ]));
        $this->assertSame(302, $localeResp->status());
        $this->assertSame('dark', $settings->get('app.theme'));
        $this->assertSame('cs', $settings->get('app.locale'));
        $viewerRow = $users->findById((int) $viewer['id']);
        $this->assertSame('light', $viewerRow['preferred_theme'] ?? null);
        $this->assertSame('en', $viewerRow['preferred_locale'] ?? null);

        $dash = $app->handle($this->request('GET', '/dashboard'));
        $this->assertSame(200, $dash->status());
        $this->assertStringContainsString('data-bs-theme="light"', $dash->body());
        $this->assertStringContainsString('data-theme-locked="1"', $dash->body());
        $this->assertStringContainsString('lang="en"', $dash->body());

        // Theme update must not clear locale preference.
        $app->handle($this->request('POST', '/preferences/theme', [
            '_csrf' => (new Csrf())->token(),
            'theme' => 'dark',
            'redirect' => '/dashboard',
        ]));
        $viewerRow = $users->findById((int) $viewer['id']);
        $this->assertSame('dark', $viewerRow['preferred_theme'] ?? null);
        $this->assertSame('en', $viewerRow['preferred_locale'] ?? null);

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'tech1', 'TechPassword123');
        $app->handle($this->request('POST', '/preferences/theme', [
            '_csrf' => (new Csrf())->token(),
            'theme' => 'light',
            'redirect' => '/dashboard',
        ]));
        $app->handle($this->request('POST', '/preferences/locale', [
            '_csrf' => (new Csrf())->token(),
            'locale' => 'cs',
            'redirect' => '/dashboard',
        ]));
        $techRow = $users->findById((int) $tech['id']);
        $viewerRow = $users->findById((int) $viewer['id']);
        $this->assertSame('light', $techRow['preferred_theme'] ?? null);
        $this->assertSame('cs', $techRow['preferred_locale'] ?? null);
        $this->assertSame('dark', $viewerRow['preferred_theme'] ?? null);
        $this->assertSame('en', $viewerRow['preferred_locale'] ?? null);
        $this->assertSame('dark', $settings->get('app.theme'));
        $this->assertSame('cs', $settings->get('app.locale'));

        $techDash = $app->handle($this->request('GET', '/dashboard'));
        $this->assertStringContainsString('data-bs-theme="light"', $techDash->body());
        $this->assertStringContainsString('lang="cs"', $techDash->body());

        $settings->set('app.theme', 'light');
        $this->assertSame('light', $settings->get('app.theme'));

        $users->updatePassword((int) $viewer['id'], $hasher->hash('  spaced-pass12 '));
        $this->logoutViaApp($app);
        $this->assertSame(401, $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'viewer1',
            'password' => 'spaced-pass12',
        ]))->status());
        $this->assertSame(302, $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'viewer1',
            'password' => '  spaced-pass12 ',
        ]))->status());

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'Boss', 'BossPassword123!');
        $reset = $app->handle($this->request('POST', '/admin/users/' . $viewer['id'] . '/password', [
            '_csrf' => (new Csrf())->token(),
            'password' => 'ViewerPassword99',
        ]));
        $this->assertSame(302, $reset->status());
        $this->logoutViaApp($app);
        $this->assertSame(401, $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'viewer1',
            'password' => '  spaced-pass12 ',
        ]))->status());
        $this->assertSame(302, $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'viewer1',
            'password' => 'ViewerPassword99',
        ]))->status());

        $this->logoutViaApp($app);
        $this->loginViaApp($app, 'Boss', 'BossPassword123!');
        $_SESSION['last_seen_at'] = (new \DateTimeImmutable('-2 hours', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $idle = $app->handle($this->request('GET', '/dashboard'));
        $this->assertSame(302, $idle->status());
        $this->assertSame('/login', $idle->headers()['Location'] ?? null);

        $this->loginViaApp($app, 'Boss', 'BossPassword123!');
        $_SESSION['absolute_expires_at'] = (new \DateTimeImmutable('-1 minute', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $absolute = $app->handle($this->request('GET', '/dashboard'));
        $this->assertSame(302, $absolute->status());
        $this->assertSame('/login', $absolute->headers()['Location'] ?? null);

        $this->loginViaApp($app, 'Boss', 'BossPassword123!');
        $save = $app->handle($this->request('POST', '/admin/settings', [
            '_csrf' => (new Csrf())->token(),
            'locale' => 'en',
            'theme' => 'dark',
            'timezone' => 'UTC',
        ]));
        $this->assertSame(302, $save->status());
        $this->assertSame('en', $settings->get('app.locale'));
        $this->assertSame('dark', $settings->get('app.theme'));
    }

    private function loginViaApp(Application $app, string $username, string $password): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $app->handle($this->request('GET', '/login'));
        $response = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => $username,
            'password' => $password,
        ]));
        $this->assertSame(302, $response->status(), $response->body());
    }

    private function logoutViaApp(Application $app): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $app->handle($this->request('POST', '/logout', [
            '_csrf' => (new Csrf())->token(),
        ]));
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
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'phpunit',
            'REQUEST_METHOD' => $method,
            'HTTPS' => 'off',
            'SERVER_PORT' => '80',
        ], $_COOKIE);
    }
}
