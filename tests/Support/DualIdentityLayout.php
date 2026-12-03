<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

use RuntimeException;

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

        // Harden code/config trees only — never strip group-write from storage in a whole-tree pass.
        foreach (self::codeTrees() as $tree) {
            $path = $root . '/' . $tree;
            if (!is_dir($path) && !is_file($path)) {
                continue;
            }
            self::sudo('chmod -R u+rwX,g+rX,g-w,o-rwx ' . escapeshellarg($path));
        }

        // Traversable app root + var for runtime group; no world access.
        self::sudo('chmod 0750 ' . $qRoot);
        if (is_dir($root . '/var')) {
            self::sudo('chmod 0750 ' . escapeshellarg($root . '/var'));
        }

        $configDir = $root . '/config';
        if (is_dir($configDir)) {
            self::sudo('chmod 2750 ' . escapeshellarg($configDir));
        }
        $config = $configDir . '/config.php';
        if (is_file($config)) {
            self::sudo('chmod 0640 ' . escapeshellarg($config));
            self::sudo('chgrp ' . $qRuntime . ' ' . escapeshellarg($config));
        }

        $storage = $root . '/storage';
        if (is_dir($storage)) {
            self::sudo('chown -R ' . $qDeploy . ':' . $qRuntime . ' ' . escapeshellarg($storage));
            self::sudo('chmod -R u+rwX,g+rwX,o-rwx ' . escapeshellarg($storage));
            self::sudo(
                'find ' . escapeshellarg($storage) . ' -type d -exec chmod 2770 {} +'
            );
            $logs = $storage . '/logs';
            if (is_dir($logs)) {
                self::sudo('chmod 2770 ' . escapeshellarg($logs));
            }
        }

        $priv = $root . '/var/secdesk-update';
        if (is_dir($priv)) {
            self::hardenPrivileged($priv, $deployUser, $runtimeUser);
        }

        // Optional Caddy-like named-user ACL on public/ (when setfacl + SECDESK_TEST_ACL_USER exist).
        self::applyPublicAccessAcl($root);

        return true;
    }

    /**
     * Grant a named user (default: caddy or SECDESK_TEST_ACL_USER) rx on public/ via POSIX ACL.
     * Models production Caddy access without world-readable code.
     */
    public static function applyPublicAccessAcl(string $root, ?string $aclUser = null): bool
    {
        if (PHP_OS_FAMILY === 'Windows' || !self::canSudoRoot()) {
            return false;
        }
        $aclUser = $aclUser ?? (getenv('SECDESK_TEST_ACL_USER') ?: 'caddy');
        if (!is_string($aclUser) || $aclUser === '' || !is_array(@posix_getpwnam($aclUser))) {
            return false;
        }
        $lines = [];
        $code = 1;
        exec('command -v setfacl 2>/dev/null', $lines, $code);
        if ($code !== 0) {
            return false;
        }
        $public = rtrim($root, '/\\') . '/public';
        if (!is_dir($public)) {
            return false;
        }
        self::sudo('setfacl -R -m ' . escapeshellarg('u:' . $aclUser . ':rx') . ' ' . escapeshellarg($public));
        self::sudo('setfacl -d -m ' . escapeshellarg('u:' . $aclUser . ':rx') . ' ' . escapeshellarg($public));
        return true;
    }

    public static function hardenPrivileged(string $privilegedRoot, string $deployUser, string $runtimeUser): void
    {
        if (!self::canSudoRoot()) {
            return;
        }
        $qPriv = escapeshellarg($privilegedRoot);
        self::sudo('chown -R ' . escapeshellarg($deployUser) . ':' . escapeshellarg($runtimeUser) . ' ' . $qPriv);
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
        foreach (['staging', 'extract'] as $dir) {
            $path = $privilegedRoot . '/' . $dir;
            if (is_dir($path)) {
                self::sudo('chmod 0750 ' . escapeshellarg($path));
            }
        }
        // Recovery archives are deploy-only (0700); runtime must not read dumps/zips.
        $recovery = $privilegedRoot . '/recovery';
        if (is_dir($recovery)) {
            self::sudo('chmod 0700 ' . escapeshellarg($recovery));
            self::sudo(
                'find ' . escapeshellarg($recovery) . ' -type d -exec chmod 0700 {} +'
            );
            self::sudo(
                'find ' . escapeshellarg($recovery) . ' -type f -exec chmod 0600 {} +'
            );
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
        // Always go through bash so escapeshellarg quotes are honored.
        $full = 'sudo -n -- bash -lc ' . escapeshellarg($command) . ' 2>&1';
        $lines = [];
        $code = 0;
        exec($full, $lines, $code);
        if ($code !== 0) {
            throw new RuntimeException(
                'DualIdentityLayout sudo failed (' . $code . '): ' . $command
                . ' :: ' . implode("\n", $lines)
            );
        }
    }
}
