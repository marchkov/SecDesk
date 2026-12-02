<?php

declare(strict_types=1);

namespace SecDesk\Services;

use PDO;
use RuntimeException;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Support\Clock;

final class InstallerService
{
    public function __construct(
        private readonly string $root,
        private readonly ConnectionFactory $connections,
        private readonly MigrationManager $migrations,
        private readonly PasswordHasher $hasher,
        private readonly ConfigWriter $configWriter,
    ) {
    }

    public function installDir(): string
    {
        return $this->root . '/storage/install';
    }

    public function lockPath(): string
    {
        return $this->installDir() . '/installed.lock';
    }

    public function tokenPath(): string
    {
        return $this->installDir() . '/setup.token';
    }

    public function statePath(): string
    {
        return $this->installDir() . '/state.json';
    }

    public function concurrencyLockPath(): string
    {
        return $this->installDir() . '/install.lock';
    }

    public function isInstalled(): bool
    {
        return is_file($this->lockPath()) && is_file($this->root . '/config/config.php');
    }

    public function ensureInstallDir(): void
    {
        if (!is_dir($this->installDir()) && !mkdir($this->installDir(), 0770, true) && !is_dir($this->installDir())) {
            throw new RuntimeException('Unable to create install directory.');
        }
    }

    public function generateSetupToken(): string
    {
        $this->ensureInstallDir();
        if ($this->isInstalled()) {
            throw new RuntimeException('Application is already installed.');
        }
        $token = bin2hex(random_bytes(32));
        $path = $this->tokenPath();
        if (file_put_contents($path, $token . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Unable to write setup token.');
        }
        @chmod($path, 0640);
        return $token;
    }

    public function validateSetupToken(?string $token): bool
    {
        if ($token === null || $token === '' || !is_file($this->tokenPath())) {
            return false;
        }
        $expected = trim((string) file_get_contents($this->tokenPath()));
        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * @return array<string, mixed>
     */
    public function readState(): array
    {
        if (!is_file($this->statePath())) {
            return ['step' => 1];
        }
        $decoded = json_decode((string) file_get_contents($this->statePath()), true);
        return is_array($decoded) ? $decoded : ['step' => 1];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function writeState(array $state): void
    {
        $this->ensureInstallDir();
        $json = json_encode($state, JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to encode installer state.');
        }
        $temp = $this->statePath() . '.tmp';
        if (file_put_contents($temp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write installer state.');
        }
        rename($temp, $this->statePath());
        @chmod($this->statePath(), 0640);
    }

    public function acquireConcurrencyLock(): void
    {
        $this->ensureInstallDir();
        $path = $this->concurrencyLockPath();
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            throw new RuntimeException('Unable to open installer lock.');
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            throw new RuntimeException('Another installation process is already running.');
        }
        // Keep lock for process lifetime via static reference.
        $GLOBALS['__secdesk_install_lock'] = $fh;
        fwrite($fh, (string) getmypid());
        fflush($fh);
    }

    /**
     * @return list<array{id:string,ok:bool,label:string}>
     */
    public function phpRequirementChecks(): array
    {
        $checks = [];
        $checks[] = [
            'id' => 'php_version',
            'ok' => version_compare(PHP_VERSION, '8.4.0', '>='),
            'label' => 'PHP >= 8.4 (current ' . PHP_VERSION . ')',
        ];
        foreach (['pdo', 'mbstring', 'openssl', 'json'] as $ext) {
            $checks[] = [
                'id' => 'ext_' . $ext,
                'ok' => extension_loaded($ext),
                'label' => 'Extension ' . $ext,
            ];
        }
        $checks[] = [
            'id' => 'ext_pdo_sqlite_or_mysql',
            'ok' => extension_loaded('pdo_sqlite') || extension_loaded('pdo_mysql'),
            'label' => 'At least one of pdo_sqlite / pdo_mysql',
        ];
        return $checks;
    }

    /**
     * @return list<array{path:string,ok:bool}>
     */
    public function permissionChecks(): array
    {
        $paths = [
            $this->root . '/storage',
            $this->root . '/storage/database',
            $this->root . '/storage/logs',
            $this->root . '/storage/uploads',
            $this->root . '/storage/backups',
            $this->root . '/storage/install',
            $this->root . '/config',
        ];
        $out = [];
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                @mkdir($path, 0770, true);
            }
            $out[] = ['path' => $path, 'ok' => is_dir($path) && is_writable($path)];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $databaseConfig
     */
    public function validateDatabaseConnection(array $databaseConfig): PDO
    {
        $driver = (string) ($databaseConfig['driver'] ?? '');
        if ($driver === 'sqlite') {
            $path = (string) ($databaseConfig['sqlite']['path'] ?? '');
            if ($path !== '' && is_file($path) && filesize($path) > 0) {
                throw new RuntimeException('SQLite database file already exists and is not empty. Refusing overwrite.');
            }
        }
        if ($driver === 'mariadb') {
            $pdoProbe = $this->connections->createMariadb($databaseConfig['mariadb']);
            $tables = $pdoProbe->query('SHOW TABLES');
            if ($tables !== false && $tables->fetch() !== false) {
                throw new RuntimeException('MariaDB database is not empty. Refusing overwrite.');
            }
            return $pdoProbe;
        }
        return $this->connections->createFromConfig(['database' => $databaseConfig]);
    }

    /**
     * Finalize installation: migrate, create admin, write config, lock installer.
     *
     * @param array<string, mixed> $state
     */
    public function finalize(array $state): void
    {
        if ($this->isInstalled()) {
            throw new RuntimeException('Application is already installed.');
        }
        $this->acquireConcurrencyLock();

        $database = $state['database'] ?? null;
        $admin = $state['admin'] ?? null;
        $app = $state['app'] ?? null;
        if (!is_array($database) || !is_array($admin) || !is_array($app)) {
            throw new RuntimeException('Installer state is incomplete.');
        }

        $pdo = $this->validateDatabaseConnection($database);
        $driver = (string) $database['driver'];
        $this->migrations->applyPending($pdo, $driver);

        $users = new UserRepository($pdo);
        if ($users->findByUsername((string) $admin['username']) !== null) {
            throw new RuntimeException('Administrator username already exists.');
        }

        $password = (string) $admin['password'];
        if (strlen($password) < 12) {
            throw new RuntimeException('Administrator password must be at least 12 characters.');
        }

        $user = $users->create(
            (string) $admin['username'],
            (string) $admin['display_name'],
            $this->hasher->hash($password),
            Role::ADMIN,
            true
        );

        $settings = new SettingsRepository($pdo);
        $settings->set('app.locale', (string) ($app['locale'] ?? 'cs'));
        $settings->set('app.timezone', (string) ($app['timezone'] ?? 'UTC'));
        $settings->set('app.theme', (string) ($app['theme'] ?? 'light'));
        $settings->set('app.installed_at', Clock::nowUtcString());

        $config = $this->buildConfig($database, $app);
        $this->configWriter->writeAtomically($config);

        $this->ensureInstallDir();
        if (file_put_contents($this->lockPath(), Clock::nowUtcString() . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Unable to write installed.lock.');
        }
        @chmod($this->lockPath(), 0640);
        @unlink($this->tokenPath());
        @unlink($this->statePath());

        // Avoid leaving password in memory longer than needed.
        unset($password, $admin, $state);
        unset($user);
    }

    /**
     * Recover interrupted install: remove partial lock/state carefully when not fully installed.
     */
    public function recoverInterrupted(): void
    {
        if ($this->isInstalled()) {
            return;
        }
        if (is_file($this->concurrencyLockPath())) {
            @unlink($this->concurrencyLockPath());
        }
    }

    /**
     * @param array<string, mixed> $database
     * @param array<string, mixed> $app
     * @return array<string, mixed>
     */
    private function buildConfig(array $database, array $app): array
    {
        $example = require $this->root . '/config/config.example.php';
        if (!is_array($example)) {
            $example = [];
        }
        $url = (string) ($app['url'] ?? $example['app']['url'] ?? '');
        $https = str_starts_with(strtolower($url), 'https://');
        $example['app']['env'] = $https ? 'production' : 'local';
        $example['app']['debug'] = false;
        $example['app']['url'] = $url;
        $example['app']['locale'] = (string) ($app['locale'] ?? 'cs');
        $example['app']['timezone'] = (string) ($app['timezone'] ?? 'UTC');
        $example['app']['theme'] = (string) ($app['theme'] ?? 'light');
        $example['app']['version'] = '0.1.0-alpha.1';
        $example['database'] = $database;
        $example['security']['cookie_secure'] = $https;
        return $example;
    }
}
