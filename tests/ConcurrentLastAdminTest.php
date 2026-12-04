<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\DestructiveMariadb;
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
    public function testConcurrentProcessDemotionLeavesOneAdminSqlite(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $path = (string) $installed['config']['database']['sqlite']['path'];
        $this->assertConcurrentProcessDemotion($installed['pdo'], $path);
    }

    #[Group('mariadb')]
    public function testConcurrentProcessDemotionLeavesOneAdminMariadb(): void
    {
        $installed = $this->harness->installMariadbOrNull('Boss', 'BossPassword123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for concurrent last-admin tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        DestructiveMariadb::requireConfig();
        $this->assertConcurrentProcessDemotion($installed['pdo'], 'mariadb');
    }

    private function assertConcurrentProcessDemotion(\PDO $pdo, string $engineArg): void
    {
        $users = new UserRepository($pdo);
        $hasher = new PasswordHasher();
        $adminA = $users->findByUsername('Boss');
        $this->assertNotNull($adminA);
        $adminB = $users->create('BossTwo', 'Boss Two', $hasher->hash('BossPassword123!'), Role::ADMIN, true);
        $this->assertSame(2, $users->countActiveAdmins());

        $worker = __DIR__ . '/bin/demote-admin-worker.php';
        $php = PHP_BINARY;
        $cmdA = [
            $php,
            $worker,
            $engineArg,
            (string) $adminA['id'],
            'Boss',
            '0',
        ];
        $cmdB = [
            $php,
            $worker,
            $engineArg,
            (string) $adminB['id'],
            'Boss Two',
            '0',
        ];

        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $env = [];
        $forwarded = [
            'SECDESK_ALLOW_DESTRUCTIVE_DB_TESTS',
            'SECDESK_MARIADB_HOST',
            'SECDESK_MARIADB_PORT',
            'SECDESK_MARIADB_DATABASE',
            'SECDESK_MARIADB_USER',
            'SECDESK_MARIADB_PASSWORD',
            'SystemRoot',
            'PATH',
            'PATHEXT',
            'PHP_BINARY',
            'PHPRC',
        ];
        foreach ($forwarded as $key) {
            $value = getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }
        if (!isset($env['PATH']) && isset($_SERVER['PATH']) && is_string($_SERVER['PATH'])) {
            $env['PATH'] = $_SERVER['PATH'];
        }

        $cwd = dirname(__DIR__);
        $procA = proc_open($cmdA, $spec, $pipesA, $cwd, $env);
        $procB = proc_open($cmdB, $spec, $pipesB, $cwd, $env);
        $this->assertNotFalse($procA);
        $this->assertNotFalse($procB);

        fclose($pipesA[0]);
        fclose($pipesB[0]);
        $outA = stream_get_contents($pipesA[1]);
        $outB = stream_get_contents($pipesB[1]);
        fclose($pipesA[1]);
        fclose($pipesB[1]);
        fclose($pipesA[2]);
        fclose($pipesB[2]);
        $codeA = proc_close($procA);
        $codeB = proc_close($procB);

        $okCount = (int) ($codeA === 0) + (int) ($codeB === 0);
        $failCount = (int) ($codeA !== 0) + (int) ($codeB !== 0);
        $this->assertSame(1, $okCount, "Expected exactly one demotion to succeed. A={$outA} B={$outB}");
        $this->assertSame(1, $failCount, "Expected exactly one demotion to fail. A={$outA} B={$outB}");
        $this->assertSame(1, (new UserRepository($pdo))->countActiveAdmins());
    }
}
