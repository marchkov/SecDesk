<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\FoundationHarness;

final class ConcurrentLastAdminTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
    }

    #[Group('sqlite')]
    public function testCrossConnectionDemotionLeavesOneAdminSqlite(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $path = (string) $installed['config']['database']['sqlite']['path'];
        $pdo1 = $installed['pdo'];
        $pdo2 = (new ConnectionFactory())->createSqlite(['path' => $path]);
        $this->assertCrossConnectionDemotion($pdo1, $pdo2);
    }

    #[Group('mariadb')]
    public function testCrossConnectionDemotionLeavesOneAdminMariadb(): void
    {
        $installed = $this->harness->installMariadbOrNull('Boss', 'BossPassword123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for concurrent last-admin tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $pdo2 = $this->secondMariadbConnectionFromEnv();
        $this->assertCrossConnectionDemotion($installed['pdo'], $pdo2);
    }

    private function assertCrossConnectionDemotion(\PDO $pdo1, \PDO $pdo2): void
    {
        $users1 = new UserRepository($pdo1);
        $hasher = new PasswordHasher();
        $adminA = $users1->findByUsername('Boss');
        $this->assertNotNull($adminA);
        $adminB = $users1->create('BossTwo', 'Boss Two', $hasher->hash('BossPassword123!'), Role::ADMIN, true);
        $this->assertSame(2, $users1->countActiveAdmins());

        $users2 = new UserRepository($pdo2);

        // Connection 1 demotes A under row/transaction lock.
        $users1->updateProfileGuardingLastAdmin((int) $adminA['id'], 'Boss', Role::VIEWER, true);
        $this->assertSame(1, $users1->countActiveAdmins());

        // Connection 2 racing to demote B must observe the locked/updated count and fail.
        $failed = false;
        try {
            $users2->updateProfileGuardingLastAdmin((int) $adminB['id'], 'Boss Two', Role::VIEWER, false);
        } catch (\RuntimeException $exception) {
            $failed = str_contains($exception->getMessage(), 'last active administrator');
        }
        $this->assertTrue($failed, 'Second demotion of the remaining administrator must fail.');
        $this->assertSame(1, $users1->countActiveAdmins());
    }

    private function secondMariadbConnectionFromEnv(): \PDO
    {
        $host = (string) getenv('SECDESK_MARIADB_HOST');
        $database = (string) getenv('SECDESK_MARIADB_DATABASE');
        $username = (string) getenv('SECDESK_MARIADB_USER');
        $port = getenv('SECDESK_MARIADB_PORT');
        $password = getenv('SECDESK_MARIADB_PASSWORD');
        return (new ConnectionFactory())->createMariadb([
            'host' => $host,
            'port' => is_string($port) && $port !== '' ? (int) $port : 3306,
            'database' => $database,
            'username' => $username,
            'password' => $password === false ? '' : (string) $password,
            'charset' => 'utf8mb4',
        ]);
    }
}
