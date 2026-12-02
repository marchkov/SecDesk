<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * HTTPS detection with optional trusted reverse-proxy support.
 */
final class Https
{
    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $securityConfig
     */
    public static function isSecure(array $server, array $securityConfig): bool
    {
        if (self::directHttps($server)) {
            return true;
        }

        $trustedProxiesRaw = $securityConfig['trusted_proxies'] ?? [];
        if (!is_array($trustedProxiesRaw) || $trustedProxiesRaw === []) {
            return false;
        }
        /** @var list<mixed> $trustedProxies */
        $trustedProxies = array_values($trustedProxiesRaw);

        $remote = $server['REMOTE_ADDR'] ?? null;
        if (!is_string($remote) || $remote === '' || !self::ipIsTrusted($remote, $trustedProxies)) {
            return false;
        }

        $headers = $securityConfig['trusted_proxy_headers'] ?? ['X-Forwarded-Proto'];
        if (!is_array($headers)) {
            return false;
        }

        foreach ($headers as $header) {
            if (!is_string($header) || $header === '') {
                continue;
            }
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
            $value = $server[$key] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $first = strtolower(trim(explode(',', $value)[0]));
            if ($first === 'https' || $first === 'on' || $first === '1') {
                return true;
            }
        }

        return false;
    }

    /**
     * Production must fail closed: Secure cookies required when HTTPS is mandated.
     *
     * @param array<string, mixed> $appConfig
     * @param array<string, mixed> $securityConfig
     */
    public static function requireSecureCookies(array $appConfig, array $securityConfig, bool $https): void
    {
        if (!empty($securityConfig['allow_insecure_install'])) {
            return;
        }

        $env = (string) ($appConfig['env'] ?? 'local');
        $cookieSecure = (bool) ($securityConfig['cookie_secure'] ?? true);
        $requireHttps = (bool) ($securityConfig['require_https'] ?? ($env === 'production'));

        if (($requireHttps || ($env === 'production' && $cookieSecure)) && !$https) {
            throw new \RuntimeException(
                'HTTPS is required for this environment. Configure TLS or trusted_proxies explicitly.'
            );
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    private static function directHttps(array $server): bool
    {
        $https = $server['HTTPS'] ?? null;
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        $port = $server['SERVER_PORT'] ?? null;
        return is_string($port) && $port === '443';
    }

    /**
     * @param list<mixed> $trustedProxies
     */
    private static function ipIsTrusted(string $ip, array $trustedProxies): bool
    {
        foreach ($trustedProxies as $trusted) {
            if (!is_string($trusted) || $trusted === '') {
                continue;
            }
            if (hash_equals($trusted, $ip)) {
                return true;
            }
        }
        return false;
    }
}
