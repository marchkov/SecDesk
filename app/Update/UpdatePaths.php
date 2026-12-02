<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Separates the web-writable inbox from the deploy-owned privileged workspace.
 *
 * Web may write only under storage/updates/inbox and read the published status mirror.
 * Lock, journal, recovery points, trusted staging and extraction live under privileged_root.
 */
final class UpdatePaths
{
    private readonly string $privilegedRoot;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $projectRoot,
        array $config = [],
    ) {
        $configured = $config['update']['privileged_root'] ?? null;
        if (is_string($configured) && $configured !== '') {
            $this->privilegedRoot = rtrim(str_replace('\\', '/', $configured), '/');
        } else {
            $this->privilegedRoot = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/var/secdesk-update';
        }
        if ($this->privilegedRoot === '' || str_contains($this->privilegedRoot, "\0")) {
            throw new RuntimeException('Invalid privileged update root.');
        }
        $storagePrefix = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/storage/';
        if (str_starts_with($this->privilegedRoot . '/', $storagePrefix)) {
            throw new RuntimeException('Privileged update root must not be under storage/.');
        }
    }

    public function root(): string
    {
        return $this->projectRoot;
    }

    public function privilegedRoot(): string
    {
        return $this->privilegedRoot;
    }

    /** Web-writable untrusted inbox for offline imports and prepared packages. */
    public function inboxRoot(): string
    {
        return $this->projectRoot . '/storage/updates/inbox';
    }

    /** @deprecated Use inboxRoot() for web staging; trustedStagingRoot() for privileged. */
    public function updatesRoot(): string
    {
        return $this->projectRoot . '/storage/updates';
    }

    public function importRoot(): string
    {
        return $this->inboxRoot() . '/import';
    }

    /** Web-visible status mirror — never authoritative for recovery. */
    public function webStatusPath(): string
    {
        return $this->updatesRoot() . '/status.json';
    }

    /** Web-readable maintenance mirror for public/index.php (authoritative copy is privileged). */
    public function webMaintenancePath(): string
    {
        return $this->updatesRoot() . '/maintenance.json';
    }

    public function journalPath(): string
    {
        return $this->privilegedRoot . '/journal.json';
    }

    public function privilegedMaintenancePath(): string
    {
        return $this->privilegedRoot . '/maintenance.json';
    }

    public function lockPath(): string
    {
        return $this->privilegedRoot . '/update.lock';
    }

    public function writersLockPath(): string
    {
        return $this->privilegedRoot . '/writers.lock';
    }

    public function backupRoot(): string
    {
        return $this->privilegedRoot . '/recovery';
    }

    public function trustedStagingRoot(): string
    {
        return $this->privilegedRoot . '/staging';
    }

    public function extractRoot(): string
    {
        return $this->privilegedRoot . '/extract';
    }

    public function toolsRoot(): string
    {
        return $this->privilegedRoot . '/tools';
    }

    /** @deprecated Prefer webStatusPath / journalPath. */
    public function statePath(): string
    {
        return $this->journalPath();
    }

    /** @deprecated Prefer privilegedMaintenancePath / webMaintenancePath. */
    public function maintenancePath(): string
    {
        return $this->privilegedMaintenancePath();
    }

    /** @deprecated Web staging moved to inbox; privileged staging uses trustedStagingRoot. */
    public function stagingRoot(): string
    {
        return $this->inboxRoot() . '/staging';
    }

    public function planInboxDir(string $planId): string
    {
        return $this->inboxRoot() . '/plans/' . PathGuard::assertPlanId($planId);
    }

    public function planTrustedDir(string $planId): string
    {
        return $this->trustedStagingRoot() . '/' . PathGuard::assertPlanId($planId);
    }

    public function recoveryDir(string $recoveryId): string
    {
        return $this->backupRoot() . '/' . PathGuard::assertRecoveryId($recoveryId);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function publicKeyPath(array $config): string
    {
        $configured = $config['update']['public_key_path'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        return $this->projectRoot . '/config/keys/secdesk-release.pub';
    }

    /**
     * Ensure web inbox and privileged workspace exist with restrictive modes.
     *
     * @return list<string>
     */
    public function ensureDirectories(): array
    {
        $created = [];
        $webDirs = [
            $this->updatesRoot(),
            $this->inboxRoot(),
            $this->importRoot(),
            $this->stagingRoot(),
            $this->inboxRoot() . '/plans',
        ];
        foreach ($webDirs as $path) {
            if (!is_dir($path)) {
                PathGuard::assertSafeDirectory($path, true, 0750);
                $created[] = $path;
            }
        }
        $htaccess = $this->updatesRoot() . '/.htaccess';
        if (!is_file($htaccess)) {
            PathGuard::writeFileVerified($htaccess, "Require all denied\n");
            $created[] = $htaccess;
        }

        $privDirs = [
            $this->privilegedRoot,
            $this->backupRoot(),
            $this->trustedStagingRoot(),
            $this->extractRoot(),
            $this->toolsRoot(),
        ];
        foreach ($privDirs as $path) {
            if (!is_dir($path)) {
                PathGuard::assertSafeDirectory($path, true, 0750);
                $created[] = $path;
            }
        }
        return $created;
    }
}
