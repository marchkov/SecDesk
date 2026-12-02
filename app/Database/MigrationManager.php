<?php

declare(strict_types=1);

namespace SecDesk\Database;

use PDO;
use PDOException;
use RuntimeException;
use SecDesk\Support\Clock;

final class MigrationManager
{
    public function __construct(
        private readonly string $sqlitePath,
        private readonly string $mariadbPath,
    ) {
    }

    public static function fromProjectRoot(string $root): self
    {
        return new self(
            $root . '/database/sqlite/migrations',
            $root . '/database/mariadb/migrations',
        );
    }

    /**
     * @return list<array{version:int,name:string,checksum:string,sql:list<string>,path:string}>
     */
    public function loadMigrations(string $driver): array
    {
        $this->assertParity();
        $dir = $driver === 'sqlite' ? $this->sqlitePath : $this->mariadbPath;
        if (!is_dir($dir)) {
            throw new RuntimeException(sprintf('Migration directory missing: %s', $dir));
        }

        $files = glob($dir . '/*.php') ?: [];
        sort($files, SORT_STRING);
        $migrations = [];
        $seenVersions = [];
        foreach ($files as $file) {
            /** @var mixed $definition */
            $definition = require $file;
            if (!is_array($definition)) {
                throw new RuntimeException(sprintf('Invalid migration file: %s', $file));
            }
            $version = $definition['version'] ?? null;
            $name = $definition['name'] ?? null;
            $sql = $definition['sql'] ?? null;
            if (!is_int($version) || !is_string($name) || !is_array($sql) || $sql === []) {
                throw new RuntimeException(sprintf('Malformed migration: %s', $file));
            }
            if (isset($seenVersions[$version])) {
                throw new RuntimeException(sprintf('Duplicate migration version %d.', $version));
            }
            $seenVersions[$version] = true;
            /** @var list<string> $statements */
            $statements = array_values(array_map(static fn ($s): string => (string) $s, $sql));
            $migrations[] = [
                'version' => $version,
                'name' => $name,
                'checksum' => hash('sha256', (string) file_get_contents($file)),
                'sql' => $statements,
                'path' => $file,
            ];
        }

        usort(
            $migrations,
            static fn (array $a, array $b): int => $a['version'] <=> $b['version']
        );

        return $migrations;
    }

    public function assertParity(): void
    {
        $sqlite = $this->versionIndex($this->sqlitePath);
        $mariadb = $this->versionIndex($this->mariadbPath);
        if ($sqlite !== $mariadb) {
            throw new RuntimeException(
                'SQLite and MariaDB migration version/name registry are not equivalent.'
            );
        }
    }

    public function ensureMigrationsTable(PDO $pdo, DialectInterface $dialect): void
    {
        $pdo->exec($dialect->createMigrationsTableSql());
    }

