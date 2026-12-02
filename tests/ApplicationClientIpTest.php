<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Tests\Support\FoundationHarness;

final class ApplicationClientIpTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_COOKIE = [];
        $this->harness->cleanup();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    #[Group('sqlite')]
    public function testLoginAndNavigationSurviveRotatingCloudflareEdgeIp(): void
    {
        $this->installWithSecurity([
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'cloudflare'],
            'trusted_proxy_headers' => [],
            'session_bind_ip' => true,
            'session_bind_user_agent' => false,
        ]);

        $this->loginAs('CfUser', 'CfUserPassword12!', [
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.50',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
        ]);
        $this->assertArrayHasKey('user_id', $_SESSION);
        $this->assertSame('203.0.113.50', $_SESSION['bound_ip']);

        $app = new Application($this->harness->root());
        $nav = $app->handle($this->request('GET', '/dashboard', [], [
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.50',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'HTTP_USER_AGENT' => 'phpunit',
        ]));
        $this->assertNotSame(302, $nav->status(), 'Rotating CF edge must not redirect to login');
        $this->assertSame(200, $nav->status());
        $this->assertStringNotContainsString('name="password"', $nav->body());
        $this->assertArrayHasKey('user_id', $_SESSION);
    }

    #[Group('sqlite')]
    public function testGenericProxyIgnoresSpoofedCfHeaderDuringAuthenticatedNavigation(): void
    {
        $this->installWithSecurity([
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['profile' => 'generic_proxy'],
            'session_bind_ip' => true,
            'session_bind_user_agent' => false,
        ]);

        $this->loginAs('GenUser', 'GenUserPassword1!', [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.80',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
        ]);
        $this->assertSame('203.0.113.80', $_SESSION['bound_ip']);

        $app = new Application($this->harness->root());
        $spoofed = $app->handle($this->request('GET', '/dashboard', [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.80',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'HTTP_USER_AGENT' => 'phpunit',
        ]));
        $this->assertSame(200, $spoofed->status());
        $this->assertArrayHasKey('user_id', $_SESSION);
    }

    #[Group('sqlite')]
    public function testLoginRateLimitUsesResolvedClientIpAcrossEdgeRotation(): void
    {
        $this->installWithSecurity([
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'cloudflare'],
            'login_rate_max_attempts' => 2,
            'login_rate_window_seconds' => 900,
            'session_bind_ip' => false,
        ]);

        $edges = ['172.69.155.38', '172.69.155.39'];
        foreach ($edges as $edge) {
            $app = new Application($this->harness->root());
            $app->handle($this->request('GET', '/login', [], [
                'REMOTE_ADDR' => $edge,
                'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
                'HTTPS' => 'on',
                'SERVER_PORT' => '443',
            ]));
            $csrf = new Csrf();
            $app->handle($this->request('POST', '/login', [
                '_csrf' => $csrf->token(),
                'username' => 'MissingUser',
                'password' => 'WrongPassword!!',
            ], [
                'REMOTE_ADDR' => $edge,
                'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
                'HTTPS' => 'on',
                'SERVER_PORT' => '443',
                'REQUEST_METHOD' => 'POST',
                'HTTP_USER_AGENT' => 'phpunit',
            ]));
        }

        $config = require $this->harness->root() . '/config/config.php';
        $pdo = (new \SecDesk\Database\ConnectionFactory())->createFromConfig($config);
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM login_attempts WHERE ip_address = '203.0.113.77' AND succeeded = 0"
        );
        $this->assertNotFalse($statement);
        $this->assertSame(2, (int) $statement->fetchColumn());
        $statement->closeCursor();
        // Release reader snapshot so later Application writes are visible on a fresh connection.
        $pdo = null;

        // Third failure with another edge should still be limited against same client IP.
        $app = new Application($this->harness->root());
        $app->handle($this->request('GET', '/login', [], [
            'REMOTE_ADDR' => '172.69.155.40',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
        ]));
        $csrf = new Csrf();
        $app->handle($this->request('POST', '/login', [
            '_csrf' => $csrf->token(),
            'username' => 'MissingUser',
            'password' => 'WrongPassword!!',
        ], [
            'REMOTE_ADDR' => '172.69.155.40',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
            'HTTPS' => 'on',
            'SERVER_PORT' => '443',
            'REQUEST_METHOD' => 'POST',
            'HTTP_USER_AGENT' => 'phpunit',
        ]));

        $pdo = (new \SecDesk\Database\ConnectionFactory())->createFromConfig($config);
        $audit = $pdo->query(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login_rate_limited'"
        );
        $this->assertNotFalse($audit);
        $this->assertGreaterThanOrEqual(1, (int) $audit->fetchColumn());
    }

    /**
     * @param array<string, mixed> $securityOverrides
     */
    private function installWithSecurity(array $securityOverrides): void
    {
        $installed = $this->harness->installSqlite('SeedAdmin', 'SeedAdminPass12!');
        $config = $installed['config'];
        $config['security'] = array_merge($config['security'], $securityOverrides, [
            'cookie_secure' => false,
            'require_https' => false,
            'allow_insecure_install' => true,
        ]);
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );
    }

    /**
     * @param array<string, mixed> $server
     */
    private function loginAs(string $username, string $password, array $server): void
    {
        // Re-install named admin for this scenario.
        $config = require $this->harness->root() . '/config/config.php';
        $pdo = (new \SecDesk\Database\ConnectionFactory())->createFromConfig($config);
        $users = new \SecDesk\Repositories\UserRepository($pdo);
        if ($users->findByUsername($username) === null) {
            $users->create(
                $username,
                $username,
                (new \SecDesk\Auth\PasswordHasher())->hash($password),
                \SecDesk\Authorization\Role::ADMIN,
                true
            );
        }

        $app = new Application($this->harness->root());
        $app->handle($this->request('GET', '/login', [], $server + [
            'HTTP_USER_AGENT' => 'phpunit',
        ]));
        $csrf = new Csrf();
        $response = $app->handle($this->request('POST', '/login', [
            '_csrf' => $csrf->token(),
            'username' => $username,
            'password' => $password,
        ], $server + [
            'REQUEST_METHOD' => 'POST',
            'HTTP_USER_AGENT' => 'phpunit',
        ]));
        $this->assertSame(302, $response->status(), $response->body());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     */
    private function request(string $method, string $path, array $body = [], array $server = []): Request
    {
        return new Request($method, $path, [], $body, $server, $_COOKIE);
    }
}
