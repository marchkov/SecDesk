<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

/**
 * Bounds for one Nessus upload. Values come from config and are re-checked on accept.
 */
final class ImportLimits
{
    public function __construct(
        public readonly int $maxFileBytes = 33554432,
        public readonly int $maxRows = 200000,
        public readonly int $maxFiles = 10,
        public readonly int $maxHosts = 20000,
        public readonly int $previewTtlSeconds = 3600,
        public readonly int $maxFieldChars = 200000,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $import = $config['import'] ?? null;
        if (!is_array($import)) {
            return new self();
        }
        return new self(
            maxFileBytes: self::positive($import['max_file_bytes'] ?? null, 33554432),
            maxRows: self::positive($import['max_rows'] ?? null, 200000),
            maxFiles: self::positive($import['max_files'] ?? null, 10),
            maxHosts: self::positive($import['max_hosts'] ?? null, 20000),
            previewTtlSeconds: self::positive($import['preview_ttl_seconds'] ?? null, 3600),
            maxFieldChars: self::positive($import['max_field_chars'] ?? null, 200000),
        );
    }

    private static function positive(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }
        return $default;
    }
}
