<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SecDesk\Repositories\VulnerabilityReadRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Support\AppTime;
use SecDesk\Support\AssetLabel;
use SecDesk\Tests\Support\FoundationHarness;

final class DisplayRefinementTest extends TestCase
{
    private FoundationHarness $harness;

    protected function setUp(): void
    {
        putenv('SECDESK_ALLOW_INSECURE_INSTALL=1');
        $this->harness = new FoundationHarness();
    }

    protected function tearDown(): void
    {
        $this->harness->cleanup();
    }

    public function testLabelPriorityDoesNotTreatNetbiosAsAHostname(): void
    {
        $this->assertSame(
            'server01.example.test',
            AssetLabel::resolve('server01.example.test', [], ['server01'], '192.0.2.10')
        );
        $this->assertSame(
            'fileserver',
            AssetLabel::resolve(null, [], ['fileserver'], '192.0.2.20', '192.0.2.20')
        );
        $this->assertSame(
            '192.0.2.30',
            AssetLabel::resolve(null, [], [], '192.0.2.30', '192.0.2.30')
        );
        $this->assertSame(
            '192.0.2.40',
            AssetLabel::resolve(null, [], ['alpha', 'beta'], '192.0.2.40')
        );
        $this->assertSame(
            'mail.example.test',
            AssetLabel::resolve(null, ['mail.example.test'], ['mail'], '192.0.2.60')
        );
    }

    public function testPresentOmitsSecondsAndKeepsTheStoredUtcValue(): void
    {
        $stored = '2026-11-11 10:38:45';
        $this->assertSame('2026-11-11 11:38', AppTime::present($stored, 'Europe/Prague'));
        $this->assertSame('2026-11-11 05:38', AppTime::present($stored, 'America/New_York'));
        $this->assertSame('2026-11-11 11:38', AppTime::present($stored . '.000000', 'Europe/Prague'));
        $this->assertSame('2026-11-11 10:38:45', $stored);
        $this->assertSame('2026-11-11 10:38:45', AppTime::normalizeUtc($stored . '.000000'));
    }

    public function testRenderedNamesAndTimesStayCompact(): void
    {
        $root = dirname(__DIR__);
        $view = new View($root . '/app/Views', Translator::load($root, 'en'));
        $view->setTimezone('Europe/Prague');
        $page = [
            'rows' => [[
                'id' => 7,
                'label' => 'fileserver',
                'hostname' => null,
                'display_name' => '192.0.2.20',
                'addresses' => [['address' => '192.0.2.20']],
                'networks' => ['VLAN195'],
                'last_seen' => '2026-11-11 10:38:45',
                'severities' => ['critical' => 0, 'high' => 1, 'medium' => 0, 'low' => 0],
            ]],
            'page' => 1,
            'pages' => 1,
            'per_page' => 25,
            'total' => 1,
            'offset' => 0,
            'from' => 1,
            'to' => 1,
        ];
        $hosts = $view->render('hosts/index', [
            'pageData' => $page,
            'hostQuery' => '',
            'pageQuery' => [],
        ], null);
        $findings = $view->render('vulnerabilities/index', [
            'pageData' => [
                'rows' => [[
                    'id' => 3,
                    'asset_id' => 7,
                    'label' => 'fileserver',
                    'plugin_id' => '10001',
                    'plugin_name' => 'Synthetic',
                    'current_severity' => 'high',
                    'cves' => [],
                    'protocol' => 'tcp',
                    'port' => '443',
                    'first_seen' => '2026-11-11 10:38:45',
                    'last_seen' => '2026-11-11 10:38:45',
                ]],
                'page' => 1,
                'pages' => 1,
                'per_page' => 25,
                'total' => 1,
                'offset' => 0,
                'from' => 1,
                'to' => 1,
                'filter' => [],
            ],
            'networkOptions' => [],
            'pageQuery' => [],
        ], null);
        $this->assertStringContainsString('>fileserver</a>', $hosts);
        $this->assertStringContainsString('>fileserver</a>', $findings);
        $this->assertStringContainsString('2026-11-11 11:38', $hosts);
        $this->assertStringContainsString('2026-11-11 11:38', $findings);
        $this->assertStringNotContainsString('10:38:45', $hosts);
        $this->assertStringNotContainsString('10:38:45', $findings);
        $css = (string) file_get_contents($root . '/public/assets/css/app.css');
        $this->assertStringContainsString('width: 95%', $css);
        $this->assertStringNotContainsString('top: 3.6rem', $css);
        $this->assertStringContainsString('max-width: 42rem', $css);
    }

    #[Group('sqlite')]
    public function testSqliteLabelsStayDistinctForSharedNetbiosNames(): void
    {
        $installed = $this->harness->installSqlite();
        $this->assertLabels($installed['pdo']);
    }

    #[Group('mariadb')]
    public function testMariadbLabelsStayDistinctForSharedNetbiosNames(): void
    {
        $installed = $this->harness->installMariadbOrNull();
        if ($installed === null) {
            $this->markTestSkipped('MariaDB test database is not configured.');
        }
        $this->assertLabels($installed['pdo']);
    }

