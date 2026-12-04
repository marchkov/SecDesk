<?php

declare(strict_types=1);

namespace SecDesk\Services\Import;

use PDO;
use SecDesk\Integrations\Nessus\NessusCsvParser;
use SecDesk\Integrations\Nessus\NetworkLabel;
use SecDesk\Support\Clock;

/**
 * Maps a Nessus document onto the canonical tables.
 * Callers own the per-file transaction. This class does not parse HTTP or store uploads.
 */
final class CanonicalImporter
{
    public function __construct(
        private readonly NessusCsvParser $parser = new NessusCsvParser(),
    ) {
    }

    /**
     * @return array{row_count:int,host_count:int,finding_count:int,observation_count:int,scan_id:int,warnings:list<string>}
     */
    public function apply(PDO $pdo, int $importFileId, string $path, ImportOptions $options, ImportLimits $limits): array
    {
        $summary = $this->parser->summarize($path, $limits, $options->networkFallback);
        $started = $options->confirmedStartedAt;
        if ($started === null || $started === '') {
            $started = is_string($summary['scan_started_at'] ?? null) ? $summary['scan_started_at'] : null;
        }
        if ($started === null || $started === '') {
            if (($summary['time_status'] ?? '') === 'conflict') {
                throw new ImportException('missing_time', 'Choose the earliest, latest, or an explicit scan time.');
            }
            if (!$options->confirmMissingTime) {
                throw new ImportException('missing_time', 'Scan time is missing and was not confirmed.');
            }
            throw new ImportException('missing_time', 'Confirm the missing scan time with an explicit timestamp.');
        }
        $started = $this->requireTimestamp($started);
        $meta = $summary;
        $scanName = $options->scanName !== null && $options->scanName !== ''
            ? $options->scanName
            : ($meta['scan_name'] ?? 'Nessus import');
        $now = Clock::nowUtcString();
        $networkIds = [];
        foreach ($summary['networks'] as $network) {
            $networkIds[$network['label_key']] = $this->networkId($pdo, $network, $now);
        }
        if ($networkIds === []) {
            $fallback = NetworkLabel::fromText($options->networkFallback);
            $networkIds[$fallback['label_key']] = $this->networkId($pdo, $fallback, $now);
        }
        $assets = $this->resolveHosts($pdo, $summary['hosts'], $networkIds, $options, $started, $now);
        $knownHosts = [];
        foreach ($summary['hosts'] as $host) {
            if (is_array($host) && isset($host['key'])) {
                $knownHosts[(string) $host['key']] = $host;
            }
        }
        $scanId = $this->insertScan($pdo, $importFileId, $scanName, $started, $meta, $now);
        $findings = 0;
        $observations = 0;
        $seenHosts = [];
        $this->parser->eachDataRow($path, $limits, $options->networkFallback, function (array $row) use (
            $pdo,
            $assets,
            $knownHosts,
            $networkIds,
            $scanId,
            $started,
            $now,
            &$findings,
            &$observations,
            &$seenHosts
        ): void {
            $hostKey = (string) $row['host_key'];
            $assetId = $assets[$hostKey] ?? null;
            if ($assetId === null) {
                throw new ImportException('conflict', 'A host was not resolved before writing findings.');
            }
            $known = $knownHosts[$hostKey] ?? null;
            if (is_array($known)) {
                $knownName = $known['hostname'] ?? null;
                if (is_string($knownName) && $knownName !== '') {
                    $row['hostname'] = $knownName;
                    $row['hostname_key'] = (string) ($known['hostname_key'] ?? '');
                }
                if (($row['observed_at'] ?? null) === null || $row['observed_at'] === '') {
                    $row['observed_at'] = $known['started_at'] ?? null;
                }
            }
            $network = $row['network'];
            $networkId = $networkIds[$network['label_key']] ?? null;
            $observed = is_string($row['observed_at']) && $row['observed_at'] !== '' ? $row['observed_at'] : $started;
            $hostObserved = is_array($known) && is_string($known['started_at'] ?? null) && $known['started_at'] !== ''
                ? $known['started_at']
                : $observed;
            $seenKey = $assetId . ':' . (string) $networkId;
            if (!isset($seenHosts[$seenKey])) {
                $this->insertScanHost($pdo, $scanId, $assetId, $networkId, $row, $hostObserved);
                $seenHosts[$seenKey] = true;
            }
            $pluginRow = $this->pluginId($pdo, (string) $row['plugin_id'], (string) $row['name'], $row['cves']);
            $created = $this->addObservation(
                $pdo,
                $assetId,
                $pluginRow,
                $scanId,
                $networkId,
                $row,
                $observed,
                $now
            );
            if ($created) {
                $findings++;
            }
            $observations++;
        });
        return [
            'row_count' => $summary['row_count'],
            'host_count' => $summary['host_count'],
            'finding_count' => $findings,
            'observation_count' => $observations,
            'scan_id' => $scanId,
            'warnings' => $summary['warnings'],
        ];
    }

