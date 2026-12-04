<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Integrations\Nessus\NessusCsvParser;
use SecDesk\Integrations\Nessus\NessusHostIdentity;
use SecDesk\Integrations\Nessus\NessusScanTime;
use SecDesk\Repositories\VulnerabilityReadRepository;
use SecDesk\Services\Import\ImportException;
use SecDesk\Services\Import\ImportLimits;
use SecDesk\Services\Import\NessusImportService;
use SecDesk\Services\Import\UploadSelection;
use SecDesk\Support\SeverityChart;
use SecDesk\Tests\Support\FoundationHarness;

final class ImportRefinementsTest extends TestCase
{
    public function testPageSizeControlDoesNotUseAnInlineHandler(): void
    {
        $root = dirname(__DIR__);
        $pager = (string) file_get_contents($root . '/app/Views/partials/pagination.php');
        $script = (string) file_get_contents($root . '/public/assets/js/app.js');
        $this->assertStringNotContainsString('onchange', $pager);
        $this->assertStringContainsString('data-page-size', $pager);
        $this->assertStringContainsString("select[data-page-size]", $script);
        $this->assertStringNotContainsString('onchange=', $script);
    }

    public function testMixedSelectionKeepsCsvFilesAndLimitsThoseFiles(): void
    {
        $split = UploadSelection::partition([
            ['tmp_name' => 'a', 'name' => 'reports/a.csv', 'error' => 0, 'size' => 10],
            ['tmp_name' => 'b', 'name' => 'b.PDF', 'error' => 0, 'size' => 20],
            ['tmp_name' => 'c', 'name' => 'c.html', 'error' => 0, 'size' => 30],
        ]);
        $this->assertCount(1, $split['accepted']);
        $this->assertSame('a.csv', $split['accepted'][0]['name']);
        $this->assertCount(2, $split['skipped']);
        $this->assertSame(['pdf', 'html'], array_column($split['skipped'], 'extension'));
    }

    public function testPerHostTimesAreDerivedAndARealContradictionIsNot(): void
    {
        $derived = NessusScanTime::conclude([
            ['host_key' => 'a', 'values' => ['2026-07-02 03:00:00']],
            ['host_key' => 'b', 'values' => ['2026-07-02 01:00:00']],
        ], []);
        $this->assertSame('derived', $derived['status']);
        $this->assertSame('2026-07-02 01:00:00', $derived['utc']);
        $this->assertSame('2026-07-02 03:00:00', $derived['host_times']['a']);
        $conflict = NessusScanTime::conclude([
            ['host_key' => 'a', 'values' => ['2026-07-02 01:00:00', '2026-07-03 04:00:00']],
        ], []);
        $this->assertSame('conflict', $conflict['status']);
        $this->assertNull($conflict['utc']);
        $this->assertSame('2026-07-02 01:00:00', $conflict['earliest']);
        $this->assertSame('2026-07-03 04:00:00', $conflict['latest']);
        $missing = NessusScanTime::conclude([], []);
        $this->assertSame('missing', $missing['status']);
        $this->assertNull($missing['utc']);
    }

    public function testHostnamePluginsExtractFqdnDnsAndNetbios(): void
    {
        $fqdn = NessusHostIdentity::parse('12053', '192.0.2.10 resolves as server01.example.test.');
        $dns = NessusHostIdentity::parse('46180', "The following hostnames point to the remote host :\n  - application.example.test\n");
        $netbios = NessusHostIdentity::parse('10150', " SERVER01 = Computer name\n EXAMPLE  = Workgroup / Domain name\n");
        $this->assertSame('server01.example.test', $fqdn[0]['name']);
        $this->assertSame('fqdn', $fqdn[0]['kind']);
        $this->assertSame('application.example.test', $dns[0]['name']);
        $this->assertSame('server01', $netbios[0]['name']);
        $this->assertSame('netbios', $netbios[0]['kind']);
    }

