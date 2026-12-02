<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Database\ConnectionFactory;

final class DatabaseConnectionTest extends TestCase
{
    private const CZECH_SAMPLE = 'Příliš žluťoučký kůň úpěl ďábelské ódy';

    #[Group('sqlite')]
    public function testSqliteCreateFromConfigSupportsCrudTransactionsAndForeignKeys(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'secdesk-db-' . uniqid('', true) . '.sqlite';
        $pdo = null;

        try {
            $pdo = (new ConnectionFactory())->createFromConfig([
                'database' => [
                    'driver' => 'sqlite',
                    'sqlite' => ['path' => $path],
                ],
            ]);

            $this->assertSqlitePragmas($pdo);
            $this->assertEngineParity($pdo, 'sqlite');
        } finally {
            $this->cleanupSqlite($pdo, $path);
            $pdo = null;
        }
    }

    #[Group('mariadb')]
    public function testMariadbCreateFromConfigSupportsCrudTransactionsAndForeignKeys(): void
    {
        $config = $this->mariadbConfigOrSkip();
        $pdo = (new ConnectionFactory())->createFromConfig($config);

        $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
        $parentTable = 'secdesk_smoke_parent_' . $suffix;
        $childTable = 'secdesk_smoke_child_' . $suffix;

        try {
            $this->assertEngineParity($pdo, 'mariadb', $parentTable, $childTable);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS `' . $childTable . '`');
            $pdo->exec('DROP TABLE IF EXISTS `' . $parentTable . '`');
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: class-string<\Throwable>}>
     */
    public static function invalidConfigProvider(): array
    {
        return [
            'missing database section' => [
                [],
                InvalidArgumentException::class,
            ],
            'missing driver' => [
                ['database' => []],
                InvalidArgumentException::class,
            ],
            'unsupported driver' => [
                ['database' => ['driver' => 'postgres']],
                InvalidArgumentException::class,
            ],
            'sqlite missing path' => [
                ['database' => ['driver' => 'sqlite', 'sqlite' => []]],
                InvalidArgumentException::class,
            ],
            'mariadb missing host' => [
                [
                    'database' => [
                        'driver' => 'mariadb',
                        'mariadb' => [
                            'database' => 'secdesk',
                            'username' => 'secdesk',
                            'password' => '',
                        ],
                    ],
                ],
                InvalidArgumentException::class,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param class-string<\Throwable> $expectedException
     */
    #[DataProvider('invalidConfigProvider')]
    public function testInvalidConfigurationIsRejected(array $config, string $expectedException): void
    {
        $this->expectException($expectedException);
        (new ConnectionFactory())->createFromConfig($config);
    }

    private function assertSqlitePragmas(PDO $pdo): void
    {
        $this->assertSame(1, (int) $this->pragmaValue($pdo, 'foreign_keys'));
        $this->assertSame('wal', strtolower((string) $this->pragmaValue($pdo, 'journal_mode')));
        $this->assertSame(5000, (int) $this->pragmaValue($pdo, 'busy_timeout'));
        $this->assertSame(2, (int) $this->pragmaValue($pdo, 'synchronous'));
    }

    private function assertEngineParity(
        PDO $pdo,
        string $engine,
        string $parentTable = 'smoke_parent',
        string $childTable = 'smoke_child'
    ): void {
        if ($engine === 'sqlite') {
            $pdo->exec(
                'CREATE TABLE ' . $parentTable . ' (
                    id INTEGER PRIMARY KEY,
                    label TEXT NOT NULL
                )'
            );
            $pdo->exec(
                'CREATE TABLE ' . $childTable . ' (
                    id INTEGER PRIMARY KEY,
                    parent_id INTEGER NOT NULL,
                    note TEXT NOT NULL,
                    FOREIGN KEY (parent_id) REFERENCES ' . $parentTable . '(id)
                )'
            );
        } else {
            $pdo->exec(
                'CREATE TABLE `' . $parentTable . '` (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    label VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $pdo->exec(
                'CREATE TABLE `' . $childTable . '` (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    parent_id INT UNSIGNED NOT NULL,
                    note VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                    CONSTRAINT fk_' . $childTable . '_parent
                        FOREIGN KEY (parent_id) REFERENCES `' . $parentTable . '` (id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }

        $insertParent = $pdo->prepare(
            'INSERT INTO ' . $this->quoteIdent($engine, $parentTable) . ' (label) VALUES (:label)'
        );
        $insertParent->execute(['label' => self::CZECH_SAMPLE]);
        $parentId = (int) $pdo->lastInsertId();
        $this->assertGreaterThan(0, $parentId);

        $insertChild = $pdo->prepare(
            'INSERT INTO ' . $this->quoteIdent($engine, $childTable)
            . ' (parent_id, note) VALUES (:parent_id, :note)'
        );
        $insertChild->execute([
            'parent_id' => $parentId,
            'note' => 'Počáteční poznámka',
        ]);
        $childId = (int) $pdo->lastInsertId();
        $this->assertGreaterThan(0, $childId);

        $select = $pdo->prepare(
            'SELECT p.label AS parent_label, c.note AS child_note
             FROM ' . $this->quoteIdent($engine, $parentTable) . ' p
             INNER JOIN ' . $this->quoteIdent($engine, $childTable) . ' c ON c.parent_id = p.id
             WHERE p.id = :id'
        );
        $select->execute(['id' => $parentId]);
        $row = $select->fetch();
        $this->assertIsArray($row);
        $this->assertSame(self::CZECH_SAMPLE, $row['parent_label']);
        $this->assertSame('Počáteční poznámka', $row['child_note']);

        $update = $pdo->prepare(
            'UPDATE ' . $this->quoteIdent($engine, $childTable)
            . ' SET note = :note WHERE id = :id'
        );
        $update->execute([
            'note' => 'Aktualizovaná poznámka — žluťoučký',
            'id' => $childId,
        ]);

        $selectNote = $pdo->prepare(
            'SELECT note FROM ' . $this->quoteIdent($engine, $childTable) . ' WHERE id = :id'
        );
        $selectNote->execute(['id' => $childId]);
        $this->assertSame('Aktualizovaná poznámka — žluťoučký', $selectNote->fetchColumn());

        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO ' . $this->quoteIdent($engine, $parentTable) . ' (label) VALUES (:label)'
        )->execute(['label' => 'rollback-marker']);
        $pdo->rollBack();

        $rollbackCheck = $pdo->prepare(
            'SELECT COUNT(*) FROM ' . $this->quoteIdent($engine, $parentTable)
            . ' WHERE label = :label'
        );
        $rollbackCheck->execute(['label' => 'rollback-marker']);
        $this->assertSame(0, (int) $rollbackCheck->fetchColumn());

        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO ' . $this->quoteIdent($engine, $parentTable) . ' (label) VALUES (:label)'
        )->execute(['label' => 'commit-marker']);
        $pdo->commit();

        $commitCheck = $pdo->prepare(
            'SELECT COUNT(*) FROM ' . $this->quoteIdent($engine, $parentTable)
            . ' WHERE label = :label'
        );
        $commitCheck->execute(['label' => 'commit-marker']);
        $this->assertSame(1, (int) $commitCheck->fetchColumn());

        $delete = $pdo->prepare(
            'DELETE FROM ' . $this->quoteIdent($engine, $parentTable) . ' WHERE label = :label'
        );
        $delete->execute(['label' => 'commit-marker']);
        $commitCheck->execute(['label' => 'commit-marker']);
        $this->assertSame(0, (int) $commitCheck->fetchColumn());

        $foreignKeyRejected = false;
        try {
            $insertChild->execute([
                'parent_id' => 999999,
                'note' => 'orphan',
            ]);
        } catch (PDOException) {
            $foreignKeyRejected = true;
        }
        $this->assertTrue(
            $foreignKeyRejected,
            'Expected foreign key enforcement to reject orphan insert.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mariadbConfigOrSkip(): array
    {
        $host = getenv('SECDESK_MARIADB_HOST');
        $database = getenv('SECDESK_MARIADB_DATABASE');
        $username = getenv('SECDESK_MARIADB_USER');

        $configured = is_string($host) && $host !== ''
            && is_string($database) && $database !== ''
            && is_string($username) && $username !== '';

        if (!$configured) {
            if ($this->isCiEnvironment()) {
                $this->fail(
                    'MariaDB must be configured in CI via SECDESK_MARIADB_HOST, '
                    . 'SECDESK_MARIADB_DATABASE and SECDESK_MARIADB_USER.'
                );
            }

            $this->markTestSkipped(
                'MariaDB smoke test skipped: set SECDESK_MARIADB_HOST/DATABASE/USER '
                . '(and optional PORT/PASSWORD).'
            );
        }

        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            if ($this->isCiEnvironment()) {
                $this->fail('pdo_mysql must be available in CI for MariaDB parity tests.');
            }

            $this->markTestSkipped('pdo_mysql extension is not available.');
        }

        $port = getenv('SECDESK_MARIADB_PORT');
        $password = getenv('SECDESK_MARIADB_PASSWORD');

        return [
            'database' => [
                'driver' => 'mariadb',
                'mariadb' => [
                    'host' => $host,
                    'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
                    'database' => $database,
                    'username' => $username,
                    'password' => $password === false ? '' : (string) $password,
                    'charset' => 'utf8mb4',
                ],
            ],
        ];
    }

    private function isCiEnvironment(): bool
    {
        return getenv('GITHUB_ACTIONS') === 'true'
            || getenv('CI') === 'true'
            || getenv('SECDESK_REQUIRE_MARIADB') === '1';
    }

    private function pragmaValue(PDO $pdo, string $pragma): mixed
    {
        $statement = $pdo->query('PRAGMA ' . $pragma);
        $this->assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private function quoteIdent(string $engine, string $identifier): string
    {
        return $engine === 'mariadb' ? '`' . $identifier . '`' : $identifier;
    }

    private function cleanupSqlite(?PDO $pdo, string $path): void
    {
        unset($pdo);
        gc_collect_cycles();

        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
