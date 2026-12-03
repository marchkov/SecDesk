<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Validates and provisions the deploy-owned privileged updater workspace.
 *
 * Refuses trees whose ancestors are effectively writable by the PHP-FPM runtime
 * identity (owner match with u+w, group match with g+w, or world-writable).
 * Does not modify shared host parents (e.g. aaPanel /www/wwwroot).
 */
final class PrivilegedWorkspace
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly UpdatePaths $paths,
        private readonly array $config = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function provision(): array
    {
        $created = [];
        $root = $this->paths->privilegedRoot();
        $this->assertAllowedLocation($root);

        foreach (
            [
                $root,
                $this->paths->trustedStagingRoot(),
                $this->paths->extractRoot(),
                $this->paths->toolsRoot(),
            ] as $dir
        ) {
            if (!is_dir($dir)) {
                PathGuard::assertSafeDirectory($dir, true, 0750);
                $created[] = $dir;
            }
            $this->assertDirectoryHardened($dir);
        }
        // Recovery points are deploy/root private (not group-readable by PHP-FPM).
        $recoveryRoot = $this->paths->backupRoot();
        if (!is_dir($recoveryRoot)) {
            PathGuard::assertSafeDirectory($recoveryRoot, true, 0700);
            $created[] = $recoveryRoot;
        }
        @chmod($recoveryRoot, 0700);
        $this->assertDirectoryHardened($recoveryRoot);

        // Group read only — runtime needs LOCK_SH via fopen('r'); deploy owns write for LOCK_EX.
        WriterGate::provision($this->paths->writersLockPath(), 0640);
        $updateLock = $this->paths->lockPath();
        if (!is_file($updateLock)) {
            PathGuard::writeFileVerified($updateLock, '');
            chmod($updateLock, 0640);
            $created[] = $updateLock;
        }

        $created = array_merge($created, $this->refreshBundledTools());

        $maint = $this->paths->privilegedMaintenancePath();
        if (!is_file($maint)) {
            PathGuard::writeFileVerified($maint, "{\"enabled\":false}\n");
            chmod($maint, 0640);
            $created[] = $maint;
        }

        $marker = $root . '/.provisioned';
        PathGuard::writeFileVerified($marker, gmdate('c') . "\n");
        chmod($marker, 0640);
        $created[] = $marker;

        $this->applyRuntimeGroupOwnership($root);
        $this->assertWorkspaceHardened();
        return $created;
    }

    /**
     * Atomically install resources/update tools into the privileged tools directory.
     *
     * Apply refreshes these copies before mutation so rollback uses the engine that
     * is already on disk, and again after a successful install so the next run matches
     * the release. Group ownership of an existing tool is preserved.
     *
     * @return list<string> installed tool paths
     */
    public function refreshBundledTools(): array
    {
        $installed = [];
        $engineSrc = $this->paths->root() . '/resources/update/recovery-engine.php';
        $healthSrc = $this->paths->root() . '/resources/update/health-check.php';
        $map = [
            $engineSrc => $this->paths->toolsRoot() . '/recovery-engine.php',
            $healthSrc => $this->paths->toolsRoot() . '/health-check.php',
        ];
        foreach ($map as $src => $dst) {
            if (!is_file($src) || is_link($src)) {
                throw new RuntimeException('Missing packaged updater tool: ' . $src);
            }
            $raw = file_get_contents($src);
            if (!is_string($raw) || $raw === '') {
                throw new RuntimeException('Unable to read updater tool: ' . $src);
            }
            if (is_link($dst)) {
                throw new RuntimeException('Refusing to replace symlinked privileged tool: ' . $dst);
            }
            PathGuard::writeFileVerified($dst, $raw);
            chmod($dst, 0750);
            $installed[] = $dst;
        }
        $this->applyRuntimeGroupToTools();

        return $installed;
    }

    private function applyRuntimeGroupToTools(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_getpwnam') || !function_exists('chgrp')) {
            return;
        }
        $name = $this->config['update']['runtime_user'] ?? null;
        if (!is_string($name) || $name === '') {
            return;
        }
        $pw = posix_getpwnam($name);
        if (!is_array($pw)) {
            return;
        }
        $gid = (int) $pw['gid'];
        foreach (
            [
                $this->paths->toolsRoot(),
                $this->paths->toolsRoot() . '/recovery-engine.php',
                $this->paths->toolsRoot() . '/health-check.php',
            ] as $path
        ) {
            if (file_exists($path) && !is_link($path)) {
                @chgrp($path, $gid);
            }
        }
    }

    /**
     * Assign the PHP-FPM runtime group on privileged paths so 0750/0640 remains
     * group-executable/readable without world access (deploy owner, runtime group).
     */
    private function applyRuntimeGroupOwnership(string $root): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_getpwnam') || !function_exists('chgrp')) {
            return;
        }
        $name = $this->config['update']['runtime_user'] ?? null;
        if (!is_string($name) || $name === '') {
            return;
        }
        $pw = posix_getpwnam($name);
        if (!is_array($pw)) {
            return;
        }
        $gid = (int) $pw['gid'];
        $paths = [
            $root,
            $this->paths->toolsRoot(),
            $this->paths->toolsRoot() . '/recovery-engine.php',
            $this->paths->toolsRoot() . '/health-check.php',
            $this->paths->writersLockPath(),
            $this->paths->lockPath(),
            $this->paths->privilegedMaintenancePath(),
            $root . '/.provisioned',
        ];
        foreach ($paths as $path) {
            if (file_exists($path)) {
                @chgrp($path, $gid);
            }
        }
        // setgid so atomic renames under the privileged root inherit the runtime group
        // without requiring the deploy user to chgrp after every state write.
        if (is_dir($root)) {
            $mode = @fileperms($root);
            if ($mode !== false) {
                @chmod($root, ($mode & 0777) | 02000);
            } else {
                @chmod($root, 02750);
            }
        }
    }

    public function assertWorkspaceHardened(): void
    {
        $root = $this->paths->privilegedRoot();
        $this->assertAllowedLocation($root);
        $this->assertDirectoryHardened($root);
        PathGuard::assertNoSymlinkAncestors($root);
        $this->assertAncestorsNotWritableByRuntime($root);
        $this->assertAncestorsNotWritableByRuntime($this->paths->root());

        foreach (
            [
                $this->paths->writersLockPath(),
                $this->paths->lockPath(),
                $this->paths->privilegedMaintenancePath(),
                $root . '/.provisioned',
            ] as $file
        ) {
            $this->assertPrivilegedStateFile($file, allowGroupWrite: false);
        }

        foreach (
            [
                $this->paths->toolsRoot() . '/recovery-engine.php',
                $this->paths->toolsRoot() . '/health-check.php',
            ] as $tool
        ) {
            if (!is_file($tool) || is_link($tool) || !is_readable($tool)) {
                throw new RuntimeException('Privileged tool missing or unreadable: ' . $tool);
            }
            $posix = str_replace('\\', '/', $tool);
            if (str_contains($posix, '/storage/')) {
                throw new RuntimeException('Privileged tool must not live under storage/.');
            }
            $perms = fileperms($tool);
            if ($perms === false) {
                throw new RuntimeException('Unable to read permissions for ' . $tool);
            }
            if (($perms & 0002) === 0002 || ($perms & 0020) === 0020) {
                throw new RuntimeException(
                    'Privileged tool must not be group- or world-writable: ' . $tool
                    . ' (expected mode 0750).'
                );
            }
        }
    }

    public static function isProvisioned(string $privilegedRoot): bool
    {
        $privilegedRoot = rtrim(str_replace('\\', '/', $privilegedRoot), '/');
        return is_file($privilegedRoot . '/.provisioned')
            || is_file($privilegedRoot . '/tools/recovery-engine.php');
    }

    private function assertAllowedLocation(string $root): void
    {
        $posix = rtrim(str_replace('\\', '/', $root), '/');
        $project = rtrim(str_replace('\\', '/', $this->paths->root()), '/');
        if ($posix === '' || str_contains($posix, "\0")) {
            throw new RuntimeException('Invalid privileged root.');
        }
        if (str_starts_with($posix . '/', $project . '/storage/')) {
            throw new RuntimeException('Privileged root must not be under storage/.');
        }
        if (str_starts_with($posix . '/', $project . '/public/')) {
            throw new RuntimeException('Privileged root must not be under public/.');
        }
    }

    private function assertDirectoryHardened(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            throw new RuntimeException('Privileged directory missing or is a symlink: ' . $dir);
        }
        $perms = fileperms($dir);
        if ($perms !== false && (($perms & 0002) === 0002 || ($perms & 0020) === 0020)) {
            throw new RuntimeException(
                'Privileged directory must not be group- or world-writable: ' . $dir . ' (expected 0750).'
            );
        }
        if (PHP_OS_FAMILY !== 'Windows' && function_exists('posix_getuid') && function_exists('fileowner')) {
            $expectedUser = $this->config['update']['deploy_user'] ?? null;
            if (is_string($expectedUser) && $expectedUser !== '' && function_exists('posix_getpwnam')) {
                $pw = posix_getpwnam($expectedUser);
                $owner = @fileowner($dir);
                if (is_array($pw) && is_int($owner) && (int) $pw['uid'] !== $owner) {
                    throw new RuntimeException(
                        'Privileged directory owner mismatch for deploy_user=' . $expectedUser . ': ' . $dir
                    );
                }
            }
        }
    }

    private function assertPrivilegedStateFile(string $file, bool $allowGroupWrite): void
    {
        if (!is_file($file) || is_link($file)) {
            throw new RuntimeException('Required privileged file missing or is a symlink: ' . $file);
        }
        $perms = fileperms($file);
        if ($perms === false) {
            throw new RuntimeException('Unable to read permissions for ' . $file);
        }
        if (($perms & 0002) === 0002) {
            throw new RuntimeException('Privileged file is world-writable: ' . $file);
        }
        if (!$allowGroupWrite && ($perms & 0020) === 0020) {
            throw new RuntimeException(
                'Privileged state/tool file must not be group-writable: ' . $file
                . ' (writers.lock and state files need group-read at most, mode 0640).'
            );
        }
    }

    /**
     * Reject ancestors that the configured runtime identity can effectively write
     * (rename/replace the application or privileged workspace).
     */
    private function assertAncestorsNotWritableByRuntime(string $path): void
    {
        $identity = $this->resolveRuntimeIdentity();
        // Check parents only (not the leaf). Runtime may be group on the app dir (0750 deploy:www);
        // the aaPanel failure mode is a runtime-writable *parent* that can rename/replace the leaf.
        $current = dirname($path);
        for ($i = 0; $i < 64; $i++) {
            if (is_dir($current) && !is_link($current)) {
                if ($this->isEffectivelyWritableByRuntime($current, $identity)) {
                    throw new RuntimeException(
                        'Ancestor is writable by the PHP-FPM runtime identity; privileged updates are refused: '
                        . $current
                        . '. The runtime could rename/replace the application directory. '
                        . 'Do not change shared aaPanel parents automatically. '
                        . 'Safe alternatives: place SecDesk under a deploy/root-owned parent '
                        . '(e.g. /opt/secdesk with DocumentRoot → public/), or ensure every ancestor '
                        . 'of the app and privileged_root is owned by deploy/root without group/world write '
                        . 'for the runtime user. See docs/updater.md § Deployment containment.'
                    );
                }
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
    }

    /**
     * @return array{uid:?int,gid:?int,gids:list<int>,name:?string}
     */
    private function resolveRuntimeIdentity(): array
    {
        $name = $this->config['update']['runtime_user'] ?? null;
        if (!is_string($name) || $name === '') {
            if (PHP_OS_FAMILY !== 'Windows') {
                throw new RuntimeException(
                    'update.runtime_user must be set so privileged workspace containment can be verified '
                    . '(PHP-FPM pool user, e.g. www / www-data).'
                );
            }
            return ['uid' => null, 'gid' => null, 'gids' => [], 'name' => null];
        }
        if (!function_exists('posix_getpwnam')) {
            return ['uid' => null, 'gid' => null, 'gids' => [], 'name' => $name];
        }
        $pw = posix_getpwnam($name);
        if (!is_array($pw)) {
            throw new RuntimeException('update.runtime_user does not resolve on this host: ' . $name);
        }
        $uid = (int) $pw['uid'];
        $gid = (int) $pw['gid'];
        $gids = [$gid];
        if (function_exists('posix_getgrouplist')) {
            $list = @posix_getgrouplist($name, $gid);
            if (is_array($list)) {
                foreach ($list as $extra) {
                    if (is_int($extra) || ctype_digit((string) $extra)) {
                        $gids[] = (int) $extra;
                    }
                }
            }
        }
        return [
            'uid' => $uid,
            'gid' => $gid,
            'gids' => array_values(array_unique($gids)),
            'name' => $name,
        ];
    }

    /**
     * @param array{uid:?int,gid:?int,gids?:list<int>,name:?string} $identity
     */
    private function isEffectivelyWritableByRuntime(string $path, array $identity): bool
    {
        $perms = fileperms($path);
        if ($perms === false) {
            return false;
        }
        $mode = $perms & 0777;
        $uid = $identity['uid'];
        $gids = $identity['gids'] ?? [];
        if ($gids === [] && isset($identity['gid']) && is_int($identity['gid'])) {
            $gids = [$identity['gid']];
        }
        $owner = @fileowner($path);
        $group = @filegroup($path);

        // Non-sticky world-writable parents allow anyone to rename children.
        // Sticky world-writable (e.g. /tmp) only allows the directory owner (or entry owner) to replace others' entries.
        if (($mode & 0002) === 0002) {
            $sticky = ($perms & 01000) === 01000;
            if (!$sticky) {
                return true;
            }
            if ($uid !== null && is_int($owner) && $owner === $uid) {
                return true;
            }
        }

        if ($uid === null) {
            return $this->aclGrantsWriteToRuntime($path, $identity);
        }
        if (is_int($owner) && $owner === $uid && ($mode & 0200) === 0200) {
            return true;
        }
        // Primary + supplementary groups: group-write on a parent is enough to rename/replace the leaf.
        if (is_int($group) && ($mode & 0020) === 0020 && in_array($group, $gids, true)) {
            return true;
        }
        return $this->aclGrantsWriteToRuntime($path, $identity);
    }

    /**
     * Best-effort POSIX ACL check via getfacl (when installed). Fail closed if ACL grants write.
     *
     * @param array{uid:?int,gid:?int,gids?:list<int>,name:?string} $identity
     */
    private function aclGrantsWriteToRuntime(string $path, array $identity): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return false;
        }
        $lines = [];
        $code = 1;
        exec('getfacl -c -p ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $code);
        if ($code !== 0 || $lines === []) {
            return false;
        }
        $uid = $identity['uid'];
        $name = $identity['name'] ?? null;
        $gids = $identity['gids'] ?? [];
        $groupNames = [];
        if (function_exists('posix_getgrgid')) {
            foreach ($gids as $gid) {
                $gr = @posix_getgrgid($gid);
                if (is_array($gr)) {
                    $groupNames[] = $gr['name'];
                }
            }
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, 'mask::')) {
                continue;
            }
            if (!preg_match('/^(user|group):([^:]*):([rwx\-]+)/', $line, $m)) {
                continue;
            }
            $perms = $m[3];
            if (!str_contains($perms, 'w')) {
                continue;
            }
            $kind = $m[1];
            $who = $m[2];
            if ($kind === 'user') {
                if ($who === '' && $uid !== null) {
                    // user:: entry is owner — already covered by unix mode owner check.
                    continue;
                }
                if ($name !== null && $who === $name) {
                    return true;
                }
                if ($uid !== null && ctype_digit($who) && (int) $who === $uid) {
                    return true;
                }
            }
            if ($kind === 'group') {
                if ($who === '') {
                    continue;
                }
                if (in_array($who, $groupNames, true)) {
                    return true;
                }
                if (ctype_digit($who) && in_array((int) $who, $gids, true)) {
                    return true;
                }
            }
        }
        return false;
    }
}
