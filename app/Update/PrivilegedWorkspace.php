<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Validates and provisions the deploy-owned privileged updater workspace.
 */
final class PrivilegedWorkspace
{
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
                $this->paths->backupRoot(),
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

        WriterGate::provision($this->paths->writersLockPath(), 0660);
        $updateLock = $this->paths->lockPath();
        if (!is_file($updateLock)) {
            PathGuard::writeFileVerified($updateLock, '');
            chmod($updateLock, 0640);
            $created[] = $updateLock;
        }

        $engineSrc = $this->paths->root() . '/resources/update/recovery-engine.php';
        $healthSrc = $this->paths->root() . '/resources/update/health-check.php';
        foreach (
            [
                $engineSrc => $this->paths->toolsRoot() . '/recovery-engine.php',
                $healthSrc => $this->paths->toolsRoot() . '/health-check.php',
            ] as $src => $dst
        ) {
            if (!is_file($src)) {
                throw new RuntimeException('Missing packaged updater tool: ' . $src);
            }
            if (!copy($src, $dst)) {
                throw new RuntimeException('Unable to install privileged tool: ' . $dst);
            }
            chmod($dst, 0750);
            $created[] = $dst;
        }

        // Authoritative maintenance file (group-readable for PHP-FPM).
        $maint = $this->paths->privilegedMaintenancePath();
        if (!is_file($maint)) {
            PathGuard::writeFileVerified($maint, "{\"enabled\":false}\n");
            chmod($maint, 0640);
            $created[] = $maint;
        }

        $this->assertWorkspaceHardened();
        return $created;
    }

    public function assertWorkspaceHardened(): void
    {
        $root = $this->paths->privilegedRoot();
        $this->assertAllowedLocation($root);
        $this->assertDirectoryHardened($root);
        PathGuard::assertNoSymlinkAncestors($root);
        $this->assertAncestorsNotWorldWritable($root);

        foreach ([$this->paths->writersLockPath(), $this->paths->lockPath(), $this->paths->privilegedMaintenancePath()] as $file) {
            if (!is_file($file) || is_link($file)) {
                throw new RuntimeException('Required privileged file missing: ' . $file);
            }
            $perms = fileperms($file);
            if ($perms !== false && ($perms & 0002) === 0002) {
                throw new RuntimeException('Privileged file is world-writable: ' . $file);
            }
        }

        $engine = $this->paths->toolsRoot() . '/recovery-engine.php';
        if (!is_file($engine) || is_link($engine) || !is_readable($engine)) {
            throw new RuntimeException('Privileged recovery engine is not installed.');
        }
        // Never accept a recovery engine living under web-writable storage.
        $posix = str_replace('\\', '/', $engine);
        if (str_contains($posix, '/storage/')) {
            throw new RuntimeException('Recovery engine must not live under storage/.');
        }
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
        if ($perms !== false && ($perms & 0002) === 0002) {
            throw new RuntimeException('Privileged directory is world-writable: ' . $dir);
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

    private function assertAncestorsNotWorldWritable(string $path): void
    {
        $current = $path;
        for ($i = 0; $i < 64; $i++) {
            if (is_dir($current) && !is_link($current)) {
                $perms = fileperms($current);
                if ($perms !== false && ($perms & 0002) === 0002) {
                    // /tmp style parents are unacceptable for privileged workspace containment.
                    throw new RuntimeException('World-writable ancestor rejected for privileged root: ' . $current);
                }
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }
    }
}