    /**
     * Read-only classification for preview. Does not insert networks, assets, or findings.
     *
     * @param list<array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}> $hosts
     * @param list<array{label:string,label_key:string,vlan_id:?int,suggested:bool}> $networks
     * @return list<array{key:string,reason:string,hostname:?string,address:string,network_key:string,candidates:list<array{id:int,label:string}>}>
     */
    public function conflictsFor(PDO $pdo, array $hosts, array $networks): array
    {
        $ids = [];
        foreach ($networks as $network) {
            $ids[$network['label_key']] = $this->existingNetworkId($pdo, $network['label_key']);
        }
        $conflicts = [];
        foreach ($hosts as $host) {
            $networkId = $ids[$host['network_key']] ?? null;
            $decision = $this->classify($pdo, $host, $networkId);
            if ($decision['action'] !== 'conflict') {
                continue;
            }
            $conflicts[] = [
                'key' => substr(hash('sha256', $host['key']), 0, 16),
                'host_key' => $host['key'],
                'reason' => $decision['reason'],
                'hostname' => $host['hostname'],
                'address' => $host['address'],
                'network_key' => $host['network_key'],
                'candidates' => $decision['candidates'],
            ];
        }
        return $conflicts;
    }

    /**
     * @param list<array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string,rows:int,started_at:?string,display_name:?string,identities:list<array{kind:string,name:string,display:string,plugin:string}>}> $hosts
     * @param array<string,int> $networkIds
     * @return array<string,int> host key => asset id
     */
    private function resolveHosts(PDO $pdo, array $hosts, array $networkIds, ImportOptions $options, string $seenAt, string $now): array
    {
        $resolved = [];
        foreach ($hosts as $host) {
            $networkId = $networkIds[$host['network_key']] ?? null;
            $decision = $this->classify($pdo, $host, $networkId);
            $token = substr(hash('sha256', $host['key']), 0, 16);
            if ($decision['action'] === 'conflict') {
                $choice = $options->resolutions[$token] ?? null;
                if ($choice === null) {
                    throw new ImportException('conflict', 'Ambiguous host identity requires a choice.');
                }
                if ($choice['action'] === 'existing') {
                    $id = $choice['asset_id'] ?? 0;
                    $allowed = array_map(static fn (array $c): int => $c['id'], $decision['candidates']);
                    if (!in_array($id, $allowed, true)) {
                        throw new ImportException('conflict', 'The selected asset is not one of the conflicting candidates.');
                    }
                    $this->attachEvidence($pdo, $id, $host, $networkId, $seenAt, $now, false);
                    $this->enrichAsset($pdo, $id, $host, $now);
                    $resolved[$host['key']] = $id;
                    continue;
                }
                $resolved[$host['key']] = $this->createAsset($pdo, $host, $networkId, $seenAt, $now);
                continue;
            }
            if ($decision['action'] === 'match') {
                $id = (int) $decision['asset_id'];
                $this->attachEvidence($pdo, $id, $host, $networkId, $seenAt, $now, false);
                $this->enrichAsset($pdo, $id, $host, $now);
                $resolved[$host['key']] = $id;
                continue;
            }
            $resolved[$host['key']] = $this->createAsset($pdo, $host, $networkId, $seenAt, $now);
        }
        return $resolved;
    }

