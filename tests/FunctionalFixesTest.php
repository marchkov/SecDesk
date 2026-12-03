<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\VulnerabilityReadRepository;
use SecDesk\Services\Import\ImportException;
use SecDesk\Services\Import\ImportLimits;
use SecDesk\Services\Import\NessusImportService;
use SecDesk\Support\AppTime;
use SecDesk\Tests\Support\FoundationHarness;

final class FunctionalFixesTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $this->harness = new FoundationHarness();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
        $_COOKIE = [];
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = '80';
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
        $_SESSION = [];
    }

    #[Group('sqlite')]
    public function testSqliteDatesLimitsStatusesAndPages(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $this->exercise($installed['pdo']);
    }

    #[Group('mariadb')]
    public function testMariadbDatesLimitsStatusesAndPages(): void
    {
        $installed = $this->harness->installMariadbOrNull('Boss', 'BossPassword123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for the functional fix tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->exercise($installed['pdo']);
    }

    private function exercise(PDO $pdo): void
    {
        $user = $pdo->query('SELECT id FROM users LIMIT 1');
        $this->assertInstanceOf(\PDOStatement::class, $user);
        $userId = (int) $user->fetchColumn();
        $service = new NessusImportService($this->harness->root(), $pdo, new ImportLimits());
        $detected = $this->upload($this->csv($this->metaRow(
            '192.0.2.10',
            'Scan Start Date : 2026/11/5 2:57 EST (UTC -05:00)'
        )), 'VLAN195.csv');
        $plain = $this->upload($this->csv($this->header() . $this->row('192.0.2.11', 'Low')), 'plain.csv');
        $token = $service->stage($userId, [$detected, $plain], '192.0.2.10');
        $loaded = $service->previewFor($userId, $token);
        $detectedId = (string) $loaded['files'][0]['id'];
        $plainId = (string) $loaded['files'][1]['id'];
        $this->assertSame('2026-11-05 07:57:00', $loaded['files'][0]['summary']['scan_started_at']);
        $accepted = $service->accept($userId, $token, [
            'retain_original' => '0',
            'timezone' => 'Europe/Prague',
            'shared_scan_date' => '2026-11-05',
            'shared_scan_clock' => '09:30',
            'scan_date' => [$detectedId => '2026-11-05'],
            'scan_clock' => [$detectedId => '08:57'],
        ], '192.0.2.10');
        $this->assertSame('completed', $accepted['status']);
        $this->assertSame('2026-11-05 07:57:00', $this->startedAt($pdo, 'VLAN195.csv'));
        $this->assertSame('2026-11-05 08:30:00', $this->startedAt($pdo, 'plain.csv'));

        $again = $service->stage($userId, [$detected], '192.0.2.10');
        $duplicate = $service->accept($userId, $again, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('skipped', $duplicate['status']);
        $mixed = $service->stage($userId, [
            $detected,
            $this->upload($this->csv($this->metaRow('192.0.2.12', 'Scan Start : 2026-12-01 00:00:00')), 'VLAN196.csv'),
        ], '192.0.2.10');
        $mixedResult = $service->accept($userId, $mixed, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('completed_with_skips', $mixedResult['status']);

        $retryUpload = $this->upload($this->csv($this->header() . $this->row('192.0.2.21', 'Medium')), 'retry.csv');
        $missing = $service->stage($userId, [$retryUpload], '192.0.2.10');
        $retry = $service->accept($userId, $missing, ['retain_original' => '0'], '192.0.2.10');
        $this->assertTrue($retry['retryable']);
        $missingFile = (string) $service->previewFor($userId, $missing)['files'][0]['id'];
        $retried = $service->accept($userId, $missing, [
            'retain_original' => '0',
            'timezone' => 'Europe/Prague',
            'scan_date' => [$missingFile => '2026-11-06'],
            'scan_clock' => [$missingFile => '10:00'],
            'network_label' => [$missingFile => 'VLAN197'],
        ], '192.0.2.10');
        $this->assertSame('completed', $retried['status']);

        $batch = [];
        for ($i = 1; $i <= 48; $i++) {
            $batch[] = $this->upload(
                $this->csv($this->metaRow('198.51.100.' . $i, 'Scan Start : 2026-08-01 00:00:00')),
                'batch-' . $i . '.csv'
            );
        }
        $batchToken = $service->stage($userId, $batch, '192.0.2.10', 48);
        $this->assertCount(48, $service->previewFor($userId, $batchToken)['files']);
        try {
            $service->stage($userId, [$plain], '192.0.2.10', 48);
            $this->fail('A declared count above the received uploads must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame('limit_files', $exception->errorCode);
            $this->assertStringContainsString('Selected 48 files. Maximum allowed:', $exception->getMessage());
        }

        $limited = new NessusImportService($this->harness->root(), $pdo, new ImportLimits(maxFiles: 10));
        try {
            $limited->stage($userId, array_slice($batch, 0, 11), '192.0.2.10');
            $this->fail('The configured file limit must reject the extra file.');
        } catch (ImportException $exception) {
            $this->assertStringContainsString('Selected 11 files. Maximum allowed: 10.', $exception->getMessage());
        }

        $pdo->exec('DELETE FROM audit_log');
        $insert = $pdo->prepare('INSERT INTO audit_log (action, created_at) VALUES (:action, :created_at)');
        for ($i = 1; $i <= 60; $i++) {
            $insert->execute(['action' => 'page-' . $i, 'created_at' => '2026-01-01 00:00:00']);
        }
        $audit = new AuditRepository($pdo);
        $page = $audit->page(['page' => 2, 'per_page' => 25]);
        $this->assertSame(60, $page['total']);
        $this->assertSame(26, $page['from']);
        $this->assertSame('page-35', $page['rows'][0]['action']);
        $this->assertSame(3, $audit->page(['page' => 99, 'per_page' => 25])['page']);
        $read = new VulnerabilityReadRepository($pdo);
        $networks = $read->networks(['per_page' => 25]);
        $again = $read->networks(['per_page' => 25, 'page' => 1]);
        $this->assertGreaterThan(0, $networks['total']);
        $this->assertSame(array_column($networks['rows'], 'id'), array_column($again['rows'], 'id'));
        $dashboard = $read->dashboard(['include_info' => '0']);
        $this->assertSame($dashboard['findings'], array_sum($dashboard['severities']));
        $this->assertGreaterThan(0, $dashboard['severities']['high']);
        $this->assertNotEmpty($dashboard['chart_networks']);

        $app = new Application($this->harness->root());
        $app->handle($this->request('GET', '/login'));
        $login = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => 'Boss',
            'password' => 'BossPassword123!',
        ]));
        $this->assertSame(302, $login->status());
        $import = $app->handle($this->request('GET', '/import'));
        $this->assertSame(200, $import->status());
        $this->assertStringContainsString('data-dropzone', $import->body());
        $this->assertStringContainsString('sticky-top', $import->body());
        $dashboardPage = $app->handle($this->request('GET', '/dashboard'));
        $this->assertStringContainsString('sd-donut', $dashboardPage->body());
        $list = $app->handle($this->request('GET', '/networks'));
        $this->assertStringContainsString('Řádků na stránku', $list->body());
        $saved = $app->handle($this->request('POST', '/admin/settings', [
            '_csrf' => (new Csrf())->token(),
            'locale' => 'cs',
            'theme' => 'dark',
            'timezone' => 'Not/AZone',
            'max_files' => '0',
            'max_file_bytes' => '33554432',
            'max_rows' => '200000',
            'max_hosts' => '20000',
            'preview_ttl_seconds' => '3600',
        ]));
        $this->assertSame(302, $saved->status());
        $setting = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'import.max_files'");
        $this->assertInstanceOf(\PDOStatement::class, $setting);
        $stored = $setting->fetchColumn();
        $this->assertNotSame('0', (string) $stored);
    }

    private function startedAt(PDO $pdo, string $filename): string
    {
        $statement = $pdo->prepare(
            'SELECT s.started_at FROM scans s
             JOIN import_files f ON f.id = s.import_file_id
             WHERE f.original_filename = :name
             ORDER BY s.id DESC LIMIT 1'
        );
        $statement->execute(['name' => $filename]);
        $value = $statement->fetchColumn();
        $this->assertIsString($value);
        $normalized = AppTime::normalizeUtc($value);
        $this->assertNotNull($normalized);

        return $normalized;
    }

    private function metaRow(string $host, string $start): string
    {
        return $this->header()
            . '19506,,,None,' . $host . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan name : Fixture' . "\n"
            . $start . "\"\n"
            . $this->row($host, 'High');
    }

    private function row(string $host, string $risk): string
    {
        return '11111,CVE-2024-0001,5.0,' . $risk . ',' . $host . ',tcp,443,Example,synopsis,description,solution,https://example.test,output' . "\n";
    }

    private function header(): string
    {
        return "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
    }

    private function csv(string $body): string
    {
        $path = $this->harness->root() . '/storage/tmp/fixture-' . bin2hex(random_bytes(4)) . '.csv';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }
        file_put_contents($path, $body);

        return $path;
    }

    /**
     * @return array{tmp_name:string,name:string,error:int,size:int}
     */
    private function upload(string $path, string $name): array
    {
        return [
            'tmp_name' => $path,
            'name' => $name,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($path),
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, array $body = []): Request
    {
        return new Request($method, $path, [], $body, [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_USER_AGENT' => 'phpunit',
            'REQUEST_METHOD' => $method,
            'HTTPS' => 'off',
            'SERVER_PORT' => '80',
        ], $_COOKIE);
    }
}
