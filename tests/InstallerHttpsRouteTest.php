<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Tests\Support\FoundationHarness;

final class InstallerHttpsRouteTest extends TestCase
{
    private FoundationHarness $harness;
    private ?string $previousAllow = null;

    protected function setUp(): void
    {
        $this->previousAllow = getenv('SECDESK_ALLOW_INSECURE_INSTALL') ?: null;
        putenv('SECDESK_ALLOW_INSECURE_INSTALL');
        unset($_ENV['SECDESK_ALLOW_INSECURE_INSTALL'], $_SERVER['SECDESK_ALLOW_INSECURE_INSTALL']);

        $this->harness = new FoundationHarness();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_COOKIE = [];
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        $_SESSION = [];
        if ($this->previousAllow === null) {
            putenv('SECDESK_ALLOW_INSECURE_INSTALL');
        } else {
            putenv('SECDESK_ALLOW_INSECURE_INSTALL=' . $this->previousAllow);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function testInstallRouteRejectsHttpSetupTokenFormWithoutExplicitAllow(): void
    {
        $this->harness->installer()->generateSetupToken();
        $app = new Application($this->harness->root());
        $response = $app->handle($this->request('GET', '/install', [], false));
        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('HTTPS is required', $response->body());
        $this->assertStringNotContainsString('name="setup_token"', $response->body());
    }

    public function testInstallRouteRejectsHttpSetupTokenPostWithoutExplicitAllow(): void
    {
        $token = $this->harness->installer()->generateSetupToken();
        $app = new Application($this->harness->root());
        $app->handle($this->request('GET', '/install', [], false));
        $response = $app->handle($this->request('POST', '/install', [
            '_csrf' => (new Csrf())->token(),
            'setup_token' => $token,
        ], false));
        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('HTTPS is required', $response->body());
        $this->assertTrue(empty($_SESSION['setup_token_ok']));
    }

    public function testInstallRouteAllowsHttpWhenExplicitLocalAllowEnabled(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $_ENV['SECDESK_ALLOW_INSECURE_INSTALL'] = '1';
        $this->harness->installer()->generateSetupToken();
        $app = new Application($this->harness->root());
        $response = $app->handle($this->request('GET', '/install', [], false));
        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('name="setup_token"', $response->body());
        $this->assertStringNotContainsString('HTTPS is required', $response->body());
    }

    public function testHttpApplicationUrlDoesNotDisableHttpsPolicyInWrittenConfig(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        // Harness finalizes with explicit allowInsecureInstall=true for local tests.
        $this->assertFalse((bool) $installed['config']['security']['cookie_secure']);
        $this->assertFalse((bool) $installed['config']['security']['require_https']);
        $this->assertTrue((bool) $installed['config']['security']['allow_insecure_install']);

        // Without explicit allow, HTTP/empty URL must keep production HTTPS flags enabled.
        $other = new FoundationHarness();
        try {
            $installer = $other->installer();
            $installer->generateSetupToken();
            $dbPath = $other->root() . '/storage/database/policy.sqlite';
            $state = [
                'step' => 8,
                'database' => [
                    'driver' => 'sqlite',
                    'sqlite' => ['path' => $dbPath],
                    'mariadb' => [
                        'host' => '127.0.0.1',
                        'port' => 3306,
                        'database' => 'secdesk_test',
                        'username' => 'secdesk_test',
                        'password' => '',
                        'charset' => 'utf8mb4',
                    ],
                ],
                'admin' => [
                    'username' => 'PolicyAdmin',
                    'display_name' => 'Policy',
                    'password_hash' => (new \SecDesk\Auth\PasswordHasher())->hash('PolicyAdmin12'),
                ],
                'app' => [
                    'locale' => 'cs',
                    'timezone' => 'UTC',
                    'theme' => 'dark',
                    'url' => 'http://example.local',
                ],
            ];
            $installer->finalize($state, false);
            /** @var array<string, mixed> $config */
            $config = require $other->root() . '/config/config.php';
            $this->assertTrue((bool) $config['security']['cookie_secure']);
            $this->assertTrue((bool) $config['security']['require_https']);
            $this->assertFalse((bool) ($config['security']['allow_insecure_install'] ?? false));

            $emptyUrl = new FoundationHarness();
            try {
                $installerEmpty = $emptyUrl->installer();
                $installerEmpty->generateSetupToken();
                $emptyPath = $emptyUrl->root() . '/storage/database/empty-url.sqlite';
                $state['database']['sqlite']['path'] = $emptyPath;
                $state['admin']['username'] = 'EmptyUrlAdmin';
                $state['admin']['password_hash'] = (new \SecDesk\Auth\PasswordHasher())->hash('EmptyUrlAdmin1');
                $state['app']['url'] = '';
                $installerEmpty->finalize($state, false);
                /** @var array<string, mixed> $emptyConfig */
                $emptyConfig = require $emptyUrl->root() . '/config/config.php';
                $this->assertTrue((bool) $emptyConfig['security']['cookie_secure']);
                $this->assertTrue((bool) $emptyConfig['security']['require_https']);
            } finally {
                $emptyUrl->cleanup();
            }
        } finally {
            $other->cleanup();
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, array $body = [], bool $https = false): Request
    {
        $server = [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'phpunit',
            'REQUEST_METHOD' => $method,
            'HTTPS' => $https ? 'on' : 'off',
            'SERVER_PORT' => $https ? '443' : '80',
        ];
        // Application bootstrap reads HTTPS from $_SERVER (same as production front controller).
        $_SERVER['HTTPS'] = $server['HTTPS'];
        $_SERVER['SERVER_PORT'] = $server['SERVER_PORT'];
        $_SERVER['REMOTE_ADDR'] = $server['REMOTE_ADDR'];
        $_SERVER['HTTP_USER_AGENT'] = $server['HTTP_USER_AGENT'];
        $_SERVER['REQUEST_METHOD'] = $server['REQUEST_METHOD'];
        return new Request($method, $path, [], $body, $server, $_COOKIE);
    }
}
