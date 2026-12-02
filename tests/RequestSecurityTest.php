<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\TestCase;
use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Support\Https;

final class RequestSecurityTest extends TestCase
{
    public function testPasswordPreservesExactBytesAndIgnoresQuery(): void
    {
        $request = new Request(
            'POST',
            '/login',
            ['password' => 'from-query'],
            ['password' => "  spaced-secret  "],
            ['REMOTE_ADDR' => '127.0.0.1'],
            []
        );
        $this->assertSame('  spaced-secret  ', $request->password('password'));
        $this->assertSame('spaced-secret', $request->string('password'));
        $this->assertSame('  spaced-secret  ', $request->bodyRaw('password'));
        $queryOnly = new Request('POST', '/login', ['password' => 'from-query'], [], [], []);
        $this->assertSame('', $queryOnly->password('password'));
    }

    public function testCsrfAcceptsBodyOnly(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $csrf = new Csrf();
        $token = $csrf->token();

        $fromQuery = new Request('POST', '/', ['_csrf' => $token], [], [], []);
        $this->assertFalse($csrf->validate($fromQuery));

        $fromBody = new Request('POST', '/', [], ['_csrf' => $token], [], []);
        $this->assertTrue($csrf->validate($fromBody));
        $_SESSION = [];
    }

    public function testHttpsTrustedProxyRequiresExplicitConfiguration(): void
    {
        $server = [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
        $this->assertFalse(Https::isSecure($server, []));
        $this->assertTrue(Https::isSecure($server, [
            'trusted_proxies' => ['10.0.0.5'],
            'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        ]));
        $this->assertFalse(Https::isSecure($server, [
            'trusted_proxies' => ['10.0.0.9'],
            'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        ]));
    }

    public function testProductionFailsClosedWithoutHttps(): void
    {
        $this->expectException(\RuntimeException::class);
        Https::requireSecureCookies(
            ['env' => 'production'],
            ['cookie_secure' => true, 'require_https' => true],
            false
        );
    }

    public function testSafeRedirectPathRejectsOpenRedirects(): void
    {
        $request = new Request('POST', '/', [], ['redirect' => 'https://evil.example'], [], []);
        $this->assertSame('/dashboard', $request->safeRedirectPath('redirect', '/dashboard'));

        $ok = new Request('POST', '/', [], ['redirect' => '/profile'], [], []);
        $this->assertSame('/profile', $ok->safeRedirectPath('redirect', '/'));
    }

    public function testRemoteMariadbRequiresVerifiedTls(): void
    {
        $factory = new \SecDesk\Database\ConnectionFactory();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ssl_ca');
        $factory->createMariadb([
            'host' => 'db.example.internal',
            'port' => 3306,
            'database' => 'secdesk_test',
            'username' => 'secdesk_test',
            'password' => '',
            'charset' => 'utf8mb4',
            'ssl_verify' => true,
        ]);
    }

    public function testInstallerRejectsInsecureSecretTransport(): void
    {
        $root = sys_get_temp_dir() . '/secdesk-https-' . bin2hex(random_bytes(3));
        mkdir($root . '/storage/install', 0770, true);
        mkdir($root . '/config', 0770, true);
        copy(dirname(__DIR__) . '/config/config.example.php', $root . '/config/config.example.php');
        $installer = new \SecDesk\Services\InstallerService(
            $root,
            new \SecDesk\Database\ConnectionFactory(),
            \SecDesk\Database\MigrationManager::fromProjectRoot(dirname(__DIR__)),
            new \SecDesk\Auth\PasswordHasher(),
            new \SecDesk\Services\ConfigWriter($root . '/config/config.php'),
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTPS is required');
        try {
            $installer->assertSecureTransportForSecrets(false, false);
        } finally {
            @unlink($root . '/config/config.example.php');
            @rmdir($root . '/config');
            @rmdir($root . '/storage/install');
            @rmdir($root . '/storage');
            @rmdir($root);
        }
    }
}
