<?php

declare(strict_types=1);

namespace SecDesk\Tests;

use PHPUnit\Framework\TestCase;
use SecDesk\Integrations\Nessus\NessusCsvParser;
use SecDesk\Integrations\Nessus\NessusScanTime;
use SecDesk\Services\Import\ImportException;
use SecDesk\Services\Import\ImportLimits;
use SecDesk\Support\AppTime;
use SecDesk\Support\PageWindow;

final class NessusTimeTest extends TestCase
{
    public function testNessusStartDateUsesTheNumericOffset(): void
    {
        $utc = NessusScanTime::parse('2026/11/5 2:57 EST (UTC -05:00)');
        $this->assertSame('2026-11-05 07:57:00', $utc);
        $local = AppTime::fromUtc($utc, 'Europe/Prague');
        $this->assertSame(['date' => '2026-11-05', 'time' => '08:57'], $local);
        $this->assertSame('2026-11-05 07:57:00', AppTime::toUtc('2026-11-05', '08:57', 'Europe/Prague'));
        $this->assertSame('2026-11-05 07:57:00', AppTime::normalizeUtc('2026-11-05 07:57:00.000000'));
        $this->assertSame(
            ['date' => '2026-11-05', 'time' => '08:57'],
            AppTime::fromUtc('2026-11-05 07:57:00.000000', 'Europe/Prague')
        );
    }

    public function testPreviousFormatsAndInvalidDatesStayStrict(): void
    {
        $this->assertSame('2026-07-01 01:02:03', NessusScanTime::parse('2026-07-01 01:02:03'));
        $this->assertNull(NessusScanTime::parse('not a timestamp'));
        $this->assertNull(NessusScanTime::parse('2026/02/31 2:57 EST (UTC -05:00)'));
        $this->assertNull(NessusScanTime::parse('2026-02-31 01:02:03'));
        $same = NessusScanTime::resolve([
            '2026/11/5 2:57 EST (UTC -05:00)',
            '2026-11-05 07:57:00',
        ]);
        $this->assertFalse($same['conflict']);
        $this->assertSame('2026-11-05 07:57:00', $same['utc']);
        $conflict = NessusScanTime::resolve(['2026-07-01 01:02:03', '2026-07-02 01:02:03']);
        $this->assertTrue($conflict['conflict']);
        $this->assertNull($conflict['utc']);
    }

    public function testParserReadsScanStartDateAndIgnoresFileTime(): void
    {
        $path = sys_get_temp_dir() . '/secdesk-scan-date-' . bin2hex(random_bytes(4)) . '.csv';
        $body = "Plugin ID,CVE,CVSS v2.0 Base Score,Risk,Host,Protocol,Port,Name,Synopsis,Description,Solution,See Also,Plugin Output\n";
        $body .= "19506,,,None,192.0.2.10,tcp,0,Nessus Scan Information,s,d,sol,,\"Scan name : VLAN195\nScan Start Date : 2026/11/5 2:57 EST (UTC -05:00)\"\n";
        $body .= "11111,CVE-2024-0001,5.0,High,192.0.2.10,tcp,443,Example,synopsis,description,solution,https://example.test,output\n";
        file_put_contents($path, $body);
        touch($path, 1_700_000_000);
        try {
            $summary = (new NessusCsvParser())->summarize($path, new ImportLimits(), 'fallback.csv');
        } finally {
            @unlink($path);
        }
        $this->assertSame('VLAN195', $summary['scan_name']);
        $this->assertSame('2026-11-05 07:57:00', $summary['scan_started_at']);
        $this->assertNotContains('missing_scan_time', $summary['warnings']);
        $this->assertNotContains('conflicting_scan_time', $summary['warnings']);
    }

    public function testDaylightSavingTimesAreRejected(): void
    {
        try {
            AppTime::toUtc('2026-03-29', '02:30', 'Europe/Prague');
            $this->fail('A missing local hour must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame('invalid_time', $exception->errorCode);
        }
        try {
            AppTime::toUtc('2026-10-25', '02:30', 'Europe/Prague');
            $this->fail('An overlapping local hour must be rejected.');
        } catch (ImportException $exception) {
            $this->assertSame('ambiguous_time', $exception->errorCode);
        }
    }

    public function testPageWindowClampsAndCounts(): void
    {
        $window = PageWindow::slice(1956, 1, 50);
        $this->assertSame(1, $window['from']);
        $this->assertSame(50, $window['to']);
        $this->assertSame(40, $window['pages']);
        $clamped = PageWindow::slice(1956, 99, 50);
        $this->assertSame(40, $clamped['page']);
        $empty = PageWindow::slice(0, 4, 10);
        $this->assertSame(0, $empty['from']);
        $this->assertSame(1, $empty['page']);
        $this->assertSame(50, PageWindow::size(10));
    }
}
