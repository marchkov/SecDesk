<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * Resolves the end-client IP behind optional trusted reverse proxies.
 *
 * Forwarded headers are ignored unless REMOTE_ADDR matches trusted_proxies
 * (exact address or CIDR). Supports Cloudflare CF-Connecting-IP and
 * X-Forwarded-For chain walking.
 */
final class ClientIpResolver
{
    public const SOURCE_REMOTE_ADDR = 'remote_addr';
    public const SOURCE_FORWARDED = 'forwarded';

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $securityConfig
     */
    public static function resolve(array $server, array $securityConfig): string
    {
        $remote = self::normalizeIp((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === null) {
            return '0.0.0.0';
        }

        $clientIp = is_array($securityConfig['client_ip'] ?? null)
            ? $securityConfig['client_ip']
            : [];
        $source = (string) ($clientIp['source'] ?? self::SOURCE_FORWARDED);
        if ($source !== self::SOURCE_FORWARDED) {
            // Apache mod_remoteip / direct: REMOTE_ADDR is already the client.
            return $remote;
        }

        $trusted = self::trustedProxyList($securityConfig);
        if ($trusted === [] || !self::isTrustedProxy($remote, $trusted)) {
            return $remote;
        }

        $headers = $clientIp['headers'] ?? ['CF-Connecting-IP', 'X-Forwarded-For'];
        if (!is_array($headers)) {
            return $remote;
        }

        foreach ($headers as $header) {
            if (!is_string($header) || $header === '') {
                continue;
            }
            $resolved = self::fromHeader($server, $header, $trusted, $remote);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return $remote;
    }

    /**
     * @param array<string, mixed> $securityConfig
     * @return list<string>
     */
    public static function trustedProxyList(array $securityConfig): array
    {
        $raw = $securityConfig['trusted_proxies'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $out[] = trim($entry);
            }
        }
        return $out;
    }

    /**
     * @param list<string> $trustedProxies
     */
    public static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        $normalized = self::normalizeIp($ip);
        if ($normalized === null) {
            return false;
        }
        foreach ($trustedProxies as $trusted) {
            if (self::matchesTrustedEntry($normalized, $trusted)) {
                return true;
            }
        }
        return false;
    }

    public static function normalizeIp(string $ip): ?string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return null;
        }

        // Strip surrounding brackets used in some IPv6 notations.
        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $ip = substr($ip, 1, -1);
        }

        // Reject ports / zone IDs in host:port forms for IPv4; allow IPv6 as-is for filter_var.
        if (substr_count($ip, ':') === 1 && str_contains($ip, '.')) {
            // Likely IPv4:port
            $ip = explode(':', $ip, 2)[0];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            if ($packed === false) {
                return null;
            }
            $expanded = inet_ntop($packed);
            return is_string($expanded) ? $expanded : null;
        }

        return null;
    }

    /**
     * @param list<string> $trustedProxies
     * @param array<string, mixed> $server
     */
    private static function fromHeader(
        array $server,
        string $header,
        array $trustedProxies,
        string $remote
    ): ?string {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        $raw = $server[$key] ?? null;
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $headerName = strtolower($header);
        if ($headerName === 'cf-connecting-ip') {
            // Cloudflare sends a single client address.
            $candidate = self::normalizeIp(trim(explode(',', $raw)[0]));
            if ($candidate === null) {
                return null;
            }
            // Never accept a proxy address as the client via CF header.
            if (self::isTrustedProxy($candidate, $trustedProxies)) {
                return null;
            }
            return $candidate;
        }

        if ($headerName === 'x-forwarded-for' || $headerName === 'forwarded-for') {
            return self::clientFromForwardedFor($raw, $trustedProxies, $remote);
        }

        // Generic single-IP header (e.g. X-Real-IP) when explicitly listed.
        $candidate = self::normalizeIp(trim(explode(',', $raw)[0]));
        if ($candidate === null || self::isTrustedProxy($candidate, $trustedProxies)) {
            return null;
        }
        return $candidate;
    }

    /**
     * Walk X-Forwarded-For from right to left, skipping trusted proxies.
     *
     * @param list<string> $trustedProxies
     */
    private static function clientFromForwardedFor(
        string $headerValue,
        array $trustedProxies,
        string $remote
    ): ?string {
        $parts = array_values(array_filter(array_map('trim', explode(',', $headerValue)), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return null;
        }

        // Append REMOTE_ADDR as the rightmost hop (immediate peer).
        $chain = $parts;
        $chain[] = $remote;

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $candidate = self::normalizeIp($chain[$i]);
            if ($candidate === null) {
                // Malformed hop — stop trusting further left values.
                return null;
            }
            if (!self::isTrustedProxy($candidate, $trustedProxies)) {
                return $candidate;
            }
        }

        // Entire chain trusted; fall back to leftmost valid IP or remote.
        $left = self::normalizeIp($parts[0]);
        return $left ?? $remote;
    }

    private static function matchesTrustedEntry(string $ip, string $trusted): bool
    {
        $trusted = trim($trusted);
        if ($trusted === '') {
            return false;
        }

        if (!str_contains($trusted, '/')) {
            $trustedIp = self::normalizeIp($trusted);
            return $trustedIp !== null && hash_equals($trustedIp, $ip);
        }

        [$subnet, $maskRaw] = array_pad(explode('/', $trusted, 2), 2, '');
        $subnetIp = self::normalizeIp($subnet);
        if ($subnetIp === null || !ctype_digit($maskRaw)) {
            return false;
        }
        $mask = (int) $maskRaw;

        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnetIp);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = strlen($ipBin) * 8;
        if ($mask < 0 || $mask > $bits) {
            return false;
        }

        $bytes = intdiv($mask, 8);
        $remainder = $mask % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }
        $maskByte = (~((1 << (8 - $remainder)) - 1)) & 0xFF;
        return (ord($ipBin[$bytes]) & $maskByte) === (ord($subnetBin[$bytes]) & $maskByte);
    }
}
