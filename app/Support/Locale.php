<?php

declare(strict_types=1);

namespace SecDesk\Support;

final class Locale
{
    public const DEFAULT = 'cs';
    public const COOKIE = 'secdesk_locale';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return ['cs', 'en'];
    }

    public static function isValid(?string $locale): bool
    {
        return is_string($locale) && in_array($locale, self::all(), true);
    }

    public static function normalize(?string $locale): string
    {
        return self::isValid($locale) ? (string) $locale : self::DEFAULT;
    }

    public static function persistCookie(string $locale, bool $secure): void
    {
        $locale = self::normalize($locale);
        setcookie(self::COOKIE, $locale, [
            'expires' => time() + 365 * 24 * 60 * 60,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE] = $locale;
    }
}
