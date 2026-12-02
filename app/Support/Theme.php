<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * Bootstrap 5.3 color-mode helpers. Default application theme is dark.
 */
final class Theme
{
    public const DEFAULT = 'dark';
    public const COOKIE = 'secdesk_theme';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return ['dark', 'light'];
    }

    public static function isValid(?string $theme): bool
    {
        return is_string($theme) && in_array($theme, self::all(), true);
    }

    public static function normalize(?string $theme): string
    {
        return self::isValid($theme) ? (string) $theme : self::DEFAULT;
    }

    /**
     * Resolve active theme.
     * Precedence: explicit cookie → session → database → config → dark.
     */
    public static function resolve(
        ?string $cookie,
        ?string $session,
        ?string $database,
        ?string $config
    ): string {
        if (self::isValid($cookie)) {
            return (string) $cookie;
        }
        if (self::isValid($session)) {
            return (string) $session;
        }
        if (self::isValid($database)) {
            return (string) $database;
        }
        if (self::isValid($config)) {
            return (string) $config;
        }

        return self::DEFAULT;
    }

    public static function persistCookie(string $theme, bool $secure): void
    {
        $theme = self::normalize($theme);
        setcookie(self::COOKIE, $theme, [
            'expires' => time() + 365 * 24 * 60 * 60,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $theme;
    }

    /**
     * Synchronous boot script path (CSP-friendly anti-flash helper).
     */
    public static function bootScriptPath(): string
    {
        return '/assets/js/theme-boot.js';
    }
}
