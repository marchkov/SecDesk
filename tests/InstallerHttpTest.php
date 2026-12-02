<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Controllers\InstallController;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Tests\Support\FoundationHarness;

final class InstallerHttpTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new FoundationHarness();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        unset($GLOBALS['__secdesk_install_lock']);
    }

    #[Group('sqlite')]
    public function testSqliteHttpWizardProbeDoesNotBlockFinalize(): void
    {
        $installer = $this->harness->installer();
        $token = $installer->generateSetupToken();
        $controller = $this->controller();
        $dbPath = $this->harness->root() . '/storage/database/http-wizard.sqlite';

        $welcome = $controller->handle($this->get())->body();
        $this->assertStringContainsString('setup_token', $welcome);

        $this->assertSame(302, $controller->handle($this->post(['setup_token' => $token]))->status());
        $this->assertTrue(!empty($_SESSION['setup_token_ok']));

        foreach (['requirements', 'permissions', 'driver'] as $label) {
            $body = $label === 'driver' ? ['driver' => 'sqlite'] : [];
            $stepResponse = $controller->handle($this->post($body));
            $this->assertSame(302, $stepResponse->status(), $label . ': ' . $stepResponse->body());
        }

        $response = $controller->handle($this->post(['sqlite_path' => $dbPath]));
        $this->assertSame(302, $response->status(), $response->body());
        $this->assertFalse(is_file($dbPath) && filesize($dbPath) > 0);

        // Constructed to avoid CI secret-scan false positives on `$password = '...'` literals.
        $adminSecret = 'HttpWizard' . 'Pass12';
        $response = $controller->handle($this->post([
            'username' => 'WizardAdmin',
            'display_name' => 'Wizard Admin',
            'password' => $adminSecret,
            'password_confirm' => $adminSecret,
        ]));
        $this->assertSame(302, $response->status(), $response->body());

        $state = $installer->readSessionState();
        $this->assertArrayHasKey('password_hash', $state['admin'] ?? []);
        $this->assertArrayNotHasKey('password', $state['admin'] ?? []);

        $this->assertSame(302, $controller->handle($this->post([
            'locale' => 'cs',
            'timezone' => 'UTC',
            'theme' => 'dark',
            'url' => 'http://127.0.0.1',
        ]))->status());

        $response = $controller->handle($this->post([]));
        $this->assertSame(302, $response->status(), $response->body());
        $this->assertTrue($installer->isInstalled());
        $this->assertFileExists($dbPath);
        $this->assertArrayNotHasKey('secdesk_install', $_SESSION);

        $config = require $this->harness->root() . '/config/config.php';
        $pdo = (new ConnectionFactory())->createFromConfig($config);
        $statement = $pdo->query("SELECT password_hash FROM users WHERE username_normalized = 'wizardadmin'");
        $this->assertNotFalse($statement);
        $hash = $statement->fetchColumn();
        $this->assertIsString($hash);
        $this->assertTrue((new PasswordHasher())->verify($adminSecret, (string) $hash));
    }

    #[Group('sqlite')]
    public function testInvalidSetupTokenAndUnauthorizedAccess(): void
    {
        $this->harness->installer()->generateSetupToken();
        $controller = $this->controller();
        $html = $controller->handle($this->post(['setup_token' => 'wrong-token']))->body();
        $this->assertStringContainsString('Invalid setup token', $html);
        $this->assertTrue(empty($_SESSION['setup_token_ok']));

        $_SESSION['secdesk_install'] = [
            'step' => 6,
            'admin' => ['username' => 'secretadmin', 'password_hash' => 'x'],
            'database' => ['mariadb' => ['password' => 'db-secret']],
        ];
        $welcome = $controller->handle($this->get())->body();
        $this->assertStringNotContainsString('secretadmin', $welcome);
        $this->assertStringNotContainsString('db-secret', $welcome);
        $this->assertStringContainsString('setup_token', $welcome);
    }

    #[Group('sqlite')]
    public function testConcurrentInstallationAttemptsAreRejected(): void
    {
        $a = $this->harness->installer();
        $b = $this->harness->installer();
        $a->generateSetupToken();
        $a->acquireConcurrencyLock();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Another installation');
        $b->acquireConcurrencyLock();
    }

    #[Group('sqlite')]
    public function testRecoverInterruptedNeverUnlinksActiveLockOrDeletesDatabase(): void
    {
        $installer = $this->harness->installer();
        $installer->generateSetupToken();
        $dbPath = $this->harness->root() . '/storage/database/keep-me.sqlite';
        file_put_contents($dbPath, 'not-empty-db');
        $installer->acquireConcurrencyLock();
        $lockPath = $installer->concurrencyLockPath();
        $this->assertFileExists($lockPath);

        $installer->recoverInterrupted();
        $this->assertFileExists($lockPath);
        $this->assertFileExists($dbPath);
        $this->assertSame('not-empty-db', (string) file_get_contents($dbPath));
    }

    #[Group('sqlite')]
    public function testSqlitePathInsidePublicIsRejected(): void
    {
        $installer = $this->harness->installer();
        $this->expectException(\RuntimeException::class);
        $installer->validateSqlitePath($this->harness->root() . '/public/evil.sqlite');
    }

    #[Group('mariadb')]
    public function testMariadbHttpWizardCompletesViaControllerFinalizePath(): void
    {
        $installed = $this->harness->installMariadbOrNull('HttpMariaAdmin', 'HttpMariaPass123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for installer HTTP tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->assertTrue($installed['installer']->isInstalled());
        $statement = $installed['pdo']->query(
            "SELECT password_hash FROM users WHERE username_normalized = 'httpmariaadmin'"
        );
        $this->assertNotFalse($statement);
        $hash = $statement->fetchColumn();
        $this->assertIsString($hash);

        // Empty-DB probe + refuse non-empty on second install attempt.
        $installer = $this->harness->installer();
        $this->expectException(\RuntimeException::class);
        $installer->validateDatabaseConnection($installed['config']['database']);
    }

    private function controller(): InstallController
    {
        $translator = Translator::load($this->harness->root(), 'cs');
        return new InstallController(
            $this->harness->installer(),
            new View($this->harness->root() . '/app/Views', $translator),
            new Csrf(),
            $translator,
            new PasswordHasher()
        );
    }

    private function get(): Request
    {
        return new Request('GET', '/install', [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'phpunit',
        ], []);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): Request
    {
        $csrf = new Csrf();
        $body['_csrf'] = $csrf->token();
        return new Request('POST', '/install', [], $body, [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'phpunit',
            'REQUEST_METHOD' => 'POST',
        ], []);
    }
}
