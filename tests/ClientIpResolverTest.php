<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SecDesk\Support\ClientIpResolver;
use SecDesk\Support\Https;

final class ClientIpResolverTest extends TestCase
{
    public function testDirectClientConnectionIgnoresSpoofedHeaders(): void
    {
        $server = [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
        ];
        $this->assertSame(
            '203.0.113.10',
            ClientIpResolver::resolve($server, ['trusted_proxies' => []])
        );
        $this->assertSame(
            '203.0.113.10',
            ClientIpResolver::resolve($server, [
                'trusted_proxies' => ['198.51.100.99'],
                'client_ip' => ['source' => 'forwarded', 'headers' => ['CF-Connecting-IP', 'X-Forwarded-For']],
            ])
        );
    }

    public function testTrustedCloudflareProxyUsesCfConnectingIp(): void
    {
        $server = [
            'REMOTE_ADDR' => '172.69.155.38',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.50',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50, 172.69.155.38',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
        $config = [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => [
                'source' => 'forwarded',
                'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
            ],
            'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        ];
        $this->assertSame('203.0.113.50', ClientIpResolver::resolve($server, $config));
        $this->assertTrue(Https::isSecure($server, $config));
    }

    public function testChangingProxyIpWithUnchangedClientIp(): void
    {
        $config = [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => [
                'source' => 'forwarded',
                'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
            ],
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
            'client_ip' => [
                'source' => 'forwarded',
                'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
            ],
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
            ['2001:db8::abcd', '2001:db8::abcd', true],
        ];
    }

    public function testMalformedForwardedHeadersAreRejected(): void
    {
        $config = [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => [
                'source' => 'forwarded',
                'headers' => ['X-Forwarded-For'],
            ],
        ];
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip, also-bad',
        ], $config));
        $this->assertSame('10.0.0.1', ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '%%%',
        ], [
            'trusted_proxies' => ['10.0.0.1'],
            'client_ip' => ['source' => 'forwarded', 'headers' => ['CF-Connecting-IP']],
        ]));
    }

    public function testMultipleProxyHopsWalkTrustedChain(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '10.0.0.3',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.2, 10.0.0.3',
        ], [
            'trusted_proxies' => ['10.0.0.0/8'],
            'client_ip' => [
                'source' => 'forwarded',
                'headers' => ['X-Forwarded-For'],
            ],
        ]);
        $this->assertSame('203.0.113.9', $ip);
    }

    public function testRemoteAddrSourceSkipsForwardedHeadersForModRemoteip(): void
    {
        $ip = ClientIpResolver::resolve([
            'REMOTE_ADDR' => '203.0.113.44',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
        ], [
            'trusted_proxies' => ['172.69.155.0/24'],
            'client_ip' => [
                'source' => 'remote_addr',
                'headers' => ['CF-Connecting-IP', 'X-Forwarded-For'],
            ],
        ]);
        $this->assertSame('203.0.113.44', $ip);
    }

    public function testHttpsTrustUsesCidrForProxyPeer(): void
    {
        $server = [
            'REMOTE_ADDR' => '172.69.155.39',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ];
        $this->assertTrue(Https::isSecure($server, [
            'trusted_proxies' => ['172.69.155.0/24'],
            'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        ]));
        $this->assertFalse(Https::isSecure($server, [
            'trusted_proxies' => ['10.0.0.0/8'],
            'trusted_proxy_headers' => ['X-Forwarded-Proto'],
        ]));
    }
}
