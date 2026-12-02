<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\TestCase;
use SecDesk\Tests\Support\DestructiveMariadb;

final class DestructiveMariadbGuardTest extends TestCase
{
    public function testProductionSecdeskNameIsRejectedBeforeAnySql(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked database name');
        DestructiveMariadb::assertDisposableDatabaseName('secdesk');
    }

    public function testPermissiveSubstringNamesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DestructiveMariadb::assertDisposableDatabaseName('my_secdesk_prod');
    }

    public function testDedicatedTestNameIsAccepted(): void
    {
        DestructiveMariadb::assertDisposableDatabaseName('secdesk_test');
        DestructiveMariadb::assertDisposableDatabaseName('secdesk_ci');
        DestructiveMariadb::assertDisposableDatabaseName('secdesk_test_1');
        $this->addToAssertionCount(1);
    }

    public function testProductionUsernameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DestructiveMariadb::assertNonProductionUsername('secdesk');
    }

    public function testOptInRequiredBeforeConnect(): void
    {
        $previousAllow = getenv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS');
        $previousHost = getenv('SECDESK_MARIADB_HOST');
        $previousDb = getenv('SECDESK_MARIADB_DATABASE');
        $previousUser = getenv('SECDESK_MARIADB_USER');

        putenv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS');
        putenv('SECDESK_MARIADB_HOST=127.0.0.1');
        putenv('SECDESK_MARIADB_DATABASE=secdesk_test');
        putenv('SECDESK_MARIADB_USER=secdesk_test');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS=1');
            DestructiveMariadb::requireConfig();
        } finally {
            $this->restoreEnv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS', $previousAllow);
            $this->restoreEnv('SECDESK_MARIADB_HOST', $previousHost);
            $this->restoreEnv('SECDESK_MARIADB_DATABASE', $previousDb);
            $this->restoreEnv('SECDESK_MARIADB_USER', $previousUser);
        }
    }

    public function testUnsafeConfigNeverReachesDropSql(): void
    {
        $previousAllow = getenv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS');
        $previousDb = getenv('SECDESK_MARIADB_DATABASE');
        $previousUser = getenv('SECDESK_MARIADB_USER');
        $previousHost = getenv('SECDESK_MARIADB_HOST');

        putenv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS=1');
        putenv('SECDESK_MARIADB_HOST=127.0.0.1');
        putenv('SECDESK_MARIADB_DATABASE=secdesk');
        putenv('SECDESK_MARIADB_USER=secdesk_test');

        try {
            $this->expectException(\InvalidArgumentException::class);
            DestructiveMariadb::resetFoundationTables();
        } finally {
            $this->restoreEnv('SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS', $previousAllow);
            $this->restoreEnv('SECDESK_MARIADB_DATABASE', $previousDb);
            $this->restoreEnv('SECDESK_MARIADB_USER', $previousUser);
            $this->restoreEnv('SECDESK_MARIADB_HOST', $previousHost);
        }
    }

    private function restoreEnv(string $name, mixed $value): void
    {
        if ($value === false || $value === null) {
            putenv($name);
            return;
        }
        putenv($name . '=' . (string) $value);
    }
}
