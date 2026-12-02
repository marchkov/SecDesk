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
    public const SESSION_KEY = 'secdesk_install';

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
     * Session-bound installer state (authorized setup session only).
     *
     * @return array<string, mixed>
     */
    public function readSessionState(): array
    {
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        return is_array($state) ? $state : ['step' => 1, 'authorized' => false];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function writeSessionState(array $state): void
    {
        $_SESSION[self::SESSION_KEY] = $state;
    }

    public function clearSessionState(): void
    {
        unset($_SESSION[self::SESSION_KEY], $_SESSION['setup_token_ok']);
    }

    /**
     * Remove temporary DB credentials from session state after success/cancel.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public function scrubCredentials(array $state): array
    {
        if (isset($state['database']['mariadb']['password'])) {
            $state['database']['mariadb']['password'] = '';
        }
        unset($state['admin']['password'], $state['admin']['password_plain']);
        return $state;
    }

    public function acquireConcurrencyLock(): void
    {
        $this->ensureInstallDir();
        $path = $this->concurrencyLockPath();
        // Stable lock inode: create once, never unlink while a holder may exist.
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            throw new RuntimeException('Unable to open installer lock.');
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            throw new RuntimeException('Another installation process is already running.');
        }
        $GLOBALS['__secdesk_install_lock'] = $fh;
        ftruncate($fh, 0);
        fwrite($fh, (string) getmypid());
        fflush($fh);
    }

    /**
     * Safe interrupted-install recovery: never unlinks the flock file, never deletes databases.
     */
    public function recoverInterrupted(): void
    {
        if ($this->isInstalled()) {
            return;
        }

        // Remove incomplete atomic config write leftovers only.
        $tmpConfig = $this->root . '/config/config.php.tmp';
        if (is_file($tmpConfig)) {
            @unlink($tmpConfig);
        }

        // Orphan config.php without installed.lock is incomplete — refuse silent DB deletion.
        $configPath = $this->root . '/config/config.php';
        if (is_file($configPath) && !is_file($this->lockPath())) {
            // Leave config in place for operator inspection; surface via exception on finalize.
            return;
        }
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
     * Validate SQLite path: outside public document root, parent writable, no overwrite of non-empty DB.
     * Does not create the database file.
     */
    public function validateSqlitePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new RuntimeException('SQLite path is required.');
        }
        if (str_contains($path, "\0")) {
            throw new RuntimeException('Invalid SQLite path.');
        }

        $publicRoot = $this->normalizePath($this->root . '/public');
        $storageRoot = $this->normalizePath($this->root . '/storage');

        $parent = dirname($path);
        if (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
            throw new RuntimeException('Unable to create SQLite parent directory.');
        }
        if (!is_writable($parent)) {
            throw new RuntimeException('SQLite parent directory is not writable.');
        }

        if (is_link($path) || is_link($parent)) {
            throw new RuntimeException('SQLite database path must not be a symbolic link.');
        }

        $resolvedParent = realpath($parent);
        if ($resolvedParent === false) {
            throw new RuntimeException('Unable to resolve SQLite parent directory.');
        }
        $resolvedParent = $this->normalizePath($resolvedParent);
        $candidate = $this->normalizePath($resolvedParent . '/' . basename($path));

        if (is_file($candidate) && is_link($candidate)) {
            throw new RuntimeException('SQLite database path must not be a symbolic link.');
        }

        if (str_starts_with($candidate, $publicRoot . '/') || $candidate === $publicRoot) {
            throw new RuntimeException('SQLite database path must stay outside the public document root.');
        }
        if (!str_starts_with($candidate, $storageRoot . '/')) {
            throw new RuntimeException('SQLite database path must be under storage/.');
        }

        if (is_file($candidate) && filesize($candidate) > 0) {
            throw new RuntimeException('SQLite database file already exists and is not empty. Refusing overwrite.');
        }

        return $candidate;
    }

    public function assertSecureTransportForSecrets(bool $https, bool $allowInsecureLocal): void
    {
        if ($https) {
            return;
        }
        if ($allowInsecureLocal) {
            return;
        }
        throw new RuntimeException(
            'HTTPS is required to transmit setup credentials. Enable TLS or explicitly allow insecure local development.'
        );
    }

    /**
     * Probe database without creating a lasting SQLite target file.
     *
     * @param array<string, mixed> $databaseConfig
     */
    public function validateDatabaseConnection(array $databaseConfig): void
    {
        $driver = (string) ($databaseConfig['driver'] ?? '');
        if ($driver === 'sqlite') {
            $path = (string) ($databaseConfig['sqlite']['path'] ?? '');
            $this->validateSqlitePath($path);
            // Connectivity probe uses a temporary throwaway file, never the target path.
            $probe = $this->installDir() . '/.sqlite-probe-' . bin2hex(random_bytes(4));
            try {
                $pdo = $this->connections->createSqlite(['path' => $probe]);
                $pdo->query('SELECT 1');
            } finally {
                foreach ([$probe, $probe . '-wal', $probe . '-shm'] as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            }
            return;
        }

        if ($driver === 'mariadb') {
            /** @var array<string, mixed> $mariadb */
            $mariadb = $databaseConfig['mariadb'];
            $this->assertRemoteMariadbTls($mariadb);
            $pdoProbe = $this->connections->createMariadb($mariadb);
            $tables = $pdoProbe->query('SHOW TABLES');
            if ($tables !== false && $tables->fetch() !== false) {
                throw new RuntimeException('MariaDB database is not empty. Refusing overwrite.');
            }
            return;
        }

        throw new RuntimeException('Unsupported database driver.');
    }

    /**
     * @param array<string, mixed> $state
     */
    public function finalize(array $state, bool $allowInsecureInstall = false): void
    {
        $this->acquireConcurrencyLock();
        // Recheck under lock to avoid races with a concurrent installer.
        if ($this->isInstalled()) {
            throw new RuntimeException('Application is already installed.');
        }
        if (is_file($this->root . '/config/config.php') && !is_file($this->lockPath())) {
            throw new RuntimeException(
                'Incomplete previous installation detected (config.php without installed.lock). Resolve manually before retrying.'
            );
        }

        $database = $state['database'] ?? null;
        $admin = $state['admin'] ?? null;
        $app = $state['app'] ?? null;
        if (!is_array($database) || !is_array($admin) || !is_array($app)) {
            throw new RuntimeException('Installer state is incomplete.');
        }

        $driver = (string) ($database['driver'] ?? '');
        if ($driver === 'sqlite') {
            $path = $this->validateSqlitePath((string) ($database['sqlite']['path'] ?? ''));
            $database['sqlite']['path'] = $path;
        } else {
            $this->validateDatabaseConnection($database);
        }

        $passwordHash = (string) ($admin['password_hash'] ?? '');
        if ($passwordHash === '' && isset($admin['password'])) {
            // Backward-compatible for direct finalize() test helpers; prefer pre-hashed.
            $password = (string) $admin['password'];
            if (strlen($password) < 12) {
                throw new RuntimeException('Administrator password must be at least 12 characters.');
            }
            $passwordHash = $this->hasher->hash($password);
            unset($password, $admin['password']);
        }
        if ($passwordHash === '' || !str_starts_with($passwordHash, '$')) {
            throw new RuntimeException('Administrator password hash is missing.');
        }

        $username = UserRepository::assertValidUsername((string) ($admin['username'] ?? ''));
        $displayName = UserRepository::assertValidDisplayName((string) ($admin['display_name'] ?? ''));

        $pdo = $this->connections->createFromConfig(['database' => $database]);
        if ($driver === 'mariadb') {
            $tables = $pdo->query('SHOW TABLES');
            if ($tables !== false && $tables->fetch() !== false) {
                throw new RuntimeException('MariaDB database is not empty. Refusing overwrite.');
            }
        }

        $this->migrations->applyPending($pdo, $driver);

        $users = new UserRepository($pdo);
        if ($users->findByUsername($username) !== null) {
            throw new RuntimeException('Administrator username already exists.');
        }

        $users->create($username, $displayName, $passwordHash, Role::ADMIN, true);

        $settings = new SettingsRepository($pdo);
        $settings->set('app.locale', (string) ($app['locale'] ?? 'cs'));
        $settings->set('app.timezone', (string) ($app['timezone'] ?? 'UTC'));
        $settings->set('app.theme', (string) ($app['theme'] ?? 'dark'));
        $settings->set('app.installed_at', Clock::nowUtcString());

        $config = $this->buildConfig($database, $app, $allowInsecureInstall);
        $this->configWriter->writeAtomically($config);

        $this->ensureInstallDir();
        if (file_put_contents($this->lockPath(), Clock::nowUtcString() . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Unable to write installed.lock.');
        }
        @chmod($this->lockPath(), 0640);
        @unlink($this->tokenPath());

        $this->clearSessionState();
        unset($passwordHash, $admin, $state, $database);
    }

    /**
     * @param array<string, mixed> $database
     * @param array<string, mixed> $app
     * @return array<string, mixed>
     */
    private function buildConfig(array $database, array $app, bool $allowInsecureInstall = false): array
    {
        $example = require $this->root . '/config/config.example.php';
        if (!is_array($example)) {
            $example = [];
        }
        $url = (string) ($app['url'] ?? $example['app']['url'] ?? '');
        $urlIsHttps = str_starts_with(strtolower($url), 'https://');

        $example['app']['debug'] = false;
        $example['app']['url'] = $url;
        $example['app']['locale'] = (string) ($app['locale'] ?? 'cs');
        $example['app']['timezone'] = (string) ($app['timezone'] ?? 'UTC');
        $example['app']['theme'] = (string) ($app['theme'] ?? 'dark');
        $example['app']['version'] = '0.1.0-alpha.3';
        $example['database'] = $database;
        $example['security']['trusted_proxies'] = [];

        // Production HTTPS policy is never derived solely from the entered URL.
        // Empty or HTTP URLs must not silently disable cookie_secure / require_https.
        $example['security']['cookie_secure'] = true;
        $example['security']['require_https'] = true;
        $example['security']['allow_insecure_install'] = false;
        $example['app']['env'] = $urlIsHttps ? 'production' : 'local';

        if ($allowInsecureInstall) {
            // Explicit isolated local development only.
            $example['app']['env'] = 'local';
            $example['security']['allow_insecure_install'] = true;
            $example['security']['cookie_secure'] = false;
            $example['security']['require_https'] = false;
        }

        return $example;
    }

    /**
     * @param array<string, mixed> $mariadb
     */
    private function assertRemoteMariadbTls(array $mariadb): void
    {
        $host = strtolower((string) ($mariadb['host'] ?? ''));
        $local = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($local) {
            return;
        }
        $sslCa = $mariadb['ssl_ca'] ?? null;
        $verify = $mariadb['ssl_verify'] ?? true;
        if (!is_string($sslCa) || $sslCa === '') {
            throw new RuntimeException('Remote MariaDB requires ssl_ca for verified TLS.');
        }
        if ($verify !== true && $verify !== 1 && $verify !== '1') {
            throw new RuntimeException('Remote MariaDB requires ssl_verify enabled.');
        }
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return rtrim($path, '/');
    }
}