    /**
     * @param array{key:string,hostname:?string,hostname_key:string,address:string,host_was_ip:bool,network_key:string} $host
     * @return array{action:string,reason:string,asset_id:?int,candidates:list<array{id:int,label:string}>}
     */
    private function classify(PDO $pdo, array $host, ?int $networkId): array
    {
        $byName = $host['hostname_key'] !== '' ? $this->assetByHostname($pdo, $host['hostname_key']) : null;
        $byAddress = ($host['address'] !== '' && $networkId !== null)
            ? $this->assetsByAddress($pdo, $networkId, $host['address'])
            : [];
        $owners = $this->ownersOf($pdo, is_array($host['identities'] ?? null) ? $host['identities'] : []);
        if (!empty($host['identity_review'])) {
            return [
                'action' => 'conflict',
                'reason' => 'ambiguous_hostname',
                'asset_id' => null,
                'candidates' => $this->uniqueCandidates(array_merge($byName === null ? [] : [$byName], $byAddress, $owners)),
            ];
        }
        $named = $host['hostname_key'] !== '' || $owners !== [];
        if (!$named && $host['host_was_ip']) {
            if (count($byAddress) > 1) {
                return [
                    'action' => 'conflict',
                    'reason' => 'ambiguous_ip',
                    'asset_id' => null,
                    'candidates' => $byAddress,
                ];
            }
            if (count($byAddress) === 1) {
                return [
                    'action' => 'match',
                    'reason' => 'ip_in_network',
                    'asset_id' => $byAddress[0]['id'],
                    'candidates' => $byAddress,
                ];
            }
            return ['action' => 'create', 'reason' => 'new_ip', 'asset_id' => null, 'candidates' => []];
        }
        $related = $this->uniqueCandidates(array_merge($byName === null ? [] : [$byName], $byAddress, $owners));
        if (count($related) > 1) {
            return [
                'action' => 'conflict',
                'reason' => 'ambiguous_hostname',
                'asset_id' => null,
                'candidates' => $related,
            ];
        }
        if ($byName !== null) {
            return [
                'action' => 'match',
                'reason' => 'hostname',
                'asset_id' => $byName['id'],
                'candidates' => [$byName],
            ];
        }
        if (count($byAddress) === 1 && $this->hostnameKeyOf($pdo, $byAddress[0]['id']) === null) {
            return [
                'action' => 'match',
                'reason' => 'ip_enrich',
                'asset_id' => $byAddress[0]['id'],
                'candidates' => $byAddress,
            ];
        }
        if (count($byAddress) === 1 && $host['hostname_key'] !== '') {
            return [
                'action' => 'conflict',
                'reason' => 'hostname_conflicts_with_address',
                'asset_id' => null,
                'candidates' => $byAddress,
            ];
        }
        if (count($owners) === 1) {
            return [
                'action' => 'match',
                'reason' => 'identity',
                'asset_id' => $owners[0]['id'],
                'candidates' => $owners,
            ];
        }
        if ($byAddress !== [] && $host['hostname_key'] === '' && $owners === []) {
            if (count($byAddress) > 1) {
                return [
                    'action' => 'conflict',
                    'reason' => 'ambiguous_ip',
                    'asset_id' => null,
                    'candidates' => $byAddress,
                ];
            }
            return [
                'action' => 'match',
                'reason' => 'ip_in_network',
                'asset_id' => $byAddress[0]['id'],
                'candidates' => $byAddress,
            ];
        }
        return ['action' => 'create', 'reason' => 'new_hostname', 'asset_id' => null, 'candidates' => []];
    }

