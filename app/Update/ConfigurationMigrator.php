<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;
use SecDesk\Services\ConfigWriter;

/**
 * Merges new config keys without overwriting existing operator settings.
 */
final class ConfigurationMigrator
{
    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $defaultsFromPackage Example/default tree from the new package
     * @return array<string, mixed> Migrated config
     */
    public function migrate(array $defaultsFromPackage, string $targetVersion): array
    {
        $configPath = $this->projectRoot . '/config/config.php';
        if (!is_file($configPath)) {
            throw new RuntimeException('Installed config.php is missing.');
        }
        /** @var mixed $loaded */
        $loaded = require $configPath;
        if (!is_array($loaded)) {
            throw new RuntimeException('Installed config.php is invalid.');
        }
        $merged = $this->mergePreserve($loaded, $defaultsFromPackage);
        if (!isset($merged['app']) || !is_array($merged['app'])) {
            $merged['app'] = [];
        }
        $merged['app']['version'] = $targetVersion;
        (new ConfigWriter($configPath))->writeAtomically($merged);
        return $merged;
    }

    /**
     * Recursively add missing keys from defaults; never overwrite existing scalars/arrays values
     * except nested merge for arrays where installed keys win on conflict.
     *
     * @param array<string, mixed> $installed
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    public function mergePreserve(array $installed, array $defaults): array
    {
        foreach ($defaults as $key => $defaultValue) {
            if (!array_key_exists($key, $installed)) {
                $installed[$key] = $defaultValue;
                continue;
            }
            if (is_array($defaultValue) && is_array($installed[$key])) {
                /** @var array<string, mixed> $nestedInstalled */
                $nestedInstalled = $installed[$key];
                /** @var array<string, mixed> $nestedDefault */
                $nestedDefault = $defaultValue;
                $installed[$key] = $this->mergePreserve($nestedInstalled, $nestedDefault);
            }
        }
        return $installed;
    }
}
