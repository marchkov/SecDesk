<?php

declare(strict_types=1);

return [
    'version' => 6,
    'name' => 'nessus_import',
    'sql' => [
        'CREATE TABLE networks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            label TEXT NOT NULL,
            label_key TEXT NOT NULL UNIQUE,
            vlan_id INTEGER NULL,
            cidr TEXT NULL,
            notes TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )',
        'CREATE TABLE assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            display_name TEXT NOT NULL,
            hostname TEXT NULL,
            hostname_key TEXT NULL,
            criticality TEXT NOT NULL DEFAULT \'unclassified\',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )',
        'CREATE UNIQUE INDEX idx_assets_hostname_key ON assets(hostname_key) WHERE hostname_key IS NOT NULL',
        'CREATE TABLE asset_addresses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            address TEXT NOT NULL,
            first_seen TEXT NOT NULL,
            last_seen TEXT NOT NULL,
            UNIQUE (asset_id, address),
            FOREIGN KEY (asset_id) REFERENCES assets(id)
        )',
        'CREATE INDEX idx_asset_addresses_address ON asset_addresses(address)',
        'CREATE TABLE asset_address_networks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            address TEXT NOT NULL,
            network_id INTEGER NOT NULL,
            first_seen TEXT NOT NULL,
            last_seen TEXT NOT NULL,
            UNIQUE (asset_id, address, network_id),
            FOREIGN KEY (asset_id) REFERENCES assets(id),
            FOREIGN KEY (network_id) REFERENCES networks(id)
        )',
        'CREATE INDEX idx_asset_address_networks_lookup ON asset_address_networks(network_id, address)',
        'CREATE TABLE asset_identities (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            source TEXT NOT NULL,
            identity_kind TEXT NOT NULL,
            identity_key TEXT NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE (source, identity_kind, identity_key),
            FOREIGN KEY (asset_id) REFERENCES assets(id)
        )',
        'CREATE INDEX idx_asset_identities_asset ON asset_identities(asset_id)',
        'CREATE TABLE import_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            status TEXT NOT NULL,
            created_at TEXT NOT NULL,
            finished_at TEXT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id)
        )',
        'CREATE TABLE import_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            batch_id INTEGER NOT NULL,
            original_filename TEXT NOT NULL,
            stored_name TEXT NULL,
            byte_size INTEGER NOT NULL,
            content_sha256 TEXT NOT NULL,
            status TEXT NOT NULL,
            row_count INTEGER NOT NULL DEFAULT 0,
            host_count INTEGER NOT NULL DEFAULT 0,
            error_summary TEXT NULL,
            retain_original INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            FOREIGN KEY (batch_id) REFERENCES import_batches(id)
        )',
        'CREATE INDEX idx_import_files_batch ON import_files(batch_id)',
        'CREATE TABLE imported_file_digests (
            content_sha256 TEXT NOT NULL PRIMARY KEY,
            import_file_id INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (import_file_id) REFERENCES import_files(id)
        )',
        'CREATE TABLE import_previews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL,
            created_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id)
        )',
        'CREATE TABLE import_preview_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            preview_id INTEGER NOT NULL,
            stored_name TEXT NOT NULL,
            original_filename TEXT NOT NULL,
            byte_size INTEGER NOT NULL,
            content_sha256 TEXT NOT NULL,
            summary_json TEXT NOT NULL,
            FOREIGN KEY (preview_id) REFERENCES import_previews(id)
        )',
        'CREATE TABLE plugins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source TEXT NOT NULL,
            plugin_id TEXT NOT NULL,
            name TEXT NOT NULL,
            UNIQUE (source, plugin_id)
        )',
        'CREATE TABLE vulnerability_references (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            plugin_row_id INTEGER NOT NULL,
            cve TEXT NOT NULL,
            UNIQUE (plugin_row_id, cve),
            FOREIGN KEY (plugin_row_id) REFERENCES plugins(id)
        )',
        'CREATE TABLE scans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source TEXT NOT NULL,
            name TEXT NOT NULL,
            started_at TEXT NULL,
            finished_at TEXT NULL,
            policy TEXT NULL,
            scanner TEXT NULL,
            metadata_text TEXT NULL,
            import_file_id INTEGER NULL,
            imported_at TEXT NOT NULL,
            FOREIGN KEY (import_file_id) REFERENCES import_files(id)
        )',
        'CREATE INDEX idx_scans_started ON scans(started_at)',
        'CREATE TABLE scan_hosts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scan_id INTEGER NOT NULL,
            asset_id INTEGER NOT NULL,
            network_id INTEGER NULL,
            reported_hostname TEXT NULL,
            reported_address TEXT NOT NULL,
            observed_at TEXT NOT NULL,
            FOREIGN KEY (scan_id) REFERENCES scans(id),
            FOREIGN KEY (asset_id) REFERENCES assets(id),
            FOREIGN KEY (network_id) REFERENCES networks(id)
        )',
        'CREATE INDEX idx_scan_hosts_asset ON scan_hosts(asset_id)',
        'CREATE TABLE findings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asset_id INTEGER NOT NULL,
            plugin_row_id INTEGER NOT NULL,
            protocol TEXT NOT NULL,
            port TEXT NOT NULL,
            state TEXT NOT NULL DEFAULT \'open\',
            current_severity TEXT NOT NULL,
            first_seen TEXT NOT NULL,
            last_seen TEXT NOT NULL,
            UNIQUE (asset_id, plugin_row_id, protocol, port),
            FOREIGN KEY (asset_id) REFERENCES assets(id),
            FOREIGN KEY (plugin_row_id) REFERENCES plugins(id)
        )',
        'CREATE INDEX idx_findings_severity ON findings(current_severity)',
        'CREATE INDEX idx_findings_last_seen ON findings(last_seen)',
        'CREATE TABLE observations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            finding_id INTEGER NOT NULL,
            scan_id INTEGER NOT NULL,
            network_id INTEGER NULL,
            observed_at TEXT NOT NULL,
            imported_at TEXT NOT NULL,
            severity TEXT NOT NULL,
            original_risk TEXT NULL,
            cvss_score TEXT NULL,
            cvss_version TEXT NULL,
            synopsis TEXT NULL,
            description TEXT NULL,
            solution TEXT NULL,
            see_also TEXT NULL,
            plugin_output TEXT NULL,
            protocol TEXT NOT NULL,
            port TEXT NOT NULL,
            reported_hostname TEXT NULL,
            reported_address TEXT NOT NULL,
            FOREIGN KEY (finding_id) REFERENCES findings(id),
            FOREIGN KEY (scan_id) REFERENCES scans(id),
            FOREIGN KEY (network_id) REFERENCES networks(id)
        )',
        'CREATE INDEX idx_observations_finding_time ON observations(finding_id, observed_at)',
        'CREATE INDEX idx_observations_network ON observations(network_id)',
        'CREATE INDEX idx_observations_observed ON observations(observed_at)',
    ],
];