    /**
     * @param array{hostname:?string,hostname_key:string,address:string,host_was_ip:bool} $host
     */
    private function createAsset(PDO $pdo, array $host, ?int $networkId, string $seenAt, string $now): int
    {
        $named = is_string($host['hostname'] ?? null) && $host['hostname'] !== '' ? $host['hostname'] : null;
        $preferred = is_string($host['display_name'] ?? null) && $host['display_name'] !== '' ? $host['display_name'] : null;
        $display = $named ?? $preferred ?? ($host['address'] !== '' ? $host['address'] : 'host');
        $statement = $pdo->prepare(
            'INSERT INTO assets (display_name, hostname, hostname_key, criticality, created_at, updated_at)
             VALUES (:display_name, :hostname, :hostname_key, :criticality, :created_at, :updated_at)'
        );
        $statement->execute([
            'display_name' => $display,
            'hostname' => $named,
            'hostname_key' => $host['hostname_key'] !== '' ? $host['hostname_key'] : null,
            'criticality' => 'unclassified',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $pdo->lastInsertId();
        if ($host['hostname_key'] !== '') {
            $this->insertIdentity($pdo, $id, 'hostname', 'host:' . $host['hostname_key'], $now);
        }
        $this->storeIdentities($pdo, $id, $host, $now);
        $this->attachEvidence($pdo, $id, $host, $networkId, $seenAt, $now, true);
        return $id;
    }

    /**
     * Fill an empty hostname from reliable import evidence. A different existing hostname stays.
     *
     * @param array<string, mixed> $host
     */
    private function enrichAsset(PDO $pdo, int $assetId, array $host, string $now): void
    {
        $statement = $pdo->prepare('SELECT display_name, hostname, hostname_key FROM assets WHERE id = :id');
        $statement->execute(['id' => $assetId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        $currentKey = is_string($row['hostname_key']) && $row['hostname_key'] !== '' ? $row['hostname_key'] : null;
        $incomingKey = (string) ($host['hostname_key'] ?? '');
        $incomingName = is_string($host['hostname'] ?? null) && $host['hostname'] !== '' ? $host['hostname'] : null;
        if ($incomingKey !== '' && $incomingName !== null && ($currentKey === null || $currentKey === $incomingKey)) {
            $update = $pdo->prepare(
                'UPDATE assets
                 SET display_name = :display_name, hostname = :hostname, hostname_key = :hostname_key, updated_at = :updated_at
                 WHERE id = :id AND (hostname_key IS NULL OR hostname_key = :current_key)'
            );
            $update->execute([
                'display_name' => $incomingName,
                'hostname' => $incomingName,
                'hostname_key' => $incomingKey,
                'updated_at' => $now,
                'id' => $assetId,
                'current_key' => $incomingKey,
            ]);
            $this->insertIdentity($pdo, $assetId, 'hostname', 'host:' . $incomingKey, $now);
        } elseif ($currentKey === null) {
            $display = is_string($host['display_name'] ?? null) ? trim($host['display_name']) : '';
            $currentDisplay = trim((string) ($row['display_name'] ?? ''));
            $address = (string) ($host['address'] ?? '');
            if ($display !== '' && ($currentDisplay === '' || strcasecmp($currentDisplay, $address) === 0)) {
                $update = $pdo->prepare('UPDATE assets SET display_name = :display_name, updated_at = :updated_at WHERE id = :id');
                $update->execute(['display_name' => $display, 'updated_at' => $now, 'id' => $assetId]);
            }
        }
        $this->storeIdentities($pdo, $assetId, $host, $now);
    }

    /**
     * @param array<string, mixed> $host
     */
    private function storeIdentities(PDO $pdo, int $assetId, array $host, string $now): void
    {
        $items = is_array($host['identities'] ?? null) ? $host['identities'] : [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = (string) ($item['kind'] ?? '');
            $key = (string) ($item['name'] ?? '');
            if (!in_array($kind, ['fqdn', 'dns', 'netbios'], true) || $key === '') {
                continue;
            }
            $owner = $this->identityOwner($pdo, $kind, $key);
            if ($owner !== null && $owner !== $assetId) {
                continue;
            }
            $this->insertIdentity($pdo, $assetId, $kind, $key, $now);
        }
    }

    private function hostnameKeyOf(PDO $pdo, int $assetId): ?string
    {
        $statement = $pdo->prepare('SELECT hostname_key FROM assets WHERE id = :id');
        $statement->execute(['id' => $assetId]);
        $value = $statement->fetchColumn();
        if (!is_string($value) || $value === '') {
            return null;
        }
        return $value;
    }

    /**
     * @param list<array<string, mixed>> $identities
     * @return list<array{id:int,label:string}>
     */
    private function ownersOf(PDO $pdo, array $identities): array
    {
        $found = [];
        foreach ($identities as $item) {
            $key = is_array($item) ? (string) ($item['name'] ?? '') : '';
            if ($key === '') {
                continue;
            }
            $byName = $this->assetByHostname($pdo, $key);
            if ($byName !== null) {
                $found[$byName['id']] = $byName;
            }
            foreach ($this->assetsByIdentityKey($pdo, $key) as $asset) {
                $found[$asset['id']] = $asset;
            }
        }
        return array_values($found);
    }

    /**
     * @return list<array{id:int,label:string}>
     */
    private function assetsByIdentityKey(PDO $pdo, string $key): array
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT a.id, a.display_name, a.hostname
             FROM asset_identities i
             JOIN assets a ON a.id = i.asset_id
             WHERE i.source = :source AND (i.identity_key = :identity_key OR i.identity_key = :prefixed)
             ORDER BY a.id'
        );
        $statement->execute(['source' => 'nessus', 'identity_key' => $key, 'prefixed' => 'host:' . $key]);
        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                continue;
            }
            $label = is_string($row['hostname']) && $row['hostname'] !== '' ? $row['hostname'] : (string) $row['display_name'];
            $rows[] = ['id' => (int) $row['id'], 'label' => $label];
        }
        return $rows;
    }

