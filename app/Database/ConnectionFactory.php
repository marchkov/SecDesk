<?php

declare(strict_types=1);

namespace SecDesk\Database;

use InvalidArgumentException;
use PDO;
use PDOException;
use Pdo\Mysql;
use RuntimeException;

/**
 * Creates PDO connections for SQLite and MariaDB with shared secure defaults.
 *
 * PDO itself is mandatory. Individual PDO drivers are required only for the
 * selected database engine (sqlite → pdo_sqlite, mariadb → pdo_mysql).
 */
final class ConnectionFactory
{
    private const MARIADB_ALLOWED_KEYS = [
        'host',
        'port',
        'database',
        'username',
        'password',
        'charset',
        'ssl_ca',
        'ssl_cert',
        'ssl_key',
        'ssl_verify',
    ];

    /**
     * @param array<string, mixed> $config Full application config (expects database.*)
     */
    public function createFromConfig(array $config): PDO
    {
        $database = $config['database'] ?? null;
        if (!is_array($database)) {
            throw new InvalidArgumentException('Missing database configuration.');
        }

        $driver = $database['driver'] ?? null;
        if (!is_string($driver) || $driver === '') {
            throw new InvalidArgumentException('Database driver is not configured.');
        }

        return match ($driver) {
            'sqlite' => $this->createSqlite($this->requireSection($database, 'sqlite')),
            'mariadb' => $this->createMariadb($this->requireSection($database, 'mariadb')),
            default => throw new InvalidArgumentException(
                sprintf('Unsupported database driver "%s".', $driver)
            ),
        };
    }

    public function dialectFor(string $driver): DialectInterface
    {
        return match ($driver) {
            'sqlite' => new SqliteDialect(),
            'mariadb' => new MariadbDialect(),
            default => throw new InvalidArgumentException(
                sprintf('Unsupported database driver "%s".', $driver)
            ),
        };
    }

    /**
     * @param array<string, mixed> $sqlite
     */
    public function createSqlite(array $sqlite): PDO
    {
        $path = $sqlite['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new InvalidArgumentException('SQLite path is not configured.');
        }

        $this->assertPdoDriverAvailable('sqlite', 'pdo_sqlite');

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create SQLite directory "%s".', $directory));
        }

        try {
            $pdo = new PDO('sqlite:' . $path, null, null, $this->defaultOptions());
        } catch (PDOException $exception) {
            throw new RuntimeException('Unable to connect to SQLite.', 0, $exception);
        }

        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = FULL');

