<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

use PDO;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Services\ConfigWriter;
use SecDesk\Services\InstallerService;

final class FoundationHarness
{
    private string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/secdesk-foundation-' . bin2hex(random_bytes(4));
        $this->mirrorProject($this->root);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function installer(): InstallerService
    {
        return new InstallerService(
            $this->root,
            new ConnectionFactory(),
            MigrationManager::fromProjectRoot($this->root),
            new PasswordHasher(),
            new ConfigWriter($this->root . '/config/config.php'),
        );
    }

    /**
     * @return array{installer:InstallerService,pdo:PDO,config:array<string,mixed>,token:string}
     */
    public function installSqlite(
        string $adminUser = 'AdminUser',
        string $adminPass = 'CorrectHorseBatteryStaple1'
    ): array {
        $installer = $this->installer();
        $token = $installer->generateSetupToken();
        $dbPath = $this->root . '/storage/database/app.sqlite';
        $hasher = new PasswordHasher();
        $state = [
            'step' => 8,
            'database' => [
                'driver' => 'sqlite',
                'sqlite' => ['path' => $dbPath],
                'mariadb' => [
                    'host' => '127.0.0.1',
                    'port' => 3306,
                    'database' => 'secdesk',
                    'username' => 'secdesk',
                    'password' => '',
                    'charset' => 'utf8mb4',
                ],
            ],
            'admin' => [
                'username' => $adminUser,
                'display_name' => 'Admin User',
                'password_hash' => $hasher->hash($adminPass),
            ],
            'app' => [
                'locale' => 'cs',
                'timezone' => 'UTC',
                'theme' => 'dark',
                'url' => 'http://127.0.0.1',
            ],
        ];
        $installer->finalize($state);
        /** @var array<string, mixed> $config */
        $config = require $this->root . '/config/config.php';
        $pdo = (new ConnectionFactory())->createFromConfig($config);
        return ['installer' => $installer, 'pdo' => $pdo, 'config' => $config, 'token' => $token];
    }

    /**
     * @return array{installer:InstallerService,pdo:PDO,config:array<string,mixed>}|null
     */
    public function installMariadbOrNull(
        string $adminUser = 'AdminUser',
        string $adminPass = 'CorrectHorseBatteryStaple1'
    ): ?array {
        $host = getenv('SECDESK_MARIADB_HOST');
        $database = getenv('SECDESK_MARIADB_DATABASE');
        $username = getenv('SECDESK_MARIADB_USER');
        if (!is_string($host) || $host === '' || !is_string($database) || $database === '' || !is_string($username) || $username === '') {
            return null;
        }

        // Destructive cleanup is isolated to disposable test/CI database names only.
        if (preg_match('/(test|ci|secdesk)/i', $database) !== 1) {
            throw new \RuntimeException(
                'Refusing MariaDB test cleanup: database name must contain test, ci, or secdesk.'
            );
        }

        $port = getenv('SECDESK_MARIADB_PORT');
        $password = getenv('SECDESK_MARIADB_PASSWORD');
        $installer = $this->installer();
        $installer->generateSetupToken();

        $factory = new ConnectionFactory();
        $pdo = $factory->createMariadb([
            'host' => $host,
            'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
            'database' => $database,
            'username' => $username,
            'password' => $password === false ? '' : (string) $password,
            'charset' => 'utf8mb4',
        ]);
        foreach (['login_attempts', 'audit_log', 'user_sessions', 'settings', 'users', 'schema_migrations'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }

        $hasher = new PasswordHasher();
        $state = [
            'step' => 8,
            'database' => [
                'driver' => 'mariadb',
                'sqlite' => ['path' => $this->root . '/storage/database/unused.sqlite'],
                'mariadb' => [
                    'host' => $host,
                    'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
                    'database' => $database,
                    'username' => $username,
                    'password' => $password === false ? '' : (string) $password,
                    'charset' => 'utf8mb4',
                ],
            ],
            'admin' => [
                'username' => $adminUser,
                'display_name' => 'Admin User',
                'password_hash' => $hasher->hash($adminPass),
            ],
            'app' => [
                'locale' => 'cs',
                'timezone' => 'UTC',
                'theme' => 'dark',
                'url' => 'http://127.0.0.1',
            ],
        ];
        $installer->finalize($state);
        /** @var array<string, mixed> $config */
        $config = require $this->root . '/config/config.php';
        $pdo = $factory->createFromConfig($config);
        return ['installer' => $installer, 'pdo' => $pdo, 'config' => $config];
    }

    public function cleanup(): void
    {
        $this->deleteTree($this->root);
    }

    private function mirrorProject(string $target): void
    {
        $src = dirname(__DIR__, 2);
        foreach (['app', 'database', 'lang', 'bin'] as $dir) {
            $this->copyTree($src . '/' . $dir, $target . '/' . $dir);
        }
        mkdir($target . '/config', 0770, true);
        copy($src . '/config/config.example.php', $target . '/config/config.example.php');
        if (is_file($src . '/config/.htaccess')) {
            copy($src . '/config/.htaccess', $target . '/config/.htaccess');
        }
        // Never copy a real config.php into the disposable harness root.
        foreach (['storage/database', 'storage/logs', 'storage/uploads', 'storage/backups', 'storage/install', 'public'] as $dir) {
            mkdir($target . '/' . $dir, 0770, true);
        }
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0770, true);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $dest = $to . '/' . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0770, true);
                }
            } else {
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    mkdir($dir, 0770, true);
                }
                copy($item->getPathname(), $dest);
            }
        }
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
