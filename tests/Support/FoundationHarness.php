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
                    'database' => 'secdesk_test',
                    'username' => 'secdesk_test',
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
        // Test harness uses HTTP; explicit insecure-local flag required (never derived from URL alone).
        $installer->finalize($state, true);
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
        if (!DestructiveMariadb::isConfigured()) {
            return null;
        }

        $mariadb = DestructiveMariadb::requireConfig();
        DestructiveMariadb::resetFoundationTables();

        $installer = $this->installer();
        $installer->generateSetupToken();
        $hasher = new PasswordHasher();
        $state = [
            'step' => 8,
            'database' => [
                'driver' => 'mariadb',
                'sqlite' => ['path' => $this->root . '/storage/database/unused.sqlite'],
                'mariadb' => $mariadb,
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
        $installer->finalize($state, true);
        /** @var array<string, mixed> $config */
        $config = require $this->root . '/config/config.php';
        $pdo = (new ConnectionFactory())->createFromConfig($config);
        return ['installer' => $installer, 'pdo' => $pdo, 'config' => $config];
    }

    public function cleanup(): void
    {
        $confine = realpath($this->root);
        $this->deleteTree($this->root, $confine !== false ? $confine : $this->root);
    }

    private function mirrorProject(string $target): void
    {
        $src = dirname(__DIR__, 2);
        foreach (['app', 'database', 'lang', 'bin', 'docs', 'resources'] as $dir) {
            if (is_dir($src . '/' . $dir)) {
                $this->copyTree($src . '/' . $dir, $target . '/' . $dir);
            }
        }
        mkdir($target . '/config', 0770, true);
        copy($src . '/config/config.example.php', $target . '/config/config.example.php');
        if (is_file($src . '/config/.htaccess')) {
            copy($src . '/config/.htaccess', $target . '/config/.htaccess');
        }
        foreach (['storage/database', 'storage/logs', 'storage/uploads', 'storage/backups', 'storage/install', 'public'] as $dir) {
            mkdir($target . '/' . $dir, 0770, true);
        }
        if (is_file($src . '/public/index.php')) {
            copy($src . '/public/index.php', $target . '/public/index.php');
        }
        if (is_file($src . '/public/maintenance.php')) {
            copy($src . '/public/maintenance.php', $target . '/public/maintenance.php');
        }
        foreach (['composer.json', 'composer.lock'] as $file) {
            if (is_file($src . '/' . $file)) {
                copy($src . '/' . $file, $target . '/' . $file);
            }
        }
        // Prefer a directory junction/symlink to vendor for realistic health checks; fall back to copy autoload only.
        $vendorSrc = $src . '/vendor';
        $vendorDst = $target . '/vendor';
        if (is_dir($vendorSrc)) {
            if (PHP_OS_FAMILY === 'Windows') {
                // Junction does not require admin privileges.
                $cmd = 'cmd /c mklink /J ' . escapeshellarg($vendorDst) . ' ' . escapeshellarg($vendorSrc);
                exec($cmd . ' 2>NUL', $out, $code);
                if ($code !== 0 || !is_dir($vendorDst)) {
                    mkdir($vendorDst, 0770, true);
                    if (is_file($vendorSrc . '/autoload.php')) {
                        copy($vendorSrc . '/autoload.php', $vendorDst . '/autoload.php');
                    }
                }
            } else {
                if (!@symlink($vendorSrc, $vendorDst)) {
                    mkdir($vendorDst, 0770, true);
                    if (is_file($vendorSrc . '/autoload.php')) {
                        copy($vendorSrc . '/autoload.php', $vendorDst . '/autoload.php');
                    }
                }
            }
        }
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0755, true);
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $dest = $to . '/' . $iterator->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($dest)) {
                    mkdir($dest, 0755, true);
                }
            } else {
                $dir = dirname($dest);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                copy($item->getPathname(), $dest);
            }
        }
    }

    /**
     * Windows mklink /J is not is_link() and often not is_dir(), but realpath()
     * is the target. Detach that junction before copying or deleting a harness vendor tree.
     */
    public function detachEscapedPath(string $path): void
    {
        $confine = realpath($this->root);
        if ($confine === false || (!file_exists($path) && !is_link($path) && realpath($path) === false)) {
            return;
        }
        if (!$this->pathEscapes($path, $confine) && !is_link($path)) {
            return;
        }
        if (!@rmdir($path) && !@unlink($path)) {
            throw new \RuntimeException('Unable to detach path that escapes the test harness: ' . $path);
        }
    }

    private function pathEscapes(string $path, string $confine): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        $confineNorm = rtrim(str_replace('\\', '/', $confine), '/');
        $realNorm = rtrim(str_replace('\\', '/', $real), '/');

        return $realNorm !== $confineNorm && !str_starts_with($realNorm, $confineNorm . '/');
    }

    /**
     * Remove a harness tree without following a vendor junction/symlink out of $confine.
     * Windows directory junctions are not reported as symlinks and would otherwise
     * delete or overwrite the project vendor directory.
     */
    private function deleteTree(string $path, string $confine): void
    {
        if (is_link($path) || $this->pathEscapes($path, $confine)) {
            if (!@rmdir($path)) {
                @unlink($path);
            }
            return;
        }
        if (!is_dir($path)) {
            if (is_file($path)) {
                @unlink($path);
            }
            return;
        }
        $children = scandir($path);
        if ($children === false) {
            return;
        }
        foreach ($children as $child) {
            if ($child === '.' || $child === '..') {
                continue;
            }
            $this->deleteTree($path . DIRECTORY_SEPARATOR . $child, $confine);
        }
        @rmdir($path);
    }
}
