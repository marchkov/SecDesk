<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SecDesk\Support\ClientIpResolver;
use SecDesk\Support\Https;

final class ClientIpResolverTest extends TestCase
{
    public function testDirectProfileIgnoresAllForwardedHeaders(): void
    {
        $server = [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
            'HTTP_X_REAL_IP' => '198.51.100.1',
        ];
        $this->assertSame('203.0.113.10', ClientIpResolver::resolve($server, [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'direct'],
        ]));
    }

    public function testCloudflareProfileUsesCfConnectingIpOnly(): void
    {
        $server = [
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.50',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
            'HTTPS' => 'on',
        ];
        $config = [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'cloudflare'],
            'trusted_proxy_headers' => [],
        ];
        $this->assertSame('203.0.113.50', ClientIpResolver::resolve($server, $config));
        // Full (strict): origin already has HTTPS — no forwarded proto required.
        $this->assertTrue(Https::isSecure($server, $config));
    }

    public function testGenericProxyNeverTrustsCfConnectingIp(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.20',
        ], [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['profile' => 'generic_proxy'],
        ]);
        $this->assertSame('198.51.100.20', $ip);
    }

    public function testSpoofedCfHeaderThroughGenericProxyIsIgnored(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
        ], [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['profile' => 'generic_proxy'],
        ]);
        $this->assertSame('10.0.0.1', $ip);
    }

    public function testChangingProxyIpWithUnchangedClientIp(): void
    {
        $config = [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'cloudflare'],
        ];
        $a = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.20',
        ], $config);
        $b = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.20',
        ], $config);
        $this->assertSame('198.51.100.20', $a);
        $this->assertSame($a, $b);
    }

    public function testSpoofedHeadersFromUntrustedClientAreIgnored(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.1',
        ], [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'cloudflare'],
        ]);
        $this->assertSame('198.51.100.77', $ip);
    }

    #[DataProvider('cidrProvider')]
    public function testIpv4AndIpv6CidrMatching(string $ip, string $cidr, bool $expected): void
    {
        $this->assertSame($expected, ClientIpResolver::isTrustedProxy($ip, [$cidr]));
    }

    /**
     * @return list<array{0:string,1:string,2:bool}>
     */
    public static function cidrProvider(): array
    {
        return [
            ['172.69.155.38', '172.69.155.0/24', true],
            ['172.69.154.1', '172.69.155.0/24', false],
            ['192.0.2.1', '192.0.2.1', true],
            ['2001:db8::1', '2001:db8::/32', true],
            ['2001:db9::1', '2001:db8::/32', false],
        ];
    }

    public function testMalformedSingleIpAndIpv4SuffixRejected(): void
    {
        $config = [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['profile' => 'cloudflare'],
        ];
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10, 198.51.100.1',
        ], $config));
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10:443',
        ], $config));
        $this->assertNull(ClientIpResolver::normalizeIp('203.0.113.10:8080'));
        $this->assertNull(ClientIpResolver::normalizeIp('203.0.113.10foo'));
    }

    public function testEmptyXffHopsFailClosed(): void
    {
        $config = [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['profile' => 'generic_proxy'],
        ];
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9,,10.0.0.2',
        ], $config));
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9,',
        ], $config));
    }

    public function testMultipleProxyHopsWalkTrustedChain(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.3',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.2',
        ], [
            'trusted_proxies' => ['10.0.0.0/8'],
            'client_ip' => ['profile' => 'generic_proxy'],
        ]);
        $this->assertSame('203.0.113.9', $ip);
    }

    public function testModRemoteipProfileUsesRemoteAddrOnly(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '203.0.113.44',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
        ], [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => ['profile' => 'mod_remoteip'],
        ]);
        $this->assertSame('203.0.113.44', $ip);
    }

    public function testHttpsForwardedProtoNotRequiredWhenOriginHasTls(): void
    {
        $this->assertTrue(Https::isSecure([
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ], [
            'trusted_proxies' => ['172.69.155.0/24'],
            'trusted_proxy_headers' => [],
            'client_ip' => ['profile' => 'cloudflare'],
        ]));
    }
}
