<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Application;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Authorization\Role;
use SecDesk\Http\Request;
use SecDesk\Repositories\UserRepository;
use SecDesk\Services\Import\ImportLimits;
use SecDesk\Services\Import\NessusImportService;
use SecDesk\Tests\Support\FoundationHarness;

final class NessusImportTest extends TestCase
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
    public function testSqliteImportIdentityHistoryAndUi(): void
    {
        $installed = $this->harness->installSqlite('Boss', 'BossPassword123!');
        $this->exercise($installed['pdo']);
    }

    #[Group('mariadb')]
    public function testMariadbImportIdentityHistoryAndUi(): void
    {
        $installed = $this->harness->installMariadbOrNull('Boss', 'BossPassword123!');
        if ($installed === null) {
            if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                $this->fail('MariaDB must be configured in CI for Nessus import tests.');
            }
            $this->markTestSkipped('MariaDB not configured.');
        }
        $this->exercise($installed['pdo']);
    }

    private function exercise(PDO $pdo): void
    {
        $userId = (int) $this->column($pdo, 'SELECT id FROM users LIMIT 1');
        $service = new NessusImportService($this->harness->root(), $pdo, new ImportLimits());

        $vlanA = $this->csv('scan-VLAN195_export.csv', $this->rows('192.0.2.10', 'High', '5.0', '2026-02-01 10:00:00', 'Example <script>'));
        $preview = $service->stage($userId, [$this->upload($vlanA, 'scan-VLAN195_export.csv')], '192.0.2.10');
        $this->assertSame(0, $this->tableCount($pdo, 'findings'));
        $loaded = $service->previewFor($userId, $preview);
        $this->assertNotSame($userId + 1, (int) $loaded['preview']['user_id']);
        $result = $service->accept($userId, $preview, ['retain_original' => '1'], '192.0.2.10');
        $detail = json_encode($result, JSON_UNESCAPED_UNICODE);
        $this->assertSame('completed', $result['status'], is_string($detail) ? $detail : 'import failed');
        $this->assertSame(1, $this->tableCount($pdo, 'assets'));
        $this->assertSame(1, $this->tableCount($pdo, 'networks'));
        $this->assertSame('VLAN195', (string) $this->column($pdo, 'SELECT label FROM networks'));
        $cidr = $this->column($pdo, 'SELECT cidr FROM networks');
        $this->assertTrue($cidr === false || $cidr === null || $cidr === '');
        $retained = glob($this->harness->root() . '/storage/imports/*.csv');
        $this->assertIsArray($retained);
        $this->assertCount(1, $retained);
        $this->assertMatchesRegularExpression('/[a-f0-9]{32}\.csv$/', basename($retained[0]));

        $again = $this->csv('vlan-195-extra.csv', $this->rows('192.0.2.10', 'High', '', '2026-03-01 10:00:00', 'later'));
        $second = $service->stage($userId, [$this->upload($again, 'vlan-195-extra.csv')], '192.0.2.10');
        $service->accept($userId, $second, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame(1, $this->tableCount($pdo, 'assets'), 'Repeated IP-only scan in the same VLAN must reuse the asset');
        $this->assertSame(1, $this->tableCount($pdo, 'networks'));
        $this->assertSame('high', (string) $this->column($pdo, 'SELECT current_severity FROM findings'));

        $older = $this->csv('older.csv', $this->rows('192.0.2.10', 'Low', '', '2026-01-01 08:00:00', 'older'));
        $olderToken = $service->stage($userId, [$this->upload($older, 'older.csv')], '192.0.2.10');
        $service->accept($userId, $olderToken, [
            'retain_original' => '0',
            'network_label' => [$this->onlyFileId($pdo, $olderToken) => 'VLAN195'],
        ], '192.0.2.10');
        $finding = $this->row($pdo, 'SELECT current_severity, first_seen, last_seen FROM findings');
        $this->assertIsArray($finding);
        $this->assertSame('high', $finding['current_severity']);
        $this->assertStringStartsWith('2026-01-01', (string) $finding['first_seen']);
        $this->assertStringStartsWith('2026-03-01', (string) $finding['last_seen']);
        $this->assertSame(3, $this->tableCount($pdo, 'observations'));

        $otherVlan = $this->csv('VLAN197.csv', $this->rows('192.0.2.10', 'Medium', '', '2026-02-02 10:00:00', 'other'));
        $otherToken = $service->stage($userId, [$this->upload($otherVlan, 'VLAN197.csv')], '192.0.2.10');
        $service->accept($userId, $otherToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame(2, $this->tableCount($pdo, 'assets'), 'The same IP in another VLAN is not a global identity');
        $this->assertSame(2, $this->tableCount($pdo, 'networks'));

        $moved = $this->csv('moved.csv', $this->hostnameRows('host-a.example.test', '192.0.2.20', 'Low', '2026-04-01 10:00:00'));
        $movedToken = $service->stage($userId, [$this->upload($moved, 'moved.csv')], '192.0.2.10');
        $service->accept($userId, $movedToken, ['retain_original' => '0', 'network_label' => [$this->onlyFileId($pdo, $movedToken) => 'VLAN195']], '192.0.2.10');
        $this->assertSame(1, (int) $this->column($pdo, "SELECT COUNT(*) FROM assets WHERE hostname_key = 'host-a.example.test'"));

        $changed = $this->csv('changed-address.csv', $this->hostnameRows('host-a.example.test', '192.0.2.21', 'Low', '2026-04-03 10:00:00'));
        $changedToken = $service->stage($userId, [$this->upload($changed, 'changed-address.csv')], '192.0.2.10');
        $service->accept($userId, $changedToken, [
            'retain_original' => '0',
            'network_label' => [$this->onlyFileId($pdo, $changedToken) => 'VLAN195'],
        ], '192.0.2.10');
        $hostA = (int) $this->column($pdo, "SELECT id FROM assets WHERE hostname_key = 'host-a.example.test'");
        $this->assertSame(2, (int) $this->column($pdo, 'SELECT COUNT(*) FROM asset_addresses WHERE asset_id = ' . $hostA));

        $renamed = $this->csv('renamed.csv', $this->hostnameRows('host-b.example.test', '192.0.2.20', 'High', '2026-04-02 10:00:00'));
        $renamedToken = $service->stage($userId, [$this->upload($renamed, 'renamed.csv')], '192.0.2.10');
        $renamedFile = $this->onlyFileId($pdo, $renamedToken);
        $blocked = $service->accept($userId, $renamedToken, [
            'retain_original' => '0',
            'network_label' => [$renamedFile => 'VLAN195'],
        ], '192.0.2.10');
        $this->assertSame('failed', $blocked['status']);
        $this->assertSame(0, (int) $this->column($pdo, "SELECT COUNT(*) FROM assets WHERE hostname_key = 'host-b.example.test'"));

        $splitToken = $service->stage($userId, [$this->upload($renamed, 'VLAN195-renamed.csv')], '192.0.2.10');
        $splitFile = $this->onlyFileId($pdo, $splitToken);
        $splitPreview = $service->previewFor($userId, $splitToken);
        $conflictKey = (string) ($splitPreview['files'][0]['summary']['conflicts'][0]['key'] ?? '');
        $this->assertNotSame('', $conflictKey);
        $beforeAmbiguous = $this->tableCount($pdo, 'assets');
        $service->accept($userId, $splitToken, [
            'retain_original' => '0',
            'network_label' => [$splitFile => 'VLAN195'],
            'resolution' => [$splitFile => [$conflictKey => 'new']],
        ], '192.0.2.10');
        $this->assertSame($beforeAmbiguous + 1, $this->tableCount($pdo, 'assets'));
        $ambiguous = $this->csv('ambiguous.csv', $this->rows('192.0.2.20', 'High', '', '2026-04-04 10:00:00', 'ambiguous'));
        $ambiguousToken = $service->stage($userId, [$this->upload($ambiguous, 'VLAN195.csv')], '192.0.2.10');
        $ambiguousResult = $service->accept($userId, $ambiguousToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('failed', $ambiguousResult['status']);
        $this->assertSame($beforeAmbiguous + 1, $this->tableCount($pdo, 'assets'));

        $duplicate = $service->stage($userId, [$this->upload($vlanA, 'scan-VLAN195_export.csv')], '192.0.2.10');
        $dup = $service->accept($userId, $duplicate, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('duplicate', $dup['files'][0]['status']);
        $this->assertSame('skipped', $dup['status']);

        $mixed = $service->stage($userId, [
            $this->upload($this->csv('ok.csv', $this->rows('192.0.2.30', 'Low', '', '2026-05-01 10:00:00', 'ok')), 'ok.csv'),
            $this->upload(
                $this->csv('conflict.csv', $this->hostnameRows('host-c.example.test', '192.0.2.20', 'High', '2026-04-05 10:00:00')),
                'VLAN195-conflict.csv'
            ),
        ], '192.0.2.10');
        $partial = $service->accept($userId, $mixed, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('partial', $partial['status']);
        $this->assertSame(1, (int) $this->column($pdo, "SELECT COUNT(*) FROM assets WHERE display_name = '192.0.2.30'"));
        $this->assertSame(0, (int) $this->column($pdo, "SELECT COUNT(*) FROM assets WHERE hostname_key = 'host-c.example.test'"));

        $noTime = $this->temp($this->header() . "22222,, ,High,192.0.2.40,tcp,22,No time,s,d,sol,https://example.test,out\n");
        $noTimeToken = $service->stage($userId, [$this->upload($noTime, 'notime.csv')], '192.0.2.10');
        $noTimeFile = $this->onlyFileId($pdo, $noTimeToken);
        $rejected = $service->accept($userId, $noTimeToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('failed', $rejected['status']);
        $this->assertTrue($rejected['retryable']);
        $service->previewFor($userId, $noTimeToken);
        $confirmedToken = $service->stage($userId, [$this->upload($noTime, 'notime.csv')], '192.0.2.10');
        $confirmedFile = $this->onlyFileId($pdo, $confirmedToken);
        $confirmed = $service->accept($userId, $confirmedToken, [
            'retain_original' => '0',
            'scan_started_at' => [$confirmedFile => '2026-06-01 00:00:00'],
            'confirm_missing_time' => [$confirmedFile => '1'],
            'network_label' => [$confirmedFile => 'VLAN199'],
        ], '192.0.2.10');
        $this->assertSame('completed', $confirmed['status']);
        $this->assertNotSame($noTimeFile, $confirmedFile);

        $meta = "19506,,,None,192.0.2.50,tcp,0,Nessus Scan Information,s,d,sol,,\"Scan name : Quoted scan\nScan Start : 2026-07-01 01:02:03\"\n";
        $multiPath = $this->temp($this->header() . $meta . "33333,CVE-2024-1000,,High,192.0.2.50,tcp,80,Quoted,syn,desc,sol,https://example.test,\"line one,\nline two\"\n");
        $multiToken = $service->stage($userId, [$this->upload($multiPath, 'VLAN199_scan.csv')], '192.0.2.10');
        $service->accept($userId, $multiToken, ['retain_original' => '0'], '192.0.2.10');
        $output = (string) $this->column(
            $pdo,
            "SELECT plugin_output FROM observations WHERE reported_address = '192.0.2.50' AND plugin_output IS NOT NULL ORDER BY id DESC LIMIT 1"
        );
        $this->assertStringContainsString('line one,', $output);
        $this->assertStringContainsString('line two', $output);
        $this->assertSame(1, (int) $this->column($pdo, "SELECT COUNT(*) FROM networks WHERE label_key = 'vlan199'"));
        $score = $this->column(
            $pdo,
            "SELECT cvss_score FROM observations WHERE reported_address = '192.0.2.10' AND cvss_score IS NOT NULL LIMIT 1"
        );
        $this->assertSame('5.0', (string) $score);
        $version = $this->column($pdo, "SELECT cvss_version FROM observations WHERE cvss_score = '5.0' LIMIT 1");
        $this->assertSame('2.0', (string) $version);
        $this->assertSame(0, (int) $this->column($pdo, "SELECT COUNT(*) FROM plugins WHERE plugin_id = '19506'"));

        $this->assertUi($pdo);
    }

    private function assertUi(PDO $pdo): void
    {
        $app = new Application($this->harness->root());
        $users = new UserRepository($pdo);
        $hasher = new PasswordHasher();
        $users->create('viewer1', 'Viewer', $hasher->hash('ViewerPassword12'), Role::VIEWER);
        $users->create('tech1', 'Tech', $hasher->hash('TechPassword123'), Role::TECHNICIAN);
        $this->login($app, 'viewer1', 'ViewerPassword12');
        $this->assertSame(403, $app->handle($this->request('GET', '/import'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/vulnerabilities'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/networks'))->status());
        $page = $app->handle($this->request('GET', '/vulnerabilities'));
        $this->assertStringContainsString('&lt;script&gt;', $page->body());
        $this->assertStringNotContainsString('<script>', $page->body());
        $dash = $app->handle($this->request('GET', '/dashboard'));
        $this->assertStringContainsString('Kritická', $dash->body());
        $this->logout($app);
        $this->login($app, 'tech1', 'TechPassword123');
        $this->assertSame(400, $app->handle($this->request('POST', '/import', []))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/import'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/hosts'))->status());
        $this->assertSame(200, $app->handle($this->request('GET', '/scans'))->status());
    }

    private function login(Application $app, string $user, string $password): void
    {
        $app->handle($this->request('GET', '/login'));
        $response = $app->handle($this->request('POST', '/login', [
            '_csrf' => (new Csrf())->token(),
            'username' => $user,
            'password' => $password,
        ]));
        $this->assertSame(302, $response->status(), $response->body());
    }

    private function logout(Application $app): void
    {
        $app->handle($this->request('POST', '/logout', ['_csrf' => (new Csrf())->token()]));
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = [];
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

    private function header(): string
    {
        return "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
    }

    private function rows(string $host, string $risk, string $score, string $started, string $name): string
    {
        $meta = '19506,,,None,' . $host . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan name : Fixture' . "\n" . 'Scan Start : ' . $started . "\"\n";
        $row = '11111,CVE-2024-0001,' . $score . ',' . $risk . ',' . $host . ',tcp,443,' . $name . ',synopsis,description,solution,https://example.test,output\n';
        return $this->header() . $meta . $row;
    }

    private function hostnameRows(string $hostname, string $address, string $risk, string $started): string
    {
        $header = "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,IP Address,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
        $meta = '19506,,,None,' . $hostname . ',' . $address . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan Start : ' . $started . "\"\n";
        $row = '11111,CVE-2024-0002,,' . $risk . ',' . $hostname . ',' . $address . ',tcp,443,Moved,synopsis,description,solution,https://example.test,output\n';
        return $header . $meta . $row;
    }

    private function csv(string $name, string $body): string
    {
        unset($name);
        return $this->temp($body);
    }

    private function temp(string $body): string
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

    private function tableCount(PDO $pdo, string $table): int
    {
        if (!in_array($table, ['findings', 'assets', 'networks', 'observations'], true)) {
            $this->fail('Unexpected table');
        }
        return (int) $this->column($pdo, 'SELECT COUNT(*) FROM ' . $table);
    }

    private function column(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $this->fail('Query failed.');
        }
        return $statement->fetchColumn();
    }

    private function row(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $this->fail('Query failed.');
        }
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function onlyFileId(PDO $pdo, string $token): string
    {
        $statement = $pdo->prepare(
            'SELECT f.id FROM import_preview_files f
             JOIN import_previews p ON p.id = f.preview_id
             WHERE p.token = :token'
        );
        $statement->execute(['token' => $token]);
        return (string) $statement->fetchColumn();
    }
}
