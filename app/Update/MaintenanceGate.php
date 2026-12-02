<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Resolve authoritative privileged_root + maintenance for the front controller
 * without trusting web-writable mirrors.
 */
final class MaintenanceGate
{
    /**
     * @return array{privileged_root:string,enabled:bool,reason:?string,phase:?string}
     */
    public static function inspect(string $projectRoot): array
    {
        $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $privileged = self::resolvePrivilegedRoot($projectRoot);
        $path = $privileged . '/maintenance.json';
        if (!is_file($path) || is_link($path)) {
            if (is_dir($privileged)) {
                return [
                    'privileged_root' => $privileged,
                    'enabled' => true,
                    'reason' => 'Authoritative maintenance file missing (fail closed).',
                    'phase' => 'fail_closed',
                ];
            }
            return [
                'privileged_root' => $privileged,
                'enabled' => false,
                'reason' => null,
                'phase' => null,
            ];
        }
        $raw = file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [
                'privileged_root' => $privileged,
                'enabled' => true,
                'reason' => 'Maintenance state unreadable (fail closed).',
                'phase' => 'fail_closed',
            ];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !array_key_exists('enabled', $data)) {
            return [
                'privileged_root' => $privileged,
                'enabled' => true,
                'reason' => 'Maintenance state invalid (fail closed).',
                'phase' => 'fail_closed',
            ];
        }
        return [
            'privileged_root' => $privileged,
            'enabled' => !empty($data['enabled']),
            'reason' => isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : null,
            'phase' => isset($data['phase']) && is_string($data['phase']) ? $data['phase'] : null,
        ];
    }

    public static function resolvePrivilegedRoot(string $projectRoot): string
    {
        $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $configFile = $projectRoot . '/config/config.php';
        if (is_file($configFile) && !is_link($configFile)) {
            /** @var mixed $config */
            $config = require $configFile;
            if (is_array($config)) {
                $configured = $config['update']['privileged_root'] ?? null;
                if (is_string($configured) && $configured !== '') {
                    return rtrim(str_replace('\\', '/', $configured), '/');
                }
            }
        }
        return $projectRoot . '/var/secdesk-update';
    }
}