    private function identityOwner(PDO $pdo, string $kind, string $key): ?int
    {
        $statement = $pdo->prepare(
            'SELECT asset_id FROM asset_identities
             WHERE source = :source AND identity_kind = :kind AND identity_key = :identity_key'
        );
        $statement->execute(['source' => 'nessus', 'kind' => $kind, 'identity_key' => $key]);
        $owner = $statement->fetchColumn();
        if ($owner === false) {
            return null;
        }
        return (int) $owner;
    }

    /**
     * @param array{hostname:?string,hostname_key:string,address:string,host_was_ip:bool} $host
     */
    private function attachEvidence(PDO $pdo, int $assetId, array $host, ?int $networkId, string $seenAt, string $now, bool $fresh): void
    {
        unset($fresh);
        if ($host['address'] !== '') {
            $this->touchAddress($pdo, $assetId, $host['address'], $seenAt);
            if ($networkId !== null) {
                $this->touchSighting($pdo, $assetId, $host['address'], $networkId, $seenAt);
                if ($host['host_was_ip']) {
                    $this->insertIdentity($pdo, $assetId, 'ip_in_network', 'net:' . $networkId . ':ip:' . strtolower($host['address']), $now);
                }
            }
        }
    }

    /**
     * @param array{label:string,label_key:string,vlan_id:?int} $network
     */
    private function networkId(PDO $pdo, array $network, string $now): int
    {
        $existing = $this->existingNetworkId($pdo, $network['label_key']);
        if ($existing !== null) {
            return $existing;
        }
        $statement = $pdo->prepare(
            'INSERT INTO networks (label, label_key, vlan_id, cidr, notes, created_at, updated_at)
             VALUES (:label, :label_key, :vlan_id, NULL, NULL, :created_at, :updated_at)'
        );
        $statement->execute([
            'label' => $network['label'],
            'label_key' => $network['label_key'],
            'vlan_id' => $network['vlan_id'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function existingNetworkId(PDO $pdo, string $labelKey): ?int
    {
        $statement = $pdo->prepare('SELECT id FROM networks WHERE label_key = :label_key');
        $statement->execute(['label_key' => $labelKey]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            return null;
        }
        return (int) $id;
    }

    /**
     * @return array{id:int,label:string}|null
     */
    private function assetByHostname(PDO $pdo, string $hostnameKey): ?array
    {
        $statement = $pdo->prepare('SELECT id, display_name, hostname FROM assets WHERE hostname_key = :hostname_key');
        $statement->execute(['hostname_key' => $hostnameKey]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $label = is_string($row['hostname']) && $row['hostname'] !== '' ? $row['hostname'] : (string) $row['display_name'];
        return ['id' => (int) $row['id'], 'label' => $label];
    }

    /**
     * @return list<array{id:int,label:string}>
     */
    private function assetsByAddress(PDO $pdo, int $networkId, string $address): array
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT a.id, a.display_name, a.hostname
             FROM asset_address_networks n
             JOIN assets a ON a.id = n.asset_id
             WHERE n.network_id = :network_id AND n.address = :address
             ORDER BY a.id'
        );
        $statement->execute(['network_id' => $networkId, 'address' => $address]);
        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                continue;
            }
            $label = is_string($row['hostname']) && $row['hostname'] !== '' ? $row['hostname'] : (string) $row['display_name'];
            $rows[] = ['id' => (int) $row['id'], 'label' => $label];
        }
        return $rows;
    }

    /**
     * @param list<array{id:int,label:string}> $candidates
     * @return list<array{id:int,label:string}>
     */
    private function uniqueCandidates(array $candidates): array
    {
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate['id']] = $candidate;
        }
        return array_values($unique);
    }

    private function insertIdentity(PDO $pdo, int $assetId, string $kind, string $key, string $now): void
    {
        $exists = $pdo->prepare(
            'SELECT asset_id FROM asset_identities WHERE source = :source AND identity_kind = :kind AND identity_key = :identity_key'
        );
        $exists->execute(['source' => 'nessus', 'kind' => $kind, 'identity_key' => $key]);
        $owner = $exists->fetchColumn();
        if ($owner !== false) {
            return;
        }
        $insert = $pdo->prepare(
            'INSERT INTO asset_identities (asset_id, source, identity_kind, identity_key, created_at)
             VALUES (:asset_id, :source, :kind, :identity_key, :created_at)'
        );
        $insert->execute([
            'asset_id' => $assetId,
            'source' => 'nessus',
            'kind' => $kind,
            'identity_key' => $key,
            'created_at' => $now,
        ]);
    }

    private function touchAddress(PDO $pdo, int $assetId, string $address, string $seenAt): void
    {
        $select = $pdo->prepare('SELECT id, first_seen, last_seen FROM asset_addresses WHERE asset_id = :asset_id AND address = :address');
        $select->execute(['asset_id' => $assetId, 'address' => $address]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $insert = $pdo->prepare(
                'INSERT INTO asset_addresses (asset_id, address, first_seen, last_seen) VALUES (:asset_id, :address, :first_seen, :last_seen)'
            );
            $insert->execute([
                'asset_id' => $assetId,
                'address' => $address,
                'first_seen' => $seenAt,
                'last_seen' => $seenAt,
            ]);
            return;
        }
        $this->widenWindow(
            $pdo,
            'asset_addresses',
            (int) $row['id'],
            $this->stamp((string) $row['first_seen']),
            $this->stamp((string) $row['last_seen']),
            $seenAt
        );
    }

    private function touchSighting(PDO $pdo, int $assetId, string $address, int $networkId, string $seenAt): void
    {
        $select = $pdo->prepare(
            'SELECT id, first_seen, last_seen FROM asset_address_networks
             WHERE asset_id = :asset_id AND address = :address AND network_id = :network_id'
        );
        $select->execute(['asset_id' => $assetId, 'address' => $address, 'network_id' => $networkId]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $insert = $pdo->prepare(
                'INSERT INTO asset_address_networks (asset_id, address, network_id, first_seen, last_seen)
                 VALUES (:asset_id, :address, :network_id, :first_seen, :last_seen)'
            );
            $insert->execute([
                'asset_id' => $assetId,
                'address' => $address,
                'network_id' => $networkId,
                'first_seen' => $seenAt,
                'last_seen' => $seenAt,
            ]);
            return;
        }
        $this->widenWindow(
            $pdo,
            'asset_address_networks',
            (int) $row['id'],
            $this->stamp((string) $row['first_seen']),
            $this->stamp((string) $row['last_seen']),
            $seenAt
        );
    }

    private function widenWindow(PDO $pdo, string $table, int $id, string $first, string $last, string $seenAt): void
    {
        if (!in_array($table, ['asset_addresses', 'asset_address_networks'], true)) {
            throw new ImportException('bad_csv', 'Refusing to update an unknown address table.');
        }
        $nextFirst = $seenAt < $first ? $seenAt : $first;
        $nextLast = $seenAt > $last ? $seenAt : $last;
        if ($nextFirst === $first && $nextLast === $last) {
            return;
        }
        $statement = $pdo->prepare('UPDATE ' . $table . ' SET first_seen = :first_seen, last_seen = :last_seen WHERE id = :id');
        $statement->execute(['first_seen' => $nextFirst, 'last_seen' => $nextLast, 'id' => $id]);
    }

    /**
     * @param array{scan_name:?string,policy:?string,scanner:?string,metadata_text:?string} $meta
     */
    private function insertScan(PDO $pdo, int $importFileId, string $name, string $started, array $meta, string $now): int
    {
        $statement = $pdo->prepare(
            'INSERT INTO scans (source, name, started_at, finished_at, policy, scanner, metadata_text, import_file_id, imported_at)
             VALUES (\'nessus\', :name, :started_at, NULL, :policy, :scanner, :metadata_text, :import_file_id, :imported_at)'
        );
        $statement->execute([
            'name' => substr($name, 0, 255),
            'started_at' => $started,
            'policy' => $meta['policy'],
            'scanner' => $meta['scanner'],
            'metadata_text' => $meta['metadata_text'],
            'import_file_id' => $importFileId,
            'imported_at' => $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $row
     */
    private function insertScanHost(PDO $pdo, int $scanId, int $assetId, ?int $networkId, array $row, string $observed): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO scan_hosts (scan_id, asset_id, network_id, reported_hostname, reported_address, observed_at)
             VALUES (:scan_id, :asset_id, :network_id, :reported_hostname, :reported_address, :observed_at)'
        );
        $statement->execute([
            'scan_id' => $scanId,
            'asset_id' => $assetId,
            'network_id' => $networkId,
            'reported_hostname' => $row['hostname'],
            'reported_address' => (string) $row['address'],
            'observed_at' => $observed,
        ]);
    }

    /**
     * @param list<string> $cves
     */
    private function pluginId(PDO $pdo, string $pluginId, string $name, array $cves): int
    {
        $select = $pdo->prepare('SELECT id FROM plugins WHERE source = \'nessus\' AND plugin_id = :plugin_id');
        $select->execute(['plugin_id' => $pluginId]);
        $existing = $select->fetchColumn();
        if ($existing === false) {
            $insert = $pdo->prepare('INSERT INTO plugins (source, plugin_id, name) VALUES (\'nessus\', :plugin_id, :name)');
            $insert->execute(['plugin_id' => $pluginId, 'name' => $name !== '' ? $name : $pluginId]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $id = (int) $existing;
        }
        foreach ($cves as $cve) {
            $ref = $pdo->prepare(
                'INSERT INTO vulnerability_references (plugin_row_id, cve)
                 SELECT :plugin_row_id, :cve
                 WHERE NOT EXISTS (
                    SELECT 1 FROM vulnerability_references WHERE plugin_row_id = :plugin_row_exists AND cve = :cve_exists
                 )'
            );
            $ref->execute([
                'plugin_row_id' => $id,
                'cve' => $cve,
                'plugin_row_exists' => $id,
                'cve_exists' => $cve,
            ]);
        }
        return $id;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function addObservation(
        PDO $pdo,
        int $assetId,
        int $pluginRowId,
        int $scanId,
        ?int $networkId,
        array $row,
        string $observed,
        string $importedAt,
    ): bool {
        $protocol = (string) $row['protocol'];
        $port = (string) ($row['port'] !== '' ? $row['port'] : '0');
        $select = $pdo->prepare(
            'SELECT id, first_seen, last_seen FROM findings
             WHERE asset_id = :asset_id AND plugin_row_id = :plugin_row_id AND protocol = :protocol AND port = :port'
        );
        $select->execute([
            'asset_id' => $assetId,
            'plugin_row_id' => $pluginRowId,
            'protocol' => $protocol,
            'port' => $port,
        ]);
        $finding = $select->fetch(PDO::FETCH_ASSOC);
        $created = false;
        if (!is_array($finding)) {
            $insert = $pdo->prepare(
                'INSERT INTO findings (asset_id, plugin_row_id, protocol, port, state, current_severity, first_seen, last_seen)
                 VALUES (:asset_id, :plugin_row_id, :protocol, :port, \'open\', :severity, :observed_at, :observed_at_last)'
            );
            $insert->execute([
                'asset_id' => $assetId,
                'plugin_row_id' => $pluginRowId,
                'protocol' => $protocol,
                'port' => $port,
                'severity' => (string) $row['severity'],
                'observed_at' => $observed,
                'observed_at_last' => $observed,
            ]);
            $findingId = (int) $pdo->lastInsertId();
            $created = true;
        } else {
            $findingId = (int) $finding['id'];
            $first = $this->stamp((string) $finding['first_seen']);
            $last = $this->stamp((string) $finding['last_seen']);
            $nextFirst = $observed < $first ? $observed : $first;
            $newer = $observed >= $last;
            $update = $pdo->prepare(
                'UPDATE findings
                 SET first_seen = :first_seen,
                     last_seen = :last_seen,
                     current_severity = :severity
                 WHERE id = :id'
            );
            $update->execute([
                'first_seen' => $nextFirst,
                'last_seen' => $newer ? $observed : $last,
                'severity' => $newer ? (string) $row['severity'] : $this->currentSeverity($pdo, $findingId),
                'id' => $findingId,
            ]);
        }
        $observation = $pdo->prepare(
            'INSERT INTO observations (
                finding_id, scan_id, network_id, observed_at, imported_at, severity, original_risk,
                cvss_score, cvss_version, synopsis, description, solution, see_also, plugin_output,
                protocol, port, reported_hostname, reported_address
             ) VALUES (
                :finding_id, :scan_id, :network_id, :observed_at, :imported_at, :severity, :original_risk,
                :cvss_score, :cvss_version, :synopsis, :description, :solution, :see_also, :plugin_output,
                :protocol, :port, :reported_hostname, :reported_address
             )'
        );
        $observation->execute([
            'finding_id' => $findingId,
            'scan_id' => $scanId,
            'network_id' => $networkId,
            'observed_at' => $observed,
            'imported_at' => $importedAt,
            'severity' => (string) $row['severity'],
            'original_risk' => $row['original_risk'],
            'cvss_score' => $row['cvss_score'],
            'cvss_version' => $row['cvss_version'],
            'synopsis' => $row['synopsis'],
            'description' => $row['description'],
            'solution' => $row['solution'],
            'see_also' => $row['see_also'],
            'plugin_output' => $row['plugin_output'],
            'protocol' => $protocol,
            'port' => $port,
            'reported_hostname' => $row['hostname'],
            'reported_address' => (string) $row['address'],
        ]);
        return $created;
    }

    private function currentSeverity(PDO $pdo, int $findingId): string
    {
        $statement = $pdo->prepare('SELECT current_severity FROM findings WHERE id = :id');
        $statement->execute(['id' => $findingId]);
        $value = $statement->fetchColumn();
        return is_string($value) ? $value : 'info';
    }

    private function stamp(string $value): string
    {
        return substr($value, 0, 19);
    }

    private function requireTimestamp(string $value): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$parsed instanceof \DateTimeImmutable || $parsed->format('Y-m-d H:i:s') !== $value) {
            $day = \DateTimeImmutable::createFromFormat('Y-m-d', $value, new \DateTimeZone('UTC'));
            if ($day instanceof \DateTimeImmutable && $day->format('Y-m-d') === $value) {
                return $value . ' 00:00:00';
            }
            throw new ImportException('missing_time', 'The scan timestamp is not a UTC time.');
        }
        return $value;
    }
}
