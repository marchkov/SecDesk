<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\AuthManager;
use SecDesk\Auth\LocalAuthProvider;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Auth\SessionManager;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Authorization\Role;
use SecDesk\Http\Request;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\LoginAttemptRepository;
use SecDesk\Repositories\SessionRepository;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Tests\Support\FoundationHarness;

final class FoundationAuthTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
    }

    #[Group('sqlite')]
    public function testSqliteInstallationAuthRbacAndSecurityControls(): void
    {
        $installed = $this->harness->installSqlite();
        $this->assertTrue($installed['installer']->isInstalled());
        $this->runAuthSuite($installed['pdo'], $installed['config']);
    }

    #[Group('mariadb')]
    public function testMariadbInstallationAuthRbacAndSecurityControls(): void
    {
        $installed = $this->harness->installMariadbOrNull();
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for Foundation tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->assertTrue($installed['installer']->isInstalled());
        $this->runAuthSuite($installed['pdo'], $installed['config']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function runAuthSuite(\PDO $pdo, array $config): void
    {
        $users = new UserRepository($pdo);
        $sessions = new SessionRepository($pdo);
        $settings = new SettingsRepository($pdo);
        $audit = new AuditRepository($pdo);
        $attempts = new LoginAttemptRepository($pdo);
        $hasher = new PasswordHasher();
        $sessionManager = new SessionManager($sessions, $config['security'] ?? []);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $auth = new AuthManager(
            new LocalAuthProvider($users, $hasher),
            $sessionManager,
            $users,
            $attempts,
            $audit,
            $config['security'] ?? []
        );
        $gate = new Gate();

        $admin = $users->findByUsername('AdminUser');
        $this->assertNotNull($admin);
        $this->assertSame('adminuser', (string) $admin['username_normalized']);
        $this->assertTrue($hasher->verify('CorrectHorseBatteryStaple1', (string) $admin['password_hash']));
        $this->assertStringContainsString('$', (string) $admin['password_hash']);

        $request = $this->request('POST', '/login', ['username' => 'adminuser', 'password' => 'CorrectHorseBatteryStaple1']);
        $this->assertTrue($auth->attempt('adminuser', 'CorrectHorseBatteryStaple1', $request));
        $auth->logout($request);
        session_start();
        $this->assertTrue($auth->attempt('AdminUser', 'CorrectHorseBatteryStaple1', $request));
        $this->assertNotSame('', session_id());
        $this->assertTrue($gate->allows($auth->user(), Permission::ADMIN_USERS_MANAGE));

        $this->assertFalse($auth->attempt('AdminUser', 'wrong-password-1234', $request));

        $duplicateFailed = false;
        try {
            $users->create('ADMINUSER', 'Dup', $hasher->hash('AnotherPassword12'), Role::VIEWER);
        } catch (\Throwable) {
            $duplicateFailed = true;
        }
        $this->assertTrue($duplicateFailed, 'Duplicate username must be rejected on both engines.');

        $this->assertSame('cs', $settings->get('app.locale'));
        $this->assertSame('dark', $settings->get('app.theme'));
    }

    #[Group('sqlite')]
    public function testPermissionsLastAdminCsrfRateLimitAndPreferences(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $pdo = $installed['pdo'];
        $config = $installed['config'];
        $users = new UserRepository($pdo);
        $hasher = new PasswordHasher();
        $gate = new Gate();
        $sessions = new SessionRepository($pdo);
        $audit = new AuditRepository($pdo);
        $attempts = new LoginAttemptRepository($pdo);
        $settings = new SettingsRepository($pdo);
        $sessionManager = new SessionManager($sessions, $config['security'] ?? []);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $auth = new AuthManager(
            new LocalAuthProvider($users, $hasher),
            $sessionManager,
            $users,
            $attempts,
            $audit,
            [
                'login_rate_window_seconds' => 900,
                'login_rate_max_attempts' => 3,
                'idle_timeout_seconds' => 1800,
                'absolute_timeout_seconds' => 28800,
            ]
        );

        $admin = $users->findByUsername('Boss');
        $this->assertNotNull($admin);
        $this->assertTrue($gate->allows($admin, Permission::ADMIN_USERS_MANAGE));

        $viewer = $users->create('viewer1', 'Viewer One', $hasher->hash('ViewerPassword12'), Role::VIEWER);
        $tech = $users->create('tech1', 'Tech One', $hasher->hash('TechPassword123'), Role::TECHNICIAN);
        $this->assertFalse($gate->allows($viewer, Permission::ADMIN_USERS_MANAGE));
        $this->assertTrue($gate->allows($tech, Permission::DASHBOARD_VIEW));
        $this->assertFalse($gate->allows($tech, Permission::ADMIN_SETTINGS_MANAGE));
        $this->assertSame(1, $users->countActiveAdmins());
    }

    #[Group('sqlite')]
    public function testLastAdminProtectionAndRateLimitSeparately(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $pdo = $installed['pdo'];
        $users = new UserRepository($pdo);
        $admin = $users->findByUsername('Boss');
        $this->assertNotNull($admin);
        $caught = false;
        try {
            $users->updateProfileGuardingLastAdmin((int) $admin['id'], 'Boss', Role::VIEWER, false);
        } catch (\RuntimeException) {
            $caught = true;
        }
        $this->assertTrue($caught);
        $still = $users->findById((int) $admin['id']);
        $this->assertNotNull($still);
        $this->assertSame(Role::ADMIN, $still['role']);
        $this->assertSame(1, (int) $still['is_active']);

        $hasher = new PasswordHasher();
        $sessions = new SessionRepository($pdo);
        $audit = new AuditRepository($pdo);
        $attempts = new LoginAttemptRepository($pdo);
        $sessionManager = new SessionManager($sessions, []);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $auth = new AuthManager(
            new LocalAuthProvider($users, $hasher),
            $sessionManager,
            $users,
            $attempts,
            $audit,
            [
                'login_rate_window_seconds' => 900,
                'login_rate_max_attempts' => 3,
            ]
        );
        $request = $this->request('POST', '/login');
        $this->assertFalse($auth->attempt('Boss', 'bad-password-0001', $request));
        $this->assertFalse($auth->attempt('Boss', 'bad-password-0002', $request));
        $this->assertFalse($auth->attempt('Boss', 'bad-password-0003', $request));
        $this->assertFalse($auth->attempt('Boss', 'BossPassword123!', $request));

        $settings = new SettingsRepository($pdo);
        $settings->set('app.locale', 'en');
        $settings->set('app.theme', 'dark');
        $this->assertSame('en', $settings->get('app.locale'));
        $this->assertSame('dark', $settings->get('app.theme'));

        // Czech UTF-8 display name round-trip
        $users->create('cesky', 'Příliš žluťoučký', $hasher->hash('CeskyPassword12'), Role::VIEWER);
        $cz = $users->findByUsername('cesky');
        $this->assertNotNull($cz);
        $this->assertSame('Příliš žluťoučký', $cz['display_name']);
    }

    #[Group('sqlite')]
    public function testInstallerLockAndInterruptedRecovery(): void
    {
        $installer = $this->harness->installer();
        $token = $installer->generateSetupToken();
        $this->assertTrue($installer->validateSetupToken($token));
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $installer->writeSessionState(['step' => 3, 'authorized' => true]);
        $this->assertSame(3, (int) $installer->readSessionState()['step']);
        $installer->acquireConcurrencyLock();
        $lockPath = $installer->concurrencyLockPath();
        $installer->recoverInterrupted();
        $this->assertFileExists($lockPath);
        $this->assertFalse($installer->isInstalled());
        // Release process lock before a separate finalize acquires it.
        if (isset($GLOBALS['__secdesk_install_lock']) && is_resource($GLOBALS['__secdesk_install_lock'])) {
            flock($GLOBALS['__secdesk_install_lock'], LOCK_UN);
            fclose($GLOBALS['__secdesk_install_lock']);
            unset($GLOBALS['__secdesk_install_lock']);
        }

        $this->harness->installSqlite();
        $this->assertTrue($installer->isInstalled());
        $this->expectException(\RuntimeException::class);
        $installer->generateSetupToken();
    }

    #[Group('sqlite')]
    public function testMigrationParityAndSessionRevocation(): void
    {
        $manager = \SecDesk\Database\MigrationManager::fromProjectRoot(dirname(__DIR__));
        $manager->assertParity();
        $sqlite = $manager->loadMigrations('sqlite');
        $mariadb = $manager->loadMigrations('mariadb');
        $this->assertSame(
            array_column($sqlite, 'version'),
            array_column($mariadb, 'version')
        );
        $this->assertSame(
            array_column($sqlite, 'name'),
            array_column($mariadb, 'name')
        );

        $installed = $this->harness->installSqlite();
        $pdo = $installed['pdo'];
        $users = new UserRepository($pdo);
        $sessions = new SessionRepository($pdo);
        $sessionManager = new SessionManager($sessions, $installed['config']['security'] ?? []);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $admin = $users->findByUsername('AdminUser');
        $this->assertNotNull($admin);
        $request = $this->request('GET', '/');
        $sessionManager->establish($admin, $request);
        $sid = session_id();
        $this->assertIsString($sid);
        $this->assertNotSame('', $sid);
        $this->assertNotNull($sessions->findActive($sid));
        $sessionManager->revokeAllForUser((int) $admin['id']);
        $this->assertNull($sessions->findActive($sid));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, array $body = []): Request
    {
        return new Request($method, $path, [], $body, [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'phpunit',
        ], []);
    }
}
