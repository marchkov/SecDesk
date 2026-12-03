<?php

declare(strict_types=1);

namespace SecDesk\Tests\Support;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use SecDesk\Database\ConnectionFactory;

/**
 * Central gate for any test that may DROP/TRUNCATE MariaDB schema objects.
 *
 * Production names such as "secdesk" are rejected. Opt-in is mandatory.
 */
final class DestructiveMariadb
{
    /** Disposable DB names only: secdesk_test, secdesk_ci, secdesk_test_abc, secdesk_ci_1 */
    public const NAME_PATTERN = '/^secdesk_(test|ci)(_[a-z0-9]+)?$/';

    /** @var list<string> */
    public const FOUNDATION_TABLES = [
        'login_attempts',
        'audit_log',
        'user_sessions',
        'settings',
        'users',
        'schema_migrations',
        'observations',
        'findings',
        'vulnerability_references',
        'scan_hosts',
        'scans',
        'imported_file_digests',
        'import_preview_files',
        'import_previews',
        'import_files',
        'import_batches',
        'asset_address_networks',
        'asset_addresses',
        'asset_identities',
        'plugins',
        'assets',
        'networks',
        'update_runs',
        'update_checks',
    ];

    /**
     * @return array{
     *   host:string,
     *   port:int,
     *   database:string,
     *   username:string,
     *   password:string,
     *   charset:string
     * }
     */
    public static function requireConfig(): array
    {
        if (getenv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS') !== '1') {
            throw new RuntimeException(
                'Destructive MariaDB tests require SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS=1.'
            );
        }

        $host = getenv('SECDESK_MARIADB_HOST');
        $database = getenv('SECDESK_MARIADB_DATABASE');
        $username = getenv('SECDESK_MARIADB_USER');
        if (!is_string($host) || $host === '' || !is_string($database) || $database === '' || !is_string($username) || $username === '') {
            throw new RuntimeException('MariaDB destructive test DSN is incomplete.');
        }

        self::assertDisposableDatabaseName($database);
        self::assertNonProductionUsername($username);

        $port = getenv('SECDESK_MARIADB_PORT');
        $password = getenv('SECDESK_MARIADB_PASSWORD');

        return [
            'host' => $host,
            'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
            'database' => $database,
            'username' => $username,
            'password' => $password === false ? '' : (string) $password,
            'charset' => 'utf8mb4',
        ];
    }

    public static function assertDisposableDatabaseName(string $database): void
    {
        $blocked = ['secdesk', 'mysql', 'sys', 'performance_schema', 'information_schema', 'production', 'prod'];
        if (in_array(strtolower($database), $blocked, true)) {
            throw new InvalidArgumentException(
                'Refusing destructive tests against blocked database name "' . $database . '".'
            );
        }
        if (preg_match(self::NAME_PATTERN, $database) !== 1) {
            throw new InvalidArgumentException(
                'Refusing destructive tests: database name must match '
                . self::NAME_PATTERN . ' (got "' . $database . '").'
            );
        }
    }

    public static function assertNonProductionUsername(string $username): void
    {
        // Dedicated test credentials — reject bare production-style account names.
        if (preg_match('/^secdesk_(test|ci)(_[a-z0-9]+)?$/', $username) !== 1) {
            throw new InvalidArgumentException(
                'Refusing destructive tests: MariaDB username must be a dedicated test account '
                . '(secdesk_test / secdesk_ci), got "' . $username . '".'
            );
        }
    }

    public static function connect(): PDO
    {
        $config = self::requireConfig();
        return (new ConnectionFactory())->createMariadb($config);
    }

    /**
     * Drop only known Foundation tables after safety checks. Never DROP DATABASE.
     */
    public static function resetFoundationTables(?PDO $pdo = null): PDO
    {
        $pdo ??= self::connect();
        $config = self::requireConfig();

        $dbStmt = $pdo->query('SELECT DATABASE()');
        if ($dbStmt === false) {
            throw new RuntimeException('Unable to read current MariaDB database name.');
        }
        $dbName = $dbStmt->fetchColumn();
        if (!is_string($dbName) || $dbName !== $config['database']) {
            throw new RuntimeException('Connected database does not match configured disposable test database.');
        }

        self::assertNoForeignTables($pdo);

        foreach (self::FOUNDATION_TABLES as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
        }

        return $pdo;
    }

    /**
     * Fail closed if the disposable DB already contains unexpected tables
     * (likely a non-test schema reused by mistake).
     */
    public static function assertNoForeignTables(PDO $pdo): void
    {
        $statement = $pdo->query('SHOW TABLES');
        if ($statement === false) {
            throw new RuntimeException('Unable to list tables before destructive reset.');
        }
        $allowed = array_fill_keys(self::FOUNDATION_TABLES, true);
        while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            $table = (string) ($row[0] ?? '');
            if ($table === '') {
                continue;
            }
            if (!isset($allowed[$table])) {
                throw new RuntimeException(
                    'Refusing destructive reset: unexpected table "' . $table
                    . '" present in disposable database (possible non-test schema).'
                );
            }
        }
    }

    public static function isConfigured(): bool
    {
        $host = getenv('SECDESK_MARIADB_HOST');
        $database = getenv('SECDESK_MARIADB_DATABASE');
        $username = getenv('SECDESK_MARIADB_USER');
        return is_string($host) && $host !== ''
            && is_string($database) && $database !== ''
            && is_string($username) && $username !== '';
    }
}
