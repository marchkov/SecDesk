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
     *   time_status:string,
     *   time_earliest:?string,
     *   time_latest:?string,
     *   time_candidates:list<array{utc:?string,raw:string}>,
     *   time_unrecognized:list<string>,
     *   policy:?string,
     *   scanner:?string,
     *   metadata_text:?string,
     *   networks:list<array{label:string,label_key:string,vlan_id:?int,suggested:bool}>,
     *   hosts:list<array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}>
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
            $severity = $row['severity'] ?? '';
            if (is_string($severity) && isset($severities[$severity])) {
                $severities[$severity]++;
            }
            $net = $row['network'];
            $networks[$net['label_key']] = $net;
            $hostKey = is_string($row['host_key'] ?? null) ? $row['host_key'] : '';
            if ($hostKey === '') {
                return;
            }
            if (!isset($hosts[$hostKey])) {
                $hosts[$hostKey] = $this->blankHost($hostKey, $row, is_array($net) ? $net : []);
            }
            $hosts[$hostKey]['rows']++;
        });
        $meta = $this->finalizeMeta($meta);
        $hosts = $this->applyIdentities($hosts, is_array($meta['identities'] ?? null) ? $meta['identities'] : []);
        foreach ($hosts as $hostKey => $host) {
            $started = $meta['host_times'][$hostKey] ?? null;
            $hosts[$hostKey]['started_at'] = is_string($started) ? $started : null;
            unset($host);
        }
        if ($meta['unknown_risk'] > 0) {
            $warnings[] = 'unknown_risk';
        }
        if ($meta['truncated_fields'] > 0) {
            $warnings[] = 'field_truncated';
        }
        if ($meta['time_status'] === 'conflict') {
            $warnings[] = 'conflicting_scan_time';
        } elseif ($meta['time_status'] === 'missing') {
            $warnings[] = 'missing_scan_time';
        }
        return [
            'headers' => array_values(array_map(static fn (mixed $header): string => (string) $header, is_array($headers) ? $headers : [])),
            'warnings' => array_values(array_filter($warnings, static fn (mixed $warning): bool => is_string($warning))),
            'row_count' => $rows,
            'host_count' => count($hosts),
            'severity_counts' => $severities,
            'scan_name' => is_string($meta['scan_name'] ?? null) ? $meta['scan_name'] : null,
            'scan_started_at' => is_string($meta['scan_started_at'] ?? null) ? $meta['scan_started_at'] : null,
            'time_status' => is_string($meta['time_status'] ?? null) ? $meta['time_status'] : 'missing',
            'time_earliest' => is_string($meta['time_earliest'] ?? null) ? $meta['time_earliest'] : null,
            'time_latest' => is_string($meta['time_latest'] ?? null) ? $meta['time_latest'] : null,
            'time_candidates' => $this->timeCandidates($meta['time_candidates'] ?? null),
            'time_unrecognized' => $this->stringList($meta['time_unrecognized'] ?? null),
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
     * @return array{scan_name:?string,scan_started_at:?string,time_status:string,policy:?string,scanner:?string,metadata_text:?string}
     */
    public function collectMeta(string $path, ImportLimits $limits, string $fallbackNetwork): array
    {
        $meta = $this->emptyMeta();
        $this->read($path, $limits, $fallbackNetwork, function (array $row) use (&$meta): void {
            $this->absorbMeta($row, $meta);
        });
        $meta = $this->finalizeMeta($meta);
        return [
            'scan_name' => $meta['scan_name'],
            'scan_started_at' => $meta['scan_started_at'],
            'time_status' => $meta['time_status'],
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
     * @param array<string,mixed> $meta
     */
    private function absorbMeta(array $row, array &$meta): void
    {
        if (($row['warning'] ?? null) === 'unknown_risk') {
            $meta['unknown_risk']++;
        }
        if (($row['warning'] ?? null) === 'field_truncated') {
            $meta['truncated_fields']++;
        }
        $hostKey = (string) ($row['host_key'] ?? '');
        $observed = $row['observed_at'] ?? null;
        if ($hostKey !== '' && is_string($observed) && $observed !== '') {
            $meta['host_starts'][$hostKey][] = $observed;
        }
        $plugin = (string) ($row['plugin_id'] ?? '');
        $output = (string) ($row['plugin_output'] ?? '');
        if (in_array($plugin, [NessusHostIdentity::PLUGIN_FQDN, NessusHostIdentity::PLUGIN_DNS, NessusHostIdentity::PLUGIN_NETBIOS], true)) {
            foreach (NessusHostIdentity::parse($plugin, $output) as $identity) {
                $meta['identities'][$hostKey][] = $identity;
            }
        }
        if ($plugin !== self::META_PLUGIN) {
            return;
        }
        if ($meta['metadata_text'] === null && $output !== '') {
            $meta['metadata_text'] = $output;
        }
        $values = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*([^:]{1,80})\s*:\s*(.+)$/', (string) $line, $match) !== 1) {
                continue;
            }
            $key = strtolower(trim($match[1]));
            $value = trim($match[2]);
            if ($key === 'scan name' && $meta['scan_name'] === null) {
                $meta['scan_name'] = $value;
            } elseif (in_array($key, ['scan start', 'scan start time', 'scan start date', 'scan time'], true)) {
                $values[] = $value;
            } elseif ($key === 'scan policy' && $meta['policy'] === null) {
                $meta['policy'] = $value;
            } elseif (in_array($key, ['scanner name', 'scanner ip'], true) && $meta['scanner'] === null) {
                $meta['scanner'] = $value;
            }
        }
        if ($values !== []) {
            $meta['blocks'][] = ['host_key' => $hostKey, 'values' => $values];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMeta(): array
    {
        return [
            'scan_name' => null,
            'scan_started_at' => null,
            'time_status' => 'missing',
            'time_earliest' => null,
            'time_latest' => null,
            'time_candidates' => [],
            'time_unrecognized' => [],
            'host_times' => [],
            'blocks' => [],
            'host_starts' => [],
            'identities' => [],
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
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function finalizeMeta(array $meta): array
    {
        $concluded = NessusScanTime::conclude($meta['blocks'], $meta['host_starts']);
        $meta['scan_started_at'] = $concluded['utc'];
        $meta['time_status'] = $concluded['status'];
        $meta['time_earliest'] = $concluded['earliest'];
        $meta['time_latest'] = $concluded['latest'];
        $meta['time_candidates'] = $concluded['candidates'];
        $meta['time_unrecognized'] = $concluded['unrecognized'];
        $meta['host_times'] = $concluded['host_times'];

        return $meta;
    }

    /**
     * Plugin hostname evidence is applied after the CSV Host column is known.
     * A single reliable name fills an empty hostname. Disagreement does not replace it.
     *
     * @param array<string, array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}> $hosts
     * @param array<mixed> $found
     * @return array<string, array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}>
     */
    private function applyIdentities(array $hosts, array $found): array
    {
        foreach ($hosts as $key => $host) {
            $items = $this->identityItems($found[$key] ?? null);
            $hosts[$key]['identities'] = $items;
            $fqdn = $this->onlyKind($items, 'fqdn');
            $dns = $this->onlyKind($items, 'dns');
            $netbios = $this->onlyKind($items, 'netbios');
            $fqdnNames = [];
            foreach ($items as $item) {
                if (($item['kind'] ?? '') === 'fqdn') {
                    $fqdnNames[$item['name']] = true;
                }
            }
            $primary = count($fqdnNames) > 1 ? null : ($fqdn ?? $dns);
            $csvKey = (string) ($host['hostname_key'] ?? '');
            if ($primary !== null && ($csvKey === '' || $csvKey === $primary['name'])) {
                if ($csvKey === '') {
                    $hosts[$key]['hostname'] = $primary['display'];
                    $hosts[$key]['hostname_key'] = $primary['name'];
                }
                $hosts[$key]['display_name'] = (string) ($hosts[$key]['hostname'] ?? $primary['display']);
                continue;
            }
            if ($primary !== null && $csvKey !== '' && $csvKey !== $primary['name']) {
                $hosts[$key]['identity_review'] = true;
            }
            if ($csvKey === '' && $netbios !== null && $fqdn === null && $dns === null) {
                $hosts[$key]['display_name'] = $netbios['display'];
            }
        }

        return $hosts;
    }

    /**
     * @param list<array{kind:string,name:string,display:string,plugin:string}> $items
     * @return array{kind:string,name:string,display:string,plugin:string}|null
     */
    private function onlyKind(array $items, string $kind): ?array
    {
        $matched = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') === $kind) {
                $matched[$item['name']] = $item;
            }
        }
        if (count($matched) !== 1) {
            return null;
        }

        return array_values($matched)[0];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $network
     * @return array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}
     */
    private function blankHost(string $key, array $row, array $network): array
    {
        $hostname = $row['hostname'] ?? null;
        $hostnameKey = $row['hostname_key'] ?? '';

        return [
            'key' => $key,
            'hostname' => is_string($hostname) && $hostname !== '' ? $hostname : null,
            'hostname_key' => is_string($hostnameKey) ? $hostnameKey : '',
            'address' => is_string($row['address'] ?? null) ? $row['address'] : '',
            'host_was_ip' => ($row['host_was_ip'] ?? false) === true,
            'network_key' => is_string($network['label_key'] ?? null) ? $network['label_key'] : '',
            'rows' => 0,
            'started_at' => null,
            'display_name' => null,
            'identities' => [],
        ];
    }

    /**
     * @return list<array{kind:string,name:string,display:string,plugin:string}>
     */
    private function identityItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = $item['kind'] ?? null;
            $name = $item['name'] ?? null;
            $display = $item['display'] ?? null;
            $plugin = $item['plugin'] ?? null;
            if (!is_string($kind) || !is_string($name) || !is_string($display) || !is_string($plugin)) {
                continue;
            }
            $clean[] = ['kind' => $kind, 'name' => $name, 'display' => $display, 'plugin' => $plugin];
        }

        return $clean;
    }

    /**
     * @return list<array{utc:?string,raw:string}>
     */
    private function timeCandidates(mixed $candidates): array
    {
        if (!is_array($candidates)) {
            return [];
        }
        $clean = [];
        foreach ($candidates as $candidate) {
            if (!is_array($candidate) || !is_string($candidate['raw'] ?? null)) {
                continue;
            }
            $utc = $candidate['utc'] ?? null;
            $clean[] = ['utc' => is_string($utc) ? $utc : null, 'raw' => $candidate['raw']];
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }
        $clean = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $clean[] = $value;
            }
        }

        return $clean;
    }
}
