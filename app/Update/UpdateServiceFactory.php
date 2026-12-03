<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
use SecDesk\Repositories\UpdateRepository;

/**
 * Wires updater services from config without a heavy container.
 */
final class UpdateServiceFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly array $config,
        private readonly ?PDO $pdo = null,
    ) {
    }

    public function paths(): UpdatePaths
    {
        $paths = new UpdatePaths($this->projectRoot, $this->config);
        $paths->ensureWebDirectories();
        return $paths;
    }

    /**
     * @return list<string>
     */
    public function provisionPrivilegedWorkspace(): array
    {
        $paths = $this->paths();
        return (new PrivilegedWorkspace($paths, $this->config))->provision();
    }

    public function verifier(): PackageVerifier
    {
        return PackageVerifier::loadPublicKeyFromFile($this->paths()->publicKeyPath($this->config));
    }

    public function maintenance(): MaintenanceService
    {
        return new MaintenanceService($this->paths()->privilegedMaintenancePath());
    }

    public function state(): UpdateStateStore
    {
        $paths = $this->paths();
        return new UpdateStateStore($paths->journalPath(), $paths->webStatusPath());
    }

    public function planner(): UpdatePlanner
    {
        return new UpdatePlanner($this->paths(), $this->verifier());
    }

    public function repository(): ?UpdateRepository
    {
        return $this->pdo !== null ? new UpdateRepository($this->pdo) : null;
    }

    public function engine(): UpdateEngine
    {
        $paths = $this->paths();
        return new UpdateEngine(
            $paths,
            $this->verifier(),
            new BackupService($paths->root(), $paths->backupRoot(), $paths->privilegedRoot()),
            $this->maintenance(),
            new ConfigurationMigrator($paths->root()),
            new HealthCheckService($paths->root(), $paths->privilegedRoot(), $this->config),
            $this->state(),
            $this->repository(),
        );
    }

    public function rollback(): RollbackService
    {
        return new RollbackService(
            $this->paths(),
            $this->maintenance(),
            $this->state(),
            $this->repository(),
        );
    }

    public function offlineProvider(): OfflinePackageProvider
    {
        return new OfflinePackageProvider($this->paths()->importRoot());
    }

    public function onlineProvider(): ?GitHubReleaseProvider
    {
        $update = is_array($this->config['update'] ?? null) ? $this->config['update'] : [];
        $enabled = (bool) ($update['online_enabled'] ?? false);
        if (!$enabled) {
            return null;
        }
        $owner = (string) ($update['github_owner'] ?? '');
        $repo = (string) ($update['github_repository'] ?? '');
        $token = $this->resolveToken($update);
        if ($owner === '' || $repo === '' || $token === '') {
            return null;
        }
        return new GitHubReleaseProvider($owner, $repo, $token);
    }

    /**
     * @param array<string, mixed> $update
     */
    private function resolveToken(array $update): string
    {
        $envName = (string) ($update['github_token_env'] ?? 'SECDESK_GITHUB_TOKEN');
        $fromEnv = getenv($envName);
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }
        $file = $update['github_token_file'] ?? null;
        if (is_string($file) && $file !== '' && is_readable($file) && !is_link($file)) {
            $raw = file_get_contents($file);
            return is_string($raw) ? trim($raw) : '';
        }
        return '';
    }

    public function requireTokenAbsentFromConfig(): void
    {
        $update = is_array($this->config['update'] ?? null) ? $this->config['update'] : [];
        foreach (['github_token', 'token', 'authorization'] as $forbidden) {
            if (!empty($update[$forbidden])) {
                throw new RuntimeException(
                    'GitHub tokens must not be stored in config.php; use github_token_env or github_token_file.'
                );
            }
        }
    }
}
