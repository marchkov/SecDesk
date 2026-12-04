<?php

declare(strict_types=1);

namespace SecDesk\Integrations\Nessus;

/**
 * Reads hostname evidence from Nessus informational plugin output.
 * It does not query DNS.
 */
final class NessusHostIdentity
{
    public const PLUGIN_FQDN = '12053';

    public const PLUGIN_DNS = '46180';

    public const PLUGIN_NETBIOS = '10150';

    /**
     * @return list<array{kind:string,name:string,display:string,plugin:string}>
     */
    public static function parse(string $pluginId, string $output): array
    {
        $found = match ($pluginId) {
            self::PLUGIN_FQDN => self::fqdn($output),
            self::PLUGIN_DNS => self::aliases($output),
            self::PLUGIN_NETBIOS => self::netbios($output),
            default => [],
        };
        $unique = [];
        foreach ($found as $item) {
            $unique[$item['kind'] . '|' . $item['name']] = $item;
        }

        return array_values($unique);
    }

    public static function normalize(string $name): ?string
    {
        $name = strtolower(rtrim(trim($name), '.'));
        if ($name === '' || strlen($name) > 253 || filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $pattern = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/';
        if (preg_match($pattern, $name) !== 1) {
            return null;
        }

        return $name;
    }

    /**
     * @return list<array{kind:string,name:string,display:string,plugin:string}>
     */
    private static function fqdn(string $output): array
    {
        $found = [];
        if (preg_match_all('/resolves as\s+([^\s,;]+)/i', $output, $matches) < 1) {
            return [];
        }
        foreach ($matches[1] as $raw) {
            $item = self::item('fqdn', (string) $raw, self::PLUGIN_FQDN);
            if ($item !== null) {
                $found[] = $item;
            }
        }

        return $found;
    }

    /**
     * @return list<array{kind:string,name:string,display:string,plugin:string}>
     */
    private static function aliases(string $output): array
    {
        $found = [];
        $collect = false;
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/hostnames point to|additional dns/i', (string) $line) === 1) {
                $collect = true;
                continue;
            }
            if (!$collect || preg_match('/^\s*[-*]\s+(\S+)/', (string) $line, $match) !== 1) {
                continue;
            }
            $item = self::item('dns', $match[1], self::PLUGIN_DNS);
            if ($item !== null) {
                $found[] = $item;
            }
        }

        return $found;
    }

    /**
     * @return list<array{kind:string,name:string,display:string,plugin:string}>
     */
    private static function netbios(string $output): array
    {
        if (preg_match('/^\s*(.+?)\s*=\s*Computer name\s*$/mi', $output, $match) !== 1) {
            return [];
        }
        $item = self::item('netbios', $match[1], self::PLUGIN_NETBIOS);

        return $item === null ? [] : [$item];
    }

    /**
     * @return array{kind:string,name:string,display:string,plugin:string}|null
     */
    private static function item(string $kind, string $raw, string $plugin): ?array
    {
        $display = trim($raw, " \t.");
        $name = self::normalize($display);
        if ($name === null || $display === '') {
            return null;
        }

        return [
            'kind' => $kind,
            'name' => $name,
            'display' => $display,
            'plugin' => $plugin,
        ];
    }
}
