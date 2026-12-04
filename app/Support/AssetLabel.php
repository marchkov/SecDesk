<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * Read-time asset label. NetBIOS is a display fallback only and never a hostname key.
 */
final class AssetLabel
{
    /**
     * @param list<string> $fqdns
     * @param list<string> $netbios
     */
    public static function resolve(
        ?string $hostname,
        array $fqdns,
        array $netbios,
        ?string $address,
        ?string $displayName = null
    ): string {
        $hostname = trim((string) $hostname);
        if ($hostname !== '') {
            return $hostname;
        }
        $fqdn = self::only($fqdns);
        if ($fqdn !== null) {
            return $fqdn;
        }
        $bios = self::only($netbios);
        if ($bios !== null) {
            return $bios;
        }
        $address = trim((string) $address);
        if ($address !== '') {
            return $address;
        }

        return trim((string) $displayName);
    }

    /**
     * @param list<string> $names
     */
    private static function only(array $names): ?string
    {
        $unique = [];
        foreach ($names as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $unique[strtolower($name)] = $name;
        }
        if (count($unique) !== 1) {
            return null;
        }

        return array_values($unique)[0];
    }
}