    public function currentVersion(PDO $pdo): int
    {
        $statement = $pdo->query('SELECT COALESCE(MAX(version), 0) FROM schema_migrations');
        if ($statement === false) {
            throw new RuntimeException('Unable to read schema_migrations.');
        }
        return (int) $statement->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listApplied(PDO $pdo): array
    {
        $statement = $pdo->query(
            'SELECT version, name, checksum, applied_at FROM schema_migrations ORDER BY version ASC'
        );
        if ($statement === false) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();
        return $rows;
    }

    /**
     * Verify every applied migration against definitions: checksums, gaps, unknowns.
     *
     * @param list<array{version:int,name:string,checksum:string,sql:list<string>,path:string}> $defined
     */
    public function verifyApplied(PDO $pdo, array $defined): void
    {
        $applied = $this->listApplied($pdo);
        $byVersion = [];
        foreach ($defined as $migration) {
            $byVersion[$migration['version']] = $migration;
        }

        $previous = 0;
        foreach ($applied as $row) {
            $version = (int) $row['version'];
            if ($version !== $previous + 1) {
                throw new RuntimeException(sprintf(
                    'Applied migration gap detected between %d and %d.',
                    $previous,
                    $version
                ));
            }
            if (!isset($byVersion[$version])) {
                throw new RuntimeException(sprintf(
                    'Unknown applied migration version %d is not present in definitions.',
                    $version
                ));
            }
            if (!hash_equals($byVersion[$version]['checksum'], (string) $row['checksum'])) {
                throw new RuntimeException(sprintf(
                    'Migration %d checksum mismatch; refusing to continue.',
                    $version
                ));
            }
            $previous = $version;
        }
    }

    /**
     * @return list<int> Applied versions in this call
     */
    public function applyPending(PDO $pdo, string $driver): array
    {
        $dialect = $driver === 'sqlite' ? new SqliteDialect() : new MariadbDialect();
        $this->ensureMigrationsTable($pdo, $dialect);
        $defined = $this->loadMigrations($driver);
        $this->verifyApplied($pdo, $defined);

        $appliedVersions = [];
        $current = $this->currentVersion($pdo);

        foreach ($defined as $migration) {
            if ($migration['version'] <= $current) {
                continue;
            }
            if ($migration['version'] !== $current + 1) {
                throw new RuntimeException(sprintf(
                    'Non-contiguous migration version %d (current %d).',
                    $migration['version'],
                    $current
                ));
            }

            $this->applyOne($pdo, $driver, $migration);
            $appliedVersions[] = $migration['version'];
            $current = $migration['version'];
        }

        return $appliedVersions;
    }

    /**
     * @param array{version:int,name:string,checksum:string,sql:list<string>,path:string} $migration
     */
    private function applyOne(PDO $pdo, string $driver, array $migration): void
    {
        $existing = $pdo->prepare('SELECT checksum FROM schema_migrations WHERE version = :version');
        $existing->execute(['version' => $migration['version']]);
        $checksum = $existing->fetchColumn();
        if ($checksum !== false) {
            if (!hash_equals((string) $checksum, $migration['checksum'])) {
                throw new RuntimeException(sprintf(
                    'Migration %d checksum mismatch; refusing to continue.',
                    $migration['version']
                ));
            }
            return;
        }

        try {
            if ($driver === 'sqlite') {
                $pdo->beginTransaction();
                foreach ($migration['sql'] as $statement) {
                    $pdo->exec($statement);
                }
                $this->recordApplied($pdo, $migration);
                $pdo->commit();
                return;
            }

            // MariaDB DDL often auto-commits; apply carefully and record only on full success.
            $executed = 0;
            try {
                foreach ($migration['sql'] as $statement) {
                    $pdo->exec($statement);
                    $executed++;
                }
                $this->recordApplied($pdo, $migration);
            } catch (PDOException $exception) {
                throw new RuntimeException(sprintf(
                    'MariaDB migration %d failed after %d statement(s). Manual repair may be required before retry.',
                    $migration['version'],
                    $executed
                ), 0, $exception);
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new RuntimeException(sprintf(
                'Migration %d (%s) failed and was not recorded as applied.',
                $migration['version'],
                $migration['name']
            ), 0, $exception);
        }
    }

    /**
     * @param array{version:int,name:string,checksum:string,sql:list<string>,path:string} $migration
     */
    private function recordApplied(PDO $pdo, array $migration): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO schema_migrations (version, name, checksum, applied_at)
             VALUES (:version, :name, :checksum, :applied_at)'
        );
        $statement->execute([
            'version' => $migration['version'],
            'name' => $migration['name'],
            'checksum' => $migration['checksum'],
            'applied_at' => Clock::nowUtcString(),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function versionIndex(string $dir): array
    {
        $files = glob($dir . '/*.php') ?: [];
        $index = [];
        foreach ($files as $file) {
            /** @var mixed $definition */
            $definition = require $file;
            if (!is_array($definition) || !isset($definition['version'], $definition['name'])) {
                throw new RuntimeException(sprintf('Invalid migration registry entry: %s', $file));
            }
            $version = (int) $definition['version'];
            if (isset($index[$version])) {
                throw new RuntimeException(sprintf('Duplicate migration version %d in %s.', $version, $dir));
            }
            $index[$version] = (string) $definition['name'];
        }
        ksort($index);
        return $index;
    }
}
