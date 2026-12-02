<?php

declare(strict_types=1);

namespace SecDesk\Update;

use PDO;
use RuntimeException;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;

final class HealthCheckService
{
    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string> Passing check labels
     */
    public function verify(array $config, string $expectedVersion, int $expectedSchemaVersion): array
    {
        $passed = [];
        $autoload = $this->projectRoot . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new RuntimeException('Autoload missing after update.');
        }
        require_once $autoload;
        $passed[] = 'autoload';

        foreach (['app/Application.php', 'public/index.php', 'config/config.php'] as $relative) {
            $path = $this->projectRoot . '/' . $relative;
            if (!is_file($path)) {
                throw new RuntimeException('Required file missing: ' . $relative);
            }
            $lint = [];
            $code = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $lint, $code);
            if ($code !== 0) {
                throw new RuntimeException('PHP syntax check failed for ' . $relative);
            }
        }
        $passed[] = 'php_syntax';

        $version = (string) ($config['app']['version'] ?? '');
        if ($version !== $expectedVersion) {
            throw new RuntimeException('Application version mismatch after update.');
        }
        $passed[] = 'app_version';

        $pdo = (new ConnectionFactory())->createFromConfig($config);
        $ping = $pdo->query('SELECT 1');
        if ($ping === false) {
            throw new RuntimeException('Database ping failed after update.');
        }
        $ping->fetchColumn();
        $passed[] = 'database_connectivity';

        $migrations = MigrationManager::fromProjectRoot($this->projectRoot);
        $driver = (string) ($config['database']['driver'] ?? 'sqlite');
        $current = $migrations->currentVersion($pdo);
        if ($current < $expectedSchemaVersion) {
            throw new RuntimeException('Schema version is behind expected after update.');
        }
        $migrations->verifyApplied($pdo, $migrations->loadMigrations($driver));
        $passed[] = 'schema_version';

        if (!class_exists(\SecDesk\Application::class)) {
            throw new RuntimeException('Application class missing after update.');
        }
        $passed[] = 'bootstrap_class';

        return $passed;
    }
}
