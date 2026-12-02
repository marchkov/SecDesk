<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

/**
 * Applies the production dual-identity filesystem model in Linux test harnesses.
 *
 * deploy:runtime ownership, no world read/write on code or config, storage group-writable only.
 */
final class DualIdentityLayout
{
    /**
     * @return list<string> relative code/config trees (read for runtime, write for deploy)
     */
    public static function codeTrees(): array
    {
        return ['app', 'bin', 'config', 'public', 'vendor', 'database', 'lang', 'resources', 'docs'];
    }

    /**
     * Apply ownership/modes under $root for deploy owner + runtime group.
     * Requires passwordless root sudo (CI). Returns false when unavailable.
     */
    public static function apply(string $root, string $deployUser, string $runtimeUser): bool
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_getpwnam')) {
            return false;
        }
        if (!is_array(@posix_getpwnam($deployUser)) || !is_array(@posix_getpwnam($runtimeUser))) {
            return false;
        }
        if (!self::canSudoRoot()) {
            return false;
        }

        $root = rtrim($root, '/\\');
        $qRoot = escapeshellarg($root);
        $qDeploy = escapeshellarg($deployUser);
        $qRuntime = escapeshellarg($runtimeUser);

        self::sudo('chown -R ' . $qDeploy . ':' . $qRuntime . ' ' . $qRoot);
        // Strip world access and group-write on the whole tree first.
        self::sudo('chmod -R u+rwX,g-w,o-rwx ' . $qRoot);

        foreach (self::codeTrees() as $tree) {
            $path = $root . '/' . $tree;
            if (!is_dir($path) && !is_file($path)) {
                continue;
            }
            // Group read/traverse only — runtime must not modify application code/config.
            self::sudo('chmod -R u+rwX,g+rX,o-rwx ' . escapeshellarg($path));
        }

        $storage = $root . '/storage';
        if (is_dir($storage)) {
            // Runtime needs WAL/upload/log write via group, never world.
            self::sudo('chown -R ' . $qDeploy . ':' . $qRuntime . ' ' . escapeshellarg($storage));
            self::sudo('chmod -R u+rwX,g+rwX,o-rwx ' . escapeshellarg($storage));
            // setgid so deploy-created DB/WAL inherit the runtime group.
            foreach (['', '/database', '/logs', '/uploads', '/backups', '/install', '/updates'] as $sub) {
                $dir = $storage . $sub;
                if (is_dir($dir)) {
                    self::sudo('chmod 2770 ' . escapeshellarg($dir));
                }
            }
            // Nested update inbox dirs also need group write for runtime imports.
            self::sudo(
                'find ' . escapeshellarg($storage)
                . ' -type d -exec chmod 2770 {} +'
            );
        }

        // Traversable app root + var for runtime group; no world execute required.
        self::sudo('chmod 0750 ' . $qRoot);
        if (is_dir($root . '/var')) {
            self::sudo('chmod 0750 ' . escapeshellarg($root . '/var'));
        }

        $configDir = $root . '/config';
        if (is_dir($configDir)) {
            // setgid so atomic config rewrites inherit the runtime group (0640 group-read).
            self::sudo('chmod 2750 ' . escapeshellarg($configDir));
        }
        $config = $configDir . '/config.php';
        if (is_file($config)) {
            self::sudo('chmod 0640 ' . escapeshellarg($config));
            self::sudo('chgrp ' . $qRuntime . ' ' . escapeshellarg($config));
        }

        $priv = $root . '/var/secdesk-update';
        if (is_dir($priv)) {
            self::hardenPrivileged($priv, $deployUser, $runtimeUser);
        }

        return true;
    }

    public static function hardenPrivileged(string $privilegedRoot, string $deployUser, string $runtimeUser): void
    {
        if (!self::canSudoRoot()) {
            return;
        }
        $qPriv = escapeshellarg($privilegedRoot);
        self::sudo('chown -R ' . escapeshellarg($deployUser) . ':' . escapeshellarg($runtimeUser) . ' ' . $qPriv);
        // setgid keeps atomic renames in the runtime group for 0640 group-read.
        self::sudo('chmod 2750 ' . $qPriv);
        foreach (['writers.lock', 'maintenance.json', '.provisioned', 'update.lock', 'journal.json'] as $file) {
            $path = $privilegedRoot . '/' . $file;
            if (is_file($path)) {
                self::sudo('chmod 0640 ' . escapeshellarg($path));
            }
        }
        $tools = $privilegedRoot . '/tools';
        if (is_dir($tools)) {
            self::sudo('chmod 0750 ' . escapeshellarg($tools));
            foreach (['health-check.php', 'recovery-engine.php'] as $tool) {
                $path = $tools . '/' . $tool;
                if (is_file($path)) {
                    self::sudo('chmod 0750 ' . escapeshellarg($path));
                }
            }
        }
        foreach (['recovery', 'staging', 'extract'] as $dir) {
            $path = $privilegedRoot . '/' . $dir;
            if (is_dir($path)) {
                self::sudo('chmod 0750 ' . escapeshellarg($path));
            }
        }
    }

    public static function canSudoRoot(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return false;
        }
        $lines = [];
        $code = 1;
        exec('sudo -n true 2>/dev/null', $lines, $code);
        return $code === 0;
    }

    private static function sudo(string $command): void
    {
        $lines = [];
        $code = 0;
        exec('sudo -n -- ' . $command . ' 2>&1', $lines, $code);
        unset($lines, $code);
    }
}
