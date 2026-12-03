<?php

declare(strict_types=1);

namespace SecDesk\Integrations\Nessus;

use SecDesk\Services\Import\ImportException;
use SecDesk\Services\Import\ImportLimits;

/**
 * Streaming Nessus CSV reader. It does not write canonical records.
 * Rows are not accumulated; callers receive one row at a time.
 */
final class NessusCsvParser
{
    private const META_PLUGIN = '19506';

    /**
     * @return array{
     *   headers:list<string>,
     *   warnings:list<string>,
     *   row_count:int,
     *   host_count:int,
     *   severity_counts:array<string,int>,
     *   scan_name:?string,
     *   scan_started_at:?string,
     *   policy:?string,
     *   scanner:?string,
     *   metadata_text:?string,
     *   networks:list<array{label:string,label_key:string,vlan_id:?int,suggested:bool}>,
     *   hosts:list<array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int}>
     * }
     */
    public function summarize(string $path, ImportLimits $limits, string $fallbackNetwork): array
    {
        $hosts = [];
        $severities = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0];
        $networks = [];
        $warnings = [];
        $meta = $this->emptyMeta();
        $headers = [];
        $rows = 0;
        $this->read($path, $limits, $fallbackNetwork, function (array $row) use (&$hosts, &$severities, &$networks, &$warnings, &$meta, &$headers, &$rows): void {
            $headers = $row['headers'];
            $rows++;
            if ($row['warning'] !== null && !in_array($row['warning'], $warnings, true)) {
                $warnings[] = $row['warning'];
            }
            $this->absorbMeta($row, $meta);
            if ($row['plugin_id'] === self::META_PLUGIN) {
                return;
            }
            $severities[$row['severity']] = ($severities[$row['severity']] ?? 0) + 1;
            $net = $row['network'];
            $networks[$net['label_key']] = $net;
            $hostKey = $row['host_key'];
            if (!isset($hosts[$hostKey])) {
                $hosts[$hostKey] = [
                    'key' => $hostKey,
                    'hostname' => $row['hostname'],
                    'hostname_key' => $row['hostname_key'],
                    'address' => $row['address'],
                    'host_was_ip' => $row['host_was_ip'],
                    'network_key' => $net['label_key'],
                    'rows' => 0,
                ];
            }
            $hosts[$hostKey]['rows']++;
        });
        $meta = $this->finalizeMeta($meta);
        if ($meta['unknown_risk'] > 0) {
            $warnings[] = 'unknown_risk';
        }
        if ($meta['truncated_fields'] > 0) {
            $warnings[] = 'field_truncated';
        }
        if ($meta['conflict']) {
            $warnings[] = 'conflicting_scan_time';
        } elseif ($meta['scan_started_at'] === null) {
            $warnings[] = 'missing_scan_time';
        }
        return [
            'headers' => $headers,
            'warnings' => $warnings,
            'row_count' => $rows,
            'host_count' => count($hosts),
            'severity_counts' => $severities,
            'scan_name' => $meta['scan_name'],
            'scan_started_at' => $meta['scan_started_at'],
            'policy' => $meta['policy'],
            'scanner' => $meta['scanner'],
            'metadata_text' => $meta['metadata_text'],
            'networks' => array_values($networks),
            'hosts' => array_values($hosts),
        ];
    }

    /**
     * @param callable(array<string,mixed>):void $onRow
     */
    public function eachDataRow(string $path, ImportLimits $limits, string $fallbackNetwork, callable $onRow): void
    {
        $this->read($path, $limits, $fallbackNetwork, function (array $row) use ($onRow): void {
            if ($row['plugin_id'] === self::META_PLUGIN) {
                return;
            }
            $onRow($row);
        });
    }

    /**
     * Second streaming pass used when commit needs metadata discovered anywhere in the file.
     *
     * @return array{scan_name:?string,scan_started_at:?string,policy:?string,scanner:?string,metadata_text:?string}
     */
    public function collectMeta(string $path, ImportLimits $limits, string $fallbackNetwork): array
    {
        $meta = $this->finalizeMeta($this->emptyMeta());
        $this->read($path, $limits, $fallbackNetwork, function (array $row) use (&$meta): void {
            $this->absorbMeta($row, $meta);
        });
        $meta = $this->finalizeMeta($meta);
        return [
            'scan_name' => $meta['scan_name'],
            'scan_started_at' => $meta['scan_started_at'],
            'policy' => $meta['policy'],
            'scanner' => $meta['scanner'],
            'metadata_text' => $meta['metadata_text'],
        ];
    }

    /**
     * @param callable(array<string,mixed>):void $consumer
     */
    private function read(string $path, ImportLimits $limits, string $fallbackNetwork, callable $consumer): void
    {
        $size = filesize($path);
        if ($size === false) {
            throw new ImportException('bad_csv', 'Unable to read the CSV.');
        }
        if ($size > $limits->maxFileBytes) {
            throw new ImportException('limit_file', 'The CSV exceeds the configured file size limit.');
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportException('bad_csv', 'Unable to open the CSV.');
        }
        try {
            $header = fgetcsv($handle, null, ',', '"', '\\');
            if (!is_array($header) || $header === [null]) {
                throw new ImportException('bad_csv', 'The CSV has no header row.');
            }
            $map = $this->headerMap($header);
            foreach (['plugin id', 'risk', 'host', 'name'] as $required) {
                if (!isset($map[$required])) {
                    throw new ImportException('bad_csv', 'The CSV is missing a required Nessus column: ' . $required);
                }
            }
            $headers = array_map(static fn ($cell): string => trim((string) $cell), $header);
            $fallback = NetworkLabel::fromText($fallbackNetwork);
            $rows = 0;
            $hosts = 0;
            $seenHosts = [];
            while (($data = fgetcsv($handle, null, ',', '"', '\\')) !== false) {
                if ($data === [null] || $this->rowEmpty($data)) {
                    continue;
                }
                $rows++;
                if ($rows > $limits->maxRows) {
                    throw new ImportException('limit_rows', 'The CSV exceeds the configured row limit.');
                }
                $parsed = $this->parseRow($data, $map, $fallback, $limits);
                if ($parsed === null) {
                    continue;
                }
                $parsed['headers'] = $headers;
                if (!isset($seenHosts[$parsed['host_key']])) {
                    $seenHosts[$parsed['host_key']] = true;
                    $hosts++;
                    if ($hosts > $limits->maxHosts) {
                        throw new ImportException('limit_hosts', 'The CSV exceeds the configured host limit.');
                    }
                }
                $consumer($parsed);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<string|null> $header
     * @return array<string,int>
     */
    private function headerMap(array $header): array
    {
        $map = [];
        foreach ($header as $index => $cell) {
            $name = strtolower(trim((string) $cell));
            $name = (string) preg_replace('/^\xEF\xBB\xBF/', '', $name);
            if ($name !== '' && !isset($map[$name])) {
                $map[$name] = (int) $index;
            }
        }
        return $map;
    }

    /**
     * @param list<string|null> $data
     * @param array<string,int> $map
     * @param array{label:string,label_key:string,vlan_id:?int,suggested:bool} $fallback
     * @return array<string,mixed>|null
     */
    private function parseRow(array $data, array $map, array $fallback, ImportLimits $limits): ?array
    {
        $plugin = $this->cell($data, $map, 'plugin id', $limits);
        $host = $this->cell($data, $map, 'host', $limits);
        if ($plugin === '' && $host === '') {
            return null;
        }
        $warning = null;
        $hostWasIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $address = $hostWasIp ? $host : $this->firstCell($data, $map, ['ip address', 'ip'], $limits);
        $hostname = $hostWasIp
            ? $this->firstCell($data, $map, ['hostname', 'fqdn', 'dns name'], $limits)
            : $host;
        if ($hostname === '') {
            $hostname = null;
        }
        if (!$hostWasIp && $address === '' && $hostname === null) {
            return null;
        }
        $hostnameKey = $hostname === null ? '' : $this->hostnameKey($hostname);
        $vlanCell = $this->firstCell($data, $map, ['vlan', 'vlan id'], $limits);
        $network = $vlanCell !== '' ? NetworkLabel::fromText($vlanCell) : $fallback;
        $riskRaw = $this->cell($data, $map, 'risk', $limits);
        $severity = $this->severity($riskRaw);
        if ($severity === null) {
            $severity = 'info';
            $warning = 'unknown_risk';
        }
        $score = $this->cell($data, $map, 'cvss v2.0 base score', $limits);
        $cvss = $score === '' ? null : $score;
        $hostStart = $this->firstCell($data, $map, ['host start', 'host start time'], $limits);
        $observed = NessusScanTime::parse($hostStart);
        $output = $this->cell($data, $map, 'plugin output', $limits);
        $truncated = strlen($output) >= $limits->maxFieldChars;
        return [
            'plugin_id' => $plugin === '' ? '0' : $plugin,
            'name' => $this->cell($data, $map, 'name', $limits),
            'hostname' => $hostname,
            'hostname_key' => $hostnameKey,
            'address' => $address,
            'host_was_ip' => $hostname === null && $address !== '',
            'host_key' => 'hn:' . $hostnameKey . '|ip:' . strtolower($address) . '|net:' . $network['label_key'],
            'network' => $network,
            'protocol' => strtolower($this->cell($data, $map, 'protocol', $limits)),
            'port' => $this->cell($data, $map, 'port', $limits),
            'severity' => $severity,
            'original_risk' => $riskRaw,
            'cvss_score' => $cvss,
            'cvss_version' => $cvss === null ? null : '2.0',
            'cves' => $this->cves($this->cell($data, $map, 'cve', $limits)),
            'synopsis' => $this->cell($data, $map, 'synopsis', $limits),
            'description' => $this->cell($data, $map, 'description', $limits),
            'solution' => $this->cell($data, $map, 'solution', $limits),
            'see_also' => $this->cell($data, $map, 'see also', $limits),
            'plugin_output' => $output,
            'observed_at' => $observed,
            'warning' => $truncated ? 'field_truncated' : $warning,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @param array{scan_name:?string,scan_started_at:?string,scan_start_values:list<string>,conflict:bool,policy:?string,scanner:?string,metadata_text:?string,unknown_risk:int,truncated_fields:int} $meta
     */
    private function absorbMeta(array $row, array &$meta): void
    {
        if (($row['warning'] ?? null) === 'unknown_risk') {
            $meta['unknown_risk']++;
        }
        if (($row['warning'] ?? null) === 'field_truncated') {
            $meta['truncated_fields']++;
        }
        if (($row['plugin_id'] ?? '') !== self::META_PLUGIN) {
            return;
        }
        $output = (string) ($row['plugin_output'] ?? '');
        if ($meta['metadata_text'] === null && $output !== '') {
            $meta['metadata_text'] = $output;
        }
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*([^:]{1,80})\s*:\s*(.+)$/', (string) $line, $match) !== 1) {
                continue;
            }
            $key = strtolower(trim($match[1]));
            $value = trim($match[2]);
            if ($key === 'scan name' && $meta['scan_name'] === null) {
                $meta['scan_name'] = $value;
            } elseif (in_array($key, ['scan start', 'scan start time', 'scan start date', 'scan time'], true)) {
                $meta['scan_start_values'][] = $value;
            } elseif ($key === 'scan policy' && $meta['policy'] === null) {
                $meta['policy'] = $value;
            } elseif (in_array($key, ['scanner name', 'scanner ip'], true) && $meta['scanner'] === null) {
                $meta['scanner'] = $value;
            }
        }
    }

    /**
     * @return array{scan_name:?string,scan_started_at:?string,scan_start_values:list<string>,conflict:bool,policy:?string,scanner:?string,metadata_text:?string,unknown_risk:int,truncated_fields:int}
     */
    private function emptyMeta(): array
    {
        return [
            'scan_name' => null,
            'scan_started_at' => null,
            'scan_start_values' => [],
            'conflict' => false,
            'policy' => null,
            'scanner' => null,
            'metadata_text' => null,
            'unknown_risk' => 0,
            'truncated_fields' => 0,
        ];
    }

    /**
     * @param list<string|null> $data
     * @param array<string,int> $map
     */
    private function cell(array $data, array $map, string $name, ImportLimits $limits): string
    {
        if (!isset($map[$name])) {
            return '';
        }
        $value = trim((string) ($data[$map[$name]] ?? ''));
        if (strlen($value) > $limits->maxFieldChars) {
            return substr($value, 0, $limits->maxFieldChars);
        }
        return $value;
    }

    /**
     * @param list<string|null> $data
     * @param array<string,int> $map
     * @param list<string> $names
     */
    private function firstCell(array $data, array $map, array $names, ImportLimits $limits): string
    {
        foreach ($names as $name) {
            $value = $this->cell($data, $map, $name, $limits);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * @param list<string|null> $data
     */
    private function rowEmpty(array $data): bool
    {
        foreach ($data as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }
        return true;
    }

    private function hostnameKey(string $hostname): string
    {
        $key = strtolower(rtrim(trim($hostname), '.'));
        return substr($key, 0, 191);
    }

    private function severity(string $risk): ?string
    {
        return match (strtolower($risk)) {
            'critical' => 'critical',
            'high' => 'high',
            'medium' => 'medium',
            'low' => 'low',
            'none', 'info', 'informational' => 'info',
            '' => 'info',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function cves(string $raw): array
    {
        if ($raw === '') {
            return [];
        }
        preg_match_all('/CVE-\d{4}-\d+/i', $raw, $matches);
        $found = [];
        foreach ($matches[0] as $cve) {
            $found[strtoupper($cve)] = strtoupper($cve);
        }
        return array_values($found);
    }

    /**
     * @param array{scan_name:?string,scan_started_at:?string,scan_start_values:list<string>,conflict:bool,policy:?string,scanner:?string,metadata_text:?string,unknown_risk:int,truncated_fields:int} $meta
     * @return array{scan_name:?string,scan_started_at:?string,scan_start_values:list<string>,conflict:bool,policy:?string,scanner:?string,metadata_text:?string,unknown_risk:int,truncated_fields:int}
     */
    private function finalizeMeta(array $meta): array
    {
        $resolved = NessusScanTime::resolve($meta['scan_start_values']);
        $meta['scan_started_at'] = $resolved['utc'];
        $meta['conflict'] = $resolved['conflict'];

        return $meta;
    }
}
