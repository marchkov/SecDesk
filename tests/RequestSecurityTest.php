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
}
