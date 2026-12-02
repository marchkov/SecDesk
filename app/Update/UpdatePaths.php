<?php

declare(strict_types=1);

namespace SecDesk\Update;

final class UpdatePaths
{
    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    public function root(): string
    {
        return $this->projectRoot;
    }

    public function updatesRoot(): string
    {
        return $this->projectRoot . '/storage/updates';
    }

    public function stagingRoot(): string
    {
        return $this->updatesRoot() . '/staging';
    }

    public function importRoot(): string
    {
        return $this->updatesRoot() . '/import';
    }

    public function statePath(): string
    {
        return $this->updatesRoot() . '/state.json';
    }

    public function maintenancePath(): string
    {
        return $this->updatesRoot() . '/maintenance.json';
    }

    public function lockPath(): string
    {
        return $this->updatesRoot() . '/update.lock';
    }

    public function backupRoot(): string
    {
        return $this->projectRoot . '/storage/backups/updates';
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
     * @return list<string>
     */
    public function ensureDirectories(): array
    {
        $created = [];
        foreach (
            [
                $this->updatesRoot(),
                $this->stagingRoot(),
                $this->importRoot(),
                $this->backupRoot(),
                $this->projectRoot . '/storage/updates/.htaccess',
            ] as $path
        ) {
            if (str_ends_with($path, '.htaccess')) {
                $dir = dirname($path);
                if (!is_dir($dir)) {
                    mkdir($dir, 0750, true);
                    $created[] = $dir;
                }
                if (!is_file($path)) {
                    file_put_contents($path, "Require all denied\n");
                    $created[] = $path;
                }
                continue;
            }
            if (!is_dir($path)) {
                mkdir($path, 0750, true);
                $created[] = $path;
            }
        }
        return $created;
    }
}
