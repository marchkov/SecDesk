<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Validates identifiers and filesystem paths for privileged updater operations.
 */
final class PathGuard
{
    public const PLAN_ID_PATTERN = '/^upd-[A-Za-z0-9.\-]{1,96}$/';
    public const RECOVERY_ID_PATTERN = '/^rp-[A-Za-z0-9.\-]{1,96}$/';

    public static function assertPlanId(string $id): string
    {
        if (preg_match(self::PLAN_ID_PATTERN, $id) !== 1) {
            throw new RuntimeException('Invalid plan identifier.');
        }
        return $id;
    }

    public static function assertRecoveryId(string $id): string
    {
        if (preg_match(self::RECOVERY_ID_PATTERN, $id) !== 1) {
            throw new RuntimeException('Invalid recovery identifier.');
        }
        return $id;
    }

    /**
     * Resolve a path that must exist as a regular file (not a symlink) under $root.
     */
    public static function assertRegularFileUnder(string $path, string $root): string
    {
        self::assertNoSymlinkAncestors($path);
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Path is not a regular file: ' . $path);
        }
        $real = realpath($path);
        $rootReal = realpath($root);
        if ($real === false || $rootReal === false) {
            throw new RuntimeException('Unable to resolve path under root.');
        }
        if (!str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR) && $real !== $rootReal) {
            throw new RuntimeException('Path escapes allowed root.');
        }
        return $real;
    }

    /**
     * Ensure directory exists, is not a symlink, and has no symlink ancestors.
     */
    public static function assertSafeDirectory(string $path, bool $create = false, int $mode = 0750): string
    {
        if ($create && !is_dir($path)) {
            self::assertNoSymlinkAncestors(dirname($path));
            if (!mkdir($path, $mode, true) && !is_dir($path)) {
                throw new RuntimeException('Unable to create directory: ' . $path);
            }
        }
        if (!is_dir($path) || is_link($path)) {
            throw new RuntimeException('Unsafe or missing directory: ' . $path);
        }
        self::assertNoSymlinkAncestors($path);
        $real = realpath($path);
        if ($real === false) {
            throw new RuntimeException('Unable to resolve directory: ' . $path);
        }
        return $real;
    }

    public static function assertNoSymlinkAncestors(string $path): void
    {
        $current = $path;
        $seen = 0;
        while ($current !== '' && $current !== '/' && $current !== '\\' && $seen < 64) {
            if (is_link($current)) {
                throw new RuntimeException('Symlink rejected in path: ' . $current);
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
            $seen++;
        }
    }

    /**
     * Copy source bytes into an exclusive destination (no overwrite of existing file).
     */
    public static function exclusiveCopy(string $source, string $destination): void
    {
        self::assertNoSymlinkAncestors(dirname($destination));
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Exclusive destination already exists: ' . $destination);
        }
        if (!is_file($source) || is_link($source)) {
            throw new RuntimeException('Exclusive copy source is invalid.');
        }
        $dir = dirname($destination);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create exclusive copy directory.');
        }
        $tmp = $destination . '.partial-' . bin2hex(random_bytes(8));
        if (!copy($source, $tmp)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to copy into exclusive staging.');
        }
        if (!rename($tmp, $destination)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to finalize exclusive staging copy.');
        }
        chmod($destination, 0640);
    }

    public static function writeFileVerified(string $path, string $contents): void
    {
        self::assertNoSymlinkAncestors(dirname($path));
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create directory for write.');
        }
        // Preserve ownership across atomic replace so 0640 group-read for runtime survives.
        $preserveUid = null;
        $preserveGid = null;
        if (is_file($path) && !is_link($path)) {
            if (function_exists('fileowner')) {
                $owner = @fileowner($path);
                $preserveUid = is_int($owner) ? $owner : null;
            }
            if (function_exists('filegroup')) {
                $group = @filegroup($path);
                $preserveGid = is_int($group) ? $group : null;
            }
        }
        $tmp = $path . '.partial-' . bin2hex(random_bytes(8));
        $written = file_put_contents($tmp, $contents);
        if ($written === false || $written !== strlen($contents)) {
            @unlink($tmp);
            throw new RuntimeException('Incomplete write to temporary file.');
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to publish written file.');
        }
        if ($preserveUid !== null && function_exists('chown')) {
            @chown($path, $preserveUid);
        }
        if ($preserveGid !== null && function_exists('chgrp')) {
            @chgrp($path, $preserveGid);
        }
    }
}