    public function testSeveritySegmentsMatchVisibleCounts(): void
    {
        $shown = ['critical' => 1, 'high' => 0, 'medium' => 1, 'low' => 1];
        $segments = SeverityChart::segments($shown);
        $this->assertSame(['critical', 'medium', 'low'], array_column($segments, 'severity'));
        $hundredths = 0;
        foreach ($segments as $segment) {
            $this->assertSame($shown[$segment['severity']], $segment['count']);
            $hundredths += (int) round($segment['sweep'] * 100);
        }
        $this->assertSame(10000, $hundredths);
        $this->assertSame([], SeverityChart::segments(['critical' => 0, 'info' => 0]));
    }

    #[Group('sqlite')]
    public function testSqliteImportRefinements(): void
    {
        $harness = new FoundationHarness();
        try {
            $installed = $harness->installSqlite('Boss', 'BossPassword123!');
            $this->exercise($harness, $installed['pdo']);
        } finally {
            $harness->cleanup();
        }
    }

    #[Group('mariadb')]
    public function testMariadbImportRefinements(): void
    {
        $harness = new FoundationHarness();
        try {
            $installed = $harness->installMariadbOrNull('Boss', 'BossPassword123!');
            if ($installed === null) {
                if (getenv('GITHUB_ACTIONS') === 'true' || getenv('CI') === 'true' || getenv('SECDESK_REQUIRE_MARIADB') === '1') {
                    $this->fail('MariaDB must be configured in CI for import refinement tests.');
                }
                $this->markTestSkipped('MariaDB not configured.');
            }
            $this->exercise($harness, $installed['pdo']);
        } finally {
            $harness->cleanup();
        }
    }

