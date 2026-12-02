<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\SessionManager;
use SecDesk\Http\Request;
use SecDesk\Support\ClientIpResolver;
use SecDesk\Tests\Support\FoundationHarness;

final class SessionClientIpTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new FoundationHarness();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $this->harness->cleanup();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    #[Group('sqlite')]
    public function testSessionBindIpEnabledRevokesOnResolvedIpChange(): void
    {
        $installed = $this->harness->installSqlite('IpAdmin', 'IpAdminPassword1!');
        $config = $installed['config'];
        $config['security']['session_bind_ip'] = true;
        $config['security']['session_bind_user_agent'] = false;
        $config['security']['trusted_proxies'] = ['172.69.155.0/24'];
        $config['security']['client_ip'] = [
            'source' => 'forwarded',
            'headers' => ['CF-Connecting-IP'],
        ];

        $sessions = new SessionManager(
            new \SecDesk\Repositories\SessionRepository($installed['pdo']),
            $config['security']
        );
        $user = ['id' => 1];
        $establish = $this->requestWithResolvedIp([
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
            'HTTP_USER_AGENT' => 'ua',
        ], $config['security']);
        $sessions->establish($user, $establish);

        $sameClient = $this->requestWithResolvedIp([
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
            'HTTP_USER_AGENT' => 'ua',
        ], $config['security']);
        $ok = $sessions->validate($sameClient);
        $this->assertTrue($ok['valid'], (string) ($ok['reason'] ?? ''));

        $otherClient = $this->requestWithResolvedIp([
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.99',
            'HTTP_USER_AGENT' => 'ua',
        ], $config['security']);
        $bad = $sessions->validate($otherClient);
        $this->assertFalse($bad['valid']);
        $this->assertSame('ip_mismatch', $bad['reason']);
    }

    #[Group('sqlite')]
    public function testSessionBindIpDisabledAllowsResolvedIpChange(): void
    {
        $installed = $this->harness->installSqlite('IpFree', 'IpFreePassword12!');
        $config = $installed['config'];
        $config['security']['session_bind_ip'] = false;
        $config['security']['session_bind_user_agent'] = false;

        $sessions = new SessionManager(
            new \SecDesk\Repositories\SessionRepository($installed['pdo']),
            $config['security']
        );
        $sessions->establish(['id' => 1], new Request('GET', '/', [], [], [
            'REMOTE_ADDR' => '203.0.113.1',
            'HTTP_USER_AGENT' => 'ua',
        ], [], '203.0.113.1'));

        $changed = new Request('GET', '/', [], [], [
            'REMOTE_ADDR' => '198.51.100.2',
            'HTTP_USER_AGENT' => 'ua',
        ], [], '198.51.100.2');
        $state = $sessions->validate($changed);
        $this->assertTrue($state['valid'], (string) ($state['reason'] ?? ''));
    }

    #[Group('sqlite')]
    public function testSessionInvalidationWritesStructuredAuditWithoutSessionId(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $installed = $this->harness->installSqlite('AuditIp', 'AuditIpPass1234!');
        $config = $installed['config'];
        $config['security']['session_bind_ip'] = true;
        $config['security']['session_bind_user_agent'] = false;
        $config['security']['cookie_secure'] = false;
        $config['security']['require_https'] = false;
        $config['security']['allow_insecure_install'] = true;

        // Persist security overrides into harness config for Application bootstrap.
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );

        $app = new \SecDesk\Application($this->harness->root());
        $loginGet = new Request('GET', '/login', [], [], [
            'REMOTE_ADDR' => '203.0.113.5',
            'HTTP_USER_AGENT' => 'phpunit',
            'HTTPS' => 'off',
        ], []);
        $app->handle($loginGet);

        $csrf = new \SecDesk\Auth\Csrf();
        $login = new Request('POST', '/login', [], [
            '_csrf' => $csrf->token(),
            'username' => 'AuditIp',
            'password' => 'AuditIpPass1234!',
        ], [
            'REMOTE_ADDR' => '203.0.113.5',
            'HTTP_USER_AGENT' => 'phpunit',
            'HTTPS' => 'off',
            'REQUEST_METHOD' => 'POST',
        ], []);
        $app->handle($login);
        $this->assertArrayHasKey('user_id', $_SESSION);

        $app2 = new \SecDesk\Application($this->harness->root());
        $mismatch = new Request('GET', '/dashboard', [], [], [
            'REMOTE_ADDR' => '198.51.100.5',
            'HTTP_USER_AGENT' => 'phpunit',
            'HTTPS' => 'off',
        ], $_COOKIE);
        $response = $app2->handle($mismatch);
        $this->assertTrue(in_array($response->status(), [200, 302], true));

        $audit = $installed['pdo']->query(
            "SELECT action, context_json, ip_address FROM audit_log WHERE action = 'auth.session_invalidated' ORDER BY id DESC LIMIT 1"
        );
        $this->assertNotFalse($audit);
        $row = $audit->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('auth.session_invalidated', $row['action']);
        $context = json_decode((string) $row['context_json'], true);
        $this->assertIsArray($context);
        $this->assertSame('ip_mismatch', $context['reason']);
        $this->assertArrayNotHasKey('session_id', $context);
        $encoded = (string) $row['context_json'];
        $this->assertStringNotContainsString('secdesk_session', $encoded);
    }

    #[Group('sqlite')]
    public function testLoginRateLimitingUsesResolvedClientIp(): void
    {
        $installed = $this->harness->installSqlite('RateIp', 'RateIpPassword1!');
        $config = $installed['config'];
        $config['security']['trusted_proxies'] = ['172.69.155.0/24'];
        $config['security']['client_ip'] = [
            'source' => 'forwarded',
            'headers' => ['CF-Connecting-IP'],
        ];
        $config['security']['login_rate_max_attempts'] = 2;
        $config['security']['login_rate_window_seconds'] = 900;
        $config['security']['cookie_secure'] = false;
        $config['security']['require_https'] = false;
        $config['security']['allow_insecure_install'] = true;
        file_put_contents(
            $this->harness->root() . '/config/config.php',
            '<?php return ' . var_export($config, true) . ';'
        );

        $attempts = new \SecDesk\Repositories\LoginAttemptRepository($installed['pdo']);
        $resolved = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
        ], $config['security']);
        $this->assertSame('203.0.113.77', $resolved);
        $attempts->record('rateip', $resolved, false);
        $attempts->record('rateip', $resolved, false);
        $count = $attempts->countRecentFailures($resolved, 'rateip', 900);
        $this->assertSame(2, $count);

        // Different CF edge, same client — still counted against client IP.
        $sameClientOtherEdge = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
        ], $config['security']);
        $this->assertSame($resolved, $sameClientOtherEdge);
        $this->assertSame(2, $attempts->countRecentFailures($sameClientOtherEdge, 'rateip', 900));
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $security
     */
    private function requestWithResolvedIp(array $server, array $security): Request
    {
        $ip = ClientIpResolver::resolve($server, $security);
        return new Request('GET', '/', [], [], $server, [], $ip);
    }
}