    private function assertLabels(PDO $pdo): void
    {
        $now = '2026-11-11 10:38:45';
        $asset = $pdo->prepare(
            'INSERT INTO assets (display_name, hostname, hostname_key, criticality, created_at, updated_at)
             VALUES (:display_name, :hostname, NULL, \'unclassified\', :created_at, :updated_at)'
        );
        $named = $this->asset($pdo, $asset, '192.0.2.10', 'server01.example.test', $now);
        $bios = $this->asset($pdo, $asset, '192.0.2.20', null, $now);
        $ipOnly = $this->asset($pdo, $asset, '192.0.2.30', null, $now);
        $ambiguous = $this->asset($pdo, $asset, '192.0.2.40', null, $now);
        $twin = $this->asset($pdo, $asset, '192.0.2.50', null, $now);
        $fqdn = $this->asset($pdo, $asset, '192.0.2.60', null, $now);

        $address = $pdo->prepare(
            'INSERT INTO asset_addresses (asset_id, address, first_seen, last_seen) VALUES (:id, :address, :seen, :seen_again)'
        );
        $addresses = [
            $named => '192.0.2.10',
            $bios => '192.0.2.20',
            $ipOnly => '192.0.2.30',
            $ambiguous => '192.0.2.40',
            $twin => '192.0.2.50',
            $fqdn => '192.0.2.60',
        ];
        foreach ($addresses as $id => $value) {
            $address->execute(['id' => $id, 'address' => $value, 'seen' => $now, 'seen_again' => $now]);
        }
        $identity = $pdo->prepare(
            'INSERT INTO asset_identities (asset_id, source, identity_kind, identity_key, created_at)
             VALUES (:id, \'nessus\', :kind, :key, :created_at)'
        );
        $identity->execute(['id' => $named, 'kind' => 'netbios', 'key' => 'server01', 'created_at' => $now]);
        $identity->execute(['id' => $named, 'kind' => 'fqdn', 'key' => 'server01.example.test', 'created_at' => $now]);
        $identity->execute(['id' => $bios, 'kind' => 'netbios', 'key' => 'fileserver', 'created_at' => $now]);
        $identity->execute(['id' => $ambiguous, 'kind' => 'netbios', 'key' => 'alpha', 'created_at' => $now]);
        $identity->execute(['id' => $ambiguous, 'kind' => 'netbios', 'key' => 'beta', 'created_at' => $now]);
        $identity->execute(['id' => $fqdn, 'kind' => 'fqdn', 'key' => 'mail.example.test', 'created_at' => $now]);
        $identity->execute(['id' => $fqdn, 'kind' => 'netbios', 'key' => 'mail', 'created_at' => $now]);
        $rejected = false;
        try {
            $identity->execute(['id' => $twin, 'kind' => 'netbios', 'key' => 'fileserver', 'created_at' => $now]);
        } catch (PDOException) {
            $rejected = true;
        }
        $this->assertTrue($rejected);

        $pdo->prepare(
            'INSERT INTO plugins (source, plugin_id, name) VALUES (\'nessus\', \'10001\', \'Synthetic\')'
        )->execute();
        $pluginId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO findings (asset_id, plugin_row_id, protocol, port, state, current_severity, first_seen, last_seen)
             VALUES (:asset, :plugin, \'tcp\', \'443\', \'open\', \'high\', :seen, :seen_again)'
        )->execute(['asset' => $bios, 'plugin' => $pluginId, 'seen' => $now, 'seen_again' => $now]);

        $read = new VulnerabilityReadRepository($pdo);
        $byId = [];
        foreach ($read->hosts(['per_page' => 100])['rows'] as $row) {
            $byId[(int) $row['id']] = (string) $row['label'];
        }
        $this->assertSame('server01.example.test', $byId[$named]);
        $this->assertSame('fileserver', $byId[$bios]);
        $this->assertSame('192.0.2.30', $byId[$ipOnly]);
        $this->assertSame('192.0.2.40', $byId[$ambiguous]);
        $this->assertSame('192.0.2.50', $byId[$twin]);
        $this->assertSame('mail.example.test', $byId[$fqdn]);
        $counted = $pdo->query('SELECT COUNT(*) FROM assets');
        $this->assertInstanceOf(\PDOStatement::class, $counted);
        $this->assertSame(6, (int) $counted->fetchColumn());
        $storedKeys = $pdo->query('SELECT hostname_key FROM assets WHERE hostname_key IS NOT NULL');
        $this->assertInstanceOf(\PDOStatement::class, $storedKeys);
        $this->assertSame([], $storedKeys->fetchAll(PDO::FETCH_COLUMN));

        $finding = $read->findings(['per_page' => 100])['rows'][0];
        $this->assertSame('fileserver', $finding['label']);
        $this->assertStringStartsWith($now, (string) $finding['first_seen']);
        $this->assertSame($now, AppTime::normalizeUtc((string) $finding['first_seen']));
        $this->assertSame('fileserver', $read->host($bios)['label'] ?? null);
        $searched = $read->hosts(['host' => 'fileserver', 'per_page' => 100])['rows'];
        $this->assertSame([$bios], array_map(static fn (array $row): int => (int) $row['id'], $searched));
    }

    private function asset(PDO $pdo, \PDOStatement $statement, string $display, ?string $hostname, string $now): int
    {
        $statement->execute([
            'display_name' => $display,
            'hostname' => $hostname,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $pdo->lastInsertId();
    }
}
