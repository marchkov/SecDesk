<?php

declare(strict_types=1);

namespace SecDesk\Database;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Creates PDO connections for SQLite and MariaDB with shared secure defaults.
 */
final class ConnectionFactory
{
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

    /**
     * @param array<string, mixed> $sqlite
     */
    public function createSqlite(array $sqlite): PDO
    {
        $path = $sqlite['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new InvalidArgumentException('SQLite path is not configured.');
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Unable to create SQLite directory "%s".', $directory));
        }

        $pdo = new PDO('sqlite:' . $path, null, null, $this->defaultOptions());
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');

        return $pdo;
    }

    /**
     * @param array<string, mixed> $mariadb
     */
    public function createMariadb(array $mariadb): PDO
    {
        $host = $this->requireString($mariadb, 'host');
        $port = isset($mariadb['port']) ? (int) $mariadb['port'] : 3306;
        $database = $this->requireString($mariadb, 'database');
        $username = $this->requireString($mariadb, 'username');
        $password = isset($mariadb['password']) && is_scalar($mariadb['password'])
            ? (string) $mariadb['password']
            : '';
        $charset = isset($mariadb['charset']) && is_string($mariadb['charset'])
            ? $mariadb['charset']
            : 'utf8mb4';

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $database,
            $charset
        );

        try {
            return new PDO($dsn, $username, $password, $this->defaultOptions());
        } catch (PDOException $exception) {
            throw new RuntimeException('Unable to connect to MariaDB.', 0, $exception);
        }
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