        return $pdo;
    }

    /**
     * @param array<string, mixed> $mariadb
     */
    public function createMariadb(array $mariadb): PDO
    {
        $this->assertMariadbKeysOnly($mariadb);

        $host = $this->requireString($mariadb, 'host');
        $this->assertValidHost($host);

        $port = isset($mariadb['port']) ? (int) $mariadb['port'] : 3306;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('MariaDB port must be between 1 and 65535.');
        }

        $database = $this->requireString($mariadb, 'database');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new InvalidArgumentException('MariaDB database name contains invalid characters.');
        }

        $username = $this->requireString($mariadb, 'username');
        $password = isset($mariadb['password']) && is_scalar($mariadb['password'])
            ? (string) $mariadb['password']
            : '';

        $charset = isset($mariadb['charset']) && is_string($mariadb['charset'])
            ? $mariadb['charset']
            : 'utf8mb4';
        if ($charset !== 'utf8mb4') {
            throw new InvalidArgumentException('MariaDB charset must be utf8mb4.');
        }

        $this->assertPdoDriverAvailable('mysql', 'pdo_mysql');

        $dsnHost = $this->dsnHost($host);
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $dsnHost,
            $port,
            $database
        );

        $remote = !$this->isLocalHost($host);
        $this->assertRemoteTlsConfigured($host, $mariadb);
        // array_replace keeps integer PDO attribute keys; array_merge would reindex them.
        $options = self::mergePdoOptions($this->defaultOptions(), $this->mariadbSslOptions($mariadb, $remote));

        try {
            $pdo = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $exception) {
            throw new RuntimeException('Unable to connect to MariaDB.', 0, $exception);
        }

        if ($remote) {
            $this->assertNegotiatedTls($pdo);
        }

        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        return $pdo;
    }

    /**
     * Merge PDO constructor options without reindexing integer attribute keys.
     *
     * @param array<int, mixed> $base
     * @param array<int, mixed> $overlay
     * @return array<int, mixed>
     */
    public static function mergePdoOptions(array $base, array $overlay): array
    {
        return array_replace($base, $overlay);
    }

    /**
     * @return array<int, mixed>
     */
    private function defaultOptions(): array
    {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
    }

    /**
     * @param array<string, mixed> $mariadb
     * @return array<int, mixed>
     */
    private function mariadbSslOptions(array $mariadb, bool $remote): array
    {
        $options = [];

        $sslCa = $mariadb['ssl_ca'] ?? null;
        if ($sslCa !== null && $sslCa !== '') {
            if (!is_string($sslCa)) {
                throw new InvalidArgumentException('MariaDB ssl_ca must be a string path.');
            }
            if (!is_file($sslCa)) {
                throw new InvalidArgumentException('MariaDB ssl_ca file does not exist.');
            }
            // Prefer Pdo\Mysql::* (PHP 8.4+); PDO::MYSQL_ATTR_* is deprecated in PHP 8.5.
            $options[Mysql::ATTR_SSL_CA] = $sslCa;
        }

        $sslCert = $mariadb['ssl_cert'] ?? null;
        if ($sslCert !== null && $sslCert !== '') {
            if (!is_string($sslCert)) {
                throw new InvalidArgumentException('MariaDB ssl_cert must be a string path.');
            }
            if (!is_file($sslCert)) {
                throw new InvalidArgumentException('MariaDB ssl_cert file does not exist.');
            }
            $options[Mysql::ATTR_SSL_CERT] = $sslCert;
        }

        $sslKey = $mariadb['ssl_key'] ?? null;
        if ($sslKey !== null && $sslKey !== '') {
            if (!is_string($sslKey)) {
                throw new InvalidArgumentException('MariaDB ssl_key must be a string path.');
            }
            if (!is_file($sslKey)) {
                throw new InvalidArgumentException('MariaDB ssl_key file does not exist.');
            }
            $options[Mysql::ATTR_SSL_KEY] = $sslKey;
        }

        if ($remote) {
            // Remote connections always verify the server certificate.
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        } elseif (array_key_exists('ssl_verify', $mariadb)) {
            $verify = $mariadb['ssl_verify'];
            if (!is_bool($verify)) {
                throw new InvalidArgumentException('MariaDB ssl_verify must be a boolean.');
            }
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = $verify;
        }

        return $options;
    }

    private function isLocalHost(string $host): bool
    {
        return in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true);
    }

    private function assertNegotiatedTls(PDO $pdo): void
    {
        $statement = $pdo->query("SHOW STATUS LIKE 'Ssl_cipher'");
        if ($statement === false) {
            throw new RuntimeException('Unable to verify MariaDB TLS negotiation.');
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $cipher = is_array($row) ? (string) ($row['Value'] ?? '') : '';
        if ($cipher === '') {
            throw new RuntimeException('MariaDB connection did not negotiate TLS (empty Ssl_cipher).');
        }
    }

    /**
     * @param array<string, mixed> $mariadb
     */
    private function assertMariadbKeysOnly(array $mariadb): void
    {
        foreach (array_keys($mariadb) as $key) {
            if (!in_array($key, self::MARIADB_ALLOWED_KEYS, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unexpected MariaDB configuration key "%s".',
                    $key
                ));
            }
        }
    }

    private function assertValidHost(string $host): void
    {
        if ($host === 'localhost') {
            return;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false) {
            return;
        }

        if (preg_match('/^(?=.{1,253}$)(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)*[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?$/', $host) === 1) {
            return;
        }

        throw new InvalidArgumentException('MariaDB host must be a valid hostname, IPv4, or IPv6 address.');
    }

    /**
     * @param array<string, mixed> $mariadb
     */
    private function assertRemoteTlsConfigured(string $host, array $mariadb): void
    {
        if ($this->isLocalHost($host)) {
            return;
        }
        $sslCa = $mariadb['ssl_ca'] ?? null;
        if (!is_string($sslCa) || $sslCa === '') {
            throw new InvalidArgumentException('Remote MariaDB connections require ssl_ca for verified TLS.');
        }
        if (!is_file($sslCa)) {
            throw new InvalidArgumentException('MariaDB ssl_ca file does not exist.');
        }
        $verify = $mariadb['ssl_verify'] ?? true;
        if ($verify !== true) {
            throw new InvalidArgumentException('Remote MariaDB connections require ssl_verify=true.');
        }
    }

    private function dsnHost(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '[' . $host . ']';
        }

        return $host;
    }

    private function assertPdoDriverAvailable(string $pdoDriver, string $extensionName): void
    {
        if (!in_array($pdoDriver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException(sprintf(
                'PDO driver "%s" is not available. Enable the %s extension for this database engine.',
                $pdoDriver,
                $extensionName
            ));
        }
    }

    /**
     * @param array<string, mixed> $database
     * @return array<string, mixed>
     */
    private function requireSection(array $database, string $section): array
    {
        $value = $database[$section] ?? null;
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('Missing database.%s configuration.', $section));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $section
     */
    private function requireString(array $section, string $key): string
    {
        $value = $section[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('Database setting "%s" is required.', $key));
        }

        return $value;
    }
}