    private function exercise(FoundationHarness $harness, PDO $pdo): void
    {
        $userId = (int) $this->column($pdo, 'SELECT id FROM users LIMIT 1');
        $service = new NessusImportService($harness->root(), $pdo, new ImportLimits());
        $limited = new NessusImportService($harness->root(), $pdo, new ImportLimits(maxFiles: 1));
        $csv = $this->write($harness, $this->ipOnly('192.0.2.40', '2026-08-01 00:00:00'));
        $pdf = $this->write($harness, 'not a csv');
        try {
            $limited->stage($userId, [
                $this->upload($csv, 'one.csv'),
                $this->upload($csv, 'two.csv'),
            ], '192.0.2.10', 2);
            $this->fail('Two CSV files must exceed a one-file limit.');
        } catch (ImportException $exception) {
            $this->assertSame('limit_files', $exception->errorCode);
        }
        $token = $service->stage($userId, [
            $this->upload($csv, 'VLAN195.csv'),
            $this->upload($pdf, 'report.pdf'),
            $this->upload($pdf, 'report.html'),
        ], '192.0.2.10', 1);
        $preview = $service->previewFor($userId, $token);
        $this->assertCount(1, $preview['files']);
        $service->accept($userId, $token, ['retain_original' => '0'], '192.0.2.10');
        $assetId = (int) $this->column($pdo, 'SELECT id FROM assets');

        $named = $this->write($harness, $this->identityCsv());
        $namedToken = $service->stage($userId, [$this->upload($named, 'VLAN195-names.csv')], '192.0.2.10');
        $accepted = $service->accept($userId, $namedToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('completed', $accepted['status']);
        $this->assertSame(1, (int) $this->column($pdo, 'SELECT COUNT(*) FROM assets'));
        $asset = $this->row($pdo, 'SELECT id, display_name, hostname FROM assets');
        $this->assertSame($assetId, (int) $asset['id']);
        $this->assertSame('server01.example.test', $asset['hostname']);
        $this->assertSame('server01.example.test', $asset['display_name']);
        $kinds = $this->columnList($pdo, "SELECT identity_kind FROM asset_identities WHERE identity_kind IN ('fqdn','dns','netbios') ORDER BY identity_kind");
        $this->assertSame(['dns', 'fqdn', 'netbios'], $kinds);

        $read = new VulnerabilityReadRepository($pdo);
        $found = $read->hosts(['host' => 'application.example.test', 'per_page' => 25]);
        $this->assertSame(1, $found['total']);
        $this->assertSame(1, $read->hosts(['host' => 'SERVER01', 'per_page' => 25])['total']);
        $this->assertSame(1, $read->hosts(['host' => '192.0.2.40', 'per_page' => 25])['total']);
        $visible = $read->findings(['include_info' => '0', 'per_page' => 25]);
        $plugins = array_map(static fn (array $row): string => (string) $row['plugin_id'], $visible['rows']);
        $this->assertContains('11111', $plugins);
        $this->assertNotContains('12053', $plugins);
        $dashboard = $read->dashboard(['include_info' => '0']);
        $this->assertSame(0, $dashboard['severities']['info']);
        $shown = [];
        foreach (['critical', 'high', 'medium', 'low'] as $severity) {
            $shown[$severity] = (int) $dashboard['severities'][$severity];
        }
        $segments = SeverityChart::segments($shown);
        $this->assertNotContains('info', array_column($segments, 'severity'));
        $this->assertSame($shown['high'], $segments[0]['count']);

        $other = $this->write($harness, $this->hostnameCsv('other.example.test', '192.0.2.41', '2026-08-02 00:00:00'));
        $service->accept($userId, $service->stage($userId, [$this->upload($other, 'VLAN195-other.csv')], '192.0.2.10'), ['retain_original' => '0'], '192.0.2.10');
        $ambiguous = $this->write($harness, $this->fqdnCsv('192.0.2.40', 'other.example.test'));
        $ambiguousToken = $service->stage($userId, [$this->upload($ambiguous, 'VLAN195-ambiguous.csv')], '192.0.2.10');
        $blocked = $service->accept($userId, $ambiguousToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('failed', $blocked['status']);
        $this->assertSame('server01.example.test', (string) $this->column($pdo, 'SELECT hostname FROM assets WHERE id = ' . $assetId));

        $timed = $this->write($harness, $this->twoHostTimes());
        $summary = (new NessusCsvParser())->summarize($timed, new ImportLimits(), 'VLAN196.csv');
        $this->assertSame('derived', $summary['time_status']);
        $this->assertSame('2026-07-02 01:00:00', $summary['scan_started_at']);
        $timedToken = $service->stage($userId, [$this->upload($timed, 'VLAN196.csv')], '192.0.2.10');
        $timedResult = $service->accept($userId, $timedToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('completed', $timedResult['status']);
        $this->assertSame('2026-07-02 01:00:00', substr((string) $this->column($pdo, "SELECT started_at FROM scans WHERE name = 'Two hosts'"), 0, 19));
        $early = substr((string) $this->column($pdo, "SELECT observed_at FROM observations WHERE reported_address = '192.0.2.11' AND severity = 'high' LIMIT 1"), 0, 19);
        $later = substr((string) $this->column($pdo, "SELECT observed_at FROM observations WHERE reported_address = '192.0.2.10' AND severity = 'high' LIMIT 1"), 0, 19);
        $this->assertSame('2026-07-02 01:00:00', $early);
        $this->assertSame('2026-07-02 03:00:00', $later);

        $conflict = $this->write($harness, $this->conflictingTime());
        $conflictSummary = (new NessusCsvParser())->summarize($conflict, new ImportLimits(), 'VLAN197.csv');
        $this->assertSame('conflict', $conflictSummary['time_status']);
        $this->assertNull($conflictSummary['scan_started_at']);
        $conflictToken = $service->stage($userId, [$this->upload($conflict, 'VLAN197.csv')], '192.0.2.10');
        $fileId = (string) $this->column($pdo, 'SELECT f.id FROM import_preview_files f JOIN import_previews p ON p.id = f.preview_id WHERE p.token = ' . $pdo->quote($conflictToken));
        $rejected = $service->accept($userId, $conflictToken, ['retain_original' => '0'], '192.0.2.10');
        $this->assertSame('failed', $rejected['status']);
        $chosen = $service->accept($userId, $conflictToken, [
            'retain_original' => '0',
            'time_choice' => [$fileId => 'earliest'],
        ], '192.0.2.10');
        $this->assertSame('completed', $chosen['status']);
        $this->assertSame('2026-07-04 01:00:00', substr((string) $this->column($pdo, 'SELECT started_at FROM scans ORDER BY id DESC LIMIT 1'), 0, 19));
    }

    private function ipOnly(string $host, string $started): string
    {
        return $this->header()
            . '19506,,,None,' . $host . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan Start : ' . $started . "\"\n"
            . '11111,CVE-2024-0001,,High,' . $host . ",tcp,443,Example,synopsis,description,solution,https://example.test,output\n";
    }

    private function identityCsv(): string
    {
        $fqdn = "192.0.2.40 resolves as server01.example.test.";
        $dns = "The following hostnames point to the remote host :\n  - application.example.test";
        $netbios = " SERVER01 = Computer name\n EXAMPLE  = Workgroup / Domain name";
        return $this->header()
            . $this->plugin('19506', '192.0.2.40', 'None', 'Nessus Scan Information', 'Scan Start : 2026-08-01 00:00:00')
            . $this->plugin('12053', '192.0.2.40', 'None', 'FQDN', $fqdn)
            . $this->plugin('46180', '192.0.2.40', 'None', 'DNS', $dns)
            . $this->plugin('10150', '192.0.2.40', 'None', 'NetBIOS', $netbios)
            . $this->plugin('11111', '192.0.2.40', 'High', 'Example', 'output');
    }

    private function fqdnCsv(string $host, string $name): string
    {
        return $this->header()
            . '19506,,,None,' . $host . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan Start : 2026-08-03 00:00:00"' . "\n"
            . $this->plugin('12053', $host, 'None', 'FQDN', $host . ' resolves as ' . $name . '.');
    }

    private function hostnameCsv(string $hostname, string $address, string $started): string
    {
        $header = "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,IP Address,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
        return $header
            . '19506,,,None,' . $hostname . ',' . $address . ',tcp,0,Nessus Scan Information,s,d,sol,,"Scan Start : ' . $started . "\"\n"
            . '11111,,,Low,' . $hostname . ',' . $address . ",tcp,443,Other,synopsis,description,solution,https://example.test,output\n";
    }

    private function twoHostTimes(): string
    {
        return $this->header()
            . $this->plugin('19506', '192.0.2.10', 'None', 'Nessus Scan Information', "Scan name : Two hosts\nScan Start Date : 2026-07-02 03:00:00")
            . $this->plugin('19506', '192.0.2.11', 'None', 'Nessus Scan Information', "Scan name : Two hosts\nScan Start Date : 2026-07-02 01:00:00")
            . $this->plugin('11111', '192.0.2.10', 'High', 'Late', 'output')
            . $this->plugin('11111', '192.0.2.11', 'High', 'Early', 'output');
    }

    private function conflictingTime(): string
    {
        return $this->header()
            . $this->plugin('19506', '192.0.2.50', 'None', 'Nessus Scan Information', "Scan Start Date : 2026-07-04 01:00:00\nScan Start : 2026-07-05 01:00:00")
            . $this->plugin('11111', '192.0.2.50', 'High', 'Conflict', 'output');
    }

    private function plugin(string $id, string $host, string $risk, string $name, string $output): string
    {
        $output = str_replace('"', '""', $output);
        return $id . ',,,' . $risk . ',' . $host . ',tcp,0,' . $name . ',s,d,sol,,"' . $output . "\"\n";
    }

    private function header(): string
    {
        return "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
    }

    private function write(FoundationHarness $harness, string $body): string
    {
        $path = $harness->root() . '/storage/tmp/refine-' . bin2hex(random_bytes(4)) . '.csv';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }
        file_put_contents($path, $body);
        return $path;
    }

    private function column(PDO $pdo, string $sql): mixed
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $this->fail('Query failed.');
        }

        return $statement->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $this->fail('Query failed.');
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @return list<mixed>
     */
    private function columnList(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $this->fail('Query failed.');
        }
        return array_values($statement->fetchAll(PDO::FETCH_COLUMN));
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
}
