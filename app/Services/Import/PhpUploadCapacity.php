<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

/**
 * PHP will drop files past max_file_uploads and reject bodies past post_max_size.
 * The advertised limit must not be higher than those server limits.
 */
final class PhpUploadCapacity
{
    public static function maxFileUploads(): int
    {
        $value = (int) ini_get('max_file_uploads');

        return $value > 0 ? $value : 20;
    }

    public static function maxFileBytes(): int
    {
        $upload = self::bytes((string) ini_get('upload_max_filesize'));
        $post = self::bytes((string) ini_get('post_max_size'));
        $limits = array_filter([$upload, $post], static fn (int $bytes): bool => $bytes > 0);
        if ($limits === []) {
            return 33554432;
        }

        return min($limits);
    }

    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $number = is_numeric($unit) ? (float) $value : (float) substr($value, 0, -1);
        $multiplier = match ($unit) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };

        return (int) floor($number * $multiplier);
    }
}
