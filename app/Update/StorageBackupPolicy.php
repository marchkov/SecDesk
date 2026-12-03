<?php

declare(strict_types=1);

namespace SecDesk\Update;

/**
 * Persistent vs ephemeral policy for storage/ recovery archives.
 *
 * Ephemeral paths are omitted from recovery zips and must never be resurrected on rollback.
 * Unreadable persistent paths fail closed (no silent skip).
 */
final class StorageBackupPolicy
{
    /** Top-level storage/ directory names that are never archived. */
    public const EPHEMERAL_TOP_LEVEL = [
        'sessions',
        'tmp',
        'temp',
        'cache',
        'caches',
        'updates',
        'install',
    ];

    /**
     * @param string $relativePosix path relative to storage/ using forward slashes
     */
    public static function isEphemeralRelative(string $relativePosix): bool
    {
        $relativePosix = ltrim(str_replace('\\', '/', $relativePosix), '/');
        if ($relativePosix === '') {
            return false;
        }
        $parts = explode('/', $relativePosix);
        $top = $parts[0];
        if (in_array($top, self::EPHEMERAL_TOP_LEVEL, true)) {
            return true;
        }
        $base = basename($relativePosix);
        // Native PHP session files sometimes land at storage root.
        if (str_starts_with($base, 'sess_')) {
            return true;
        }
        if (preg_match('/\.(?:tmp|temp|swp|bak)$/i', $base) === 1) {
            return true;
        }
        // Marker-only empty archive entry — not application data.
        if ($base === '.secdesk-empty-persistent') {
            return true;
        }
        return false;
    }

    /**
     * Refuse to restore ephemeral entries that should never reappear from an archive.
     *
     * @param string $zipEntryPosix full zip entry (e.g. storage/sessions/sess_x)
     */
    public static function isEphemeralZipEntry(string $zipEntryPosix): bool
    {
        $posix = ltrim(str_replace('\\', '/', $zipEntryPosix), '/');
        if (str_starts_with($posix, 'storage/')) {
            return self::isEphemeralRelative(substr($posix, strlen('storage/')));
        }
        return self::isEphemeralRelative($posix);
    }
}
