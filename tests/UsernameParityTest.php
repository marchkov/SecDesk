<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\FoundationHarness;

final class UsernameParityTest extends TestCase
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
    public function testCaseAndDiacriticsParitySqlite(): void
    {
        $installed = $this->harness->installSqlite();
        $this->assertParity($installed['pdo']);
    }

    #[Group('mariadb')]
    public function testCaseAndDiacriticsParityMariadb(): void
    {
        $installed = $this->harness->installMariadbOrNull();
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for username parity tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->assertParity($installed['pdo']);
    }

    private function assertParity(\PDO $pdo): void
    {
        $users = new UserRepository($pdo);
        $hasher = new PasswordHasher();
        $secret = 'ParitySecret12';

        $users->create('Novak', 'Plain', $hasher->hash($secret), Role::VIEWER);
        $users->create('Novák', 'Accent', $hasher->hash($secret), Role::VIEWER);

        $plain = $users->findByUsername('novak');
        $accent = $users->findByUsername('NOVÁK');
        $this->assertNotNull($plain);
        $this->assertNotNull($accent);
        $this->assertNotSame((string) $plain['id'], (string) $accent['id']);

        $duplicate = false;
        try {
            $users->create('novak', 'Dup', $hasher->hash($secret), Role::VIEWER);
        } catch (\Throwable) {
            $duplicate = true;
        }
        $this->assertTrue($duplicate, 'Case-insensitive duplicate must be rejected on both engines.');

        $this->assertSame('novák', UserRepository::normalizeUsername('NOVÁK'));
        $this->assertSame('novak', UserRepository::normalizeUsername('Novak'));
        $this->assertNotSame(
            UserRepository::normalizeUsername('Novak'),
            UserRepository::normalizeUsername('Novák')
        );
    }
}
