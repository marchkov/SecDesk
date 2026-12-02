<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * Resolves the end-client IP for private-first deployments.
 *
 * Primary mode is direct HTTPS (LAN/VPN): REMOTE_ADDR only.
 * Optional profiles enable Cloudflare or a generic reverse proxy.
 * Forwarded headers are never trusted unless REMOTE_ADDR matches
 * security.trusted_proxies (exact address or CIDR).
 *
 * X-Forwarded-For contract: hops may be overwritten or appended by proxies.
 * SecDesk walks from right to left (nearest peer), skips trusted hops, and
 * rejects empty/malformed hops without skipping them.
 */
final class ClientIpResolver
{
    public const PROFILE_DIRECT = 'direct';
    public const PROFILE_CLOUDFLARE = 'cloudflare';
    public const PROFILE_GENERIC_PROXY = 'generic_proxy';
    public const PROFILE_MOD_REMOTEIP = 'mod_remoteip';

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

        $profile = self::profile($securityConfig);
        if ($profile === self::PROFILE_DIRECT || $profile === self::PROFILE_MOD_REMOTEIP) {
            return $remote;
        }

        $trusted = self::trustedProxyList($securityConfig);
        if ($trusted === [] || !self::isTrustedProxy($remote, $trusted)) {
            return $remote;
        }

        return match ($profile) {
            self::PROFILE_CLOUDFLARE => self::fromSingleIpHeader($server, 'CF-Connecting-IP', $trusted) ?? $remote,
            self::PROFILE_GENERIC_PROXY => self::fromGenericProxy($server, $trusted, $remote),
            default => $remote,
        };
    }

    /**
     * @param array<string, mixed> $securityConfig
     */
    public static function profile(array $securityConfig): string
    {
        $clientIp = is_array($securityConfig['client_ip'] ?? null) ? $securityConfig['client_ip'] : [];
        if (isset($clientIp['profile']) && is_string($clientIp['profile']) && $clientIp['profile'] !== '') {
            $profile = strtolower(trim($clientIp['profile']));
            return match ($profile) {
                self::PROFILE_CLOUDFLARE,
                self::PROFILE_GENERIC_PROXY,
                self::PROFILE_MOD_REMOTEIP,
                self::PROFILE_DIRECT => $profile,
                default => self::PROFILE_DIRECT,
            };
        }

        // Legacy keys from 0.1.0-alpha.2 draft: source/headers.
        $source = (string) ($clientIp['source'] ?? '');
        if ($source === 'remote_addr') {
            return self::PROFILE_MOD_REMOTEIP;
        }
        $headers = $clientIp['headers'] ?? null;
        if (is_array($headers)) {
            foreach ($headers as $header) {
                if (is_string($header) && strtolower($header) === 'cf-connecting-ip') {
                    return self::PROFILE_CLOUDFLARE;
                }
            }
            return self::PROFILE_GENERIC_PROXY;
        }

        return self::PROFILE_DIRECT;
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

        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $ip = substr($ip, 1, -1);
        }

        // Reject IPv4 host:port / trailing junk instead of silently stripping.
        if (str_contains($ip, '.') && str_contains($ip, ':') && substr_count($ip, ':') === 1) {
            return null;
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
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    private static function fromGenericProxy(array $server, array $trustedProxies, string $remote): string
    {
        // Never honour CF-Connecting-IP on a generic proxy profile.
        $xff = self::clientFromForwardedFor(
            is_string($server['HTTP_X_FORWARDED_FOR'] ?? null) ? (string) $server['HTTP_X_FORWARDED_FOR'] : '',
            $trustedProxies,
            $remote
        );
        if ($xff !== null) {
            return $xff;
        }

        return self::fromSingleIpHeader($server, 'X-Real-IP', $trustedProxies) ?? $remote;
    }

    /**
     * Single-value headers must contain exactly one IP (no commas).
     *
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    private static function fromSingleIpHeader(array $server, string $header, array $trustedProxies): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        $raw = $server[$key] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '' || str_contains($raw, ',')) {
            return null;
        }
        $candidate = self::normalizeIp($raw);
        if ($candidate === null || self::isTrustedProxy($candidate, $trustedProxies)) {
            return null;
        }
        return $candidate;
    }

    /**
     * @param list<string> $trustedProxies
     */
    private static function clientFromForwardedFor(
        string $headerValue,
        array $trustedProxies,
        string $remote
    ): ?string {
        $headerValue = trim($headerValue);
        if ($headerValue === '') {
            return null;
        }

        // Preserve empty hops so ",," / trailing commas fail closed.
        $parts = array_map('trim', explode(',', $headerValue));
        if ($parts === []) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '') {
                return null;
            }
        }

        $chain = $parts;
        $chain[] = $remote;

        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $candidate = self::normalizeIp($chain[$i]);
            if ($candidate === null) {
                return null;
            }
            if (!self::isTrustedProxy($candidate, $trustedProxies)) {
                return $candidate;
            }
        }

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
