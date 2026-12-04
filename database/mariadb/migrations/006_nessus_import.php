<?php

declare(strict_types=1);

return [
    'version' => 6,
    'name' => 'nessus_import',
    'sql' => [
        'CREATE TABLE networks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            label VARCHAR(255) NOT NULL,
            label_key VARCHAR(191) NOT NULL,
            vlan_id INT NULL,
            cidr VARCHAR(64) NULL,
            notes TEXT NULL,
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_networks_label_key (label_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE assets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            display_name VARCHAR(255) NOT NULL,
            hostname VARCHAR(255) NULL,
            hostname_key VARCHAR(191) NULL,
            criticality VARCHAR(32) NOT NULL DEFAULT \'unclassified\',
            created_at DATETIME(6) NOT NULL,
            updated_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_assets_hostname_key (hostname_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE asset_addresses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            asset_id BIGINT UNSIGNED NOT NULL,
            address VARCHAR(64) NOT NULL,
            first_seen DATETIME(6) NOT NULL,
            last_seen DATETIME(6) NOT NULL,
            UNIQUE KEY uq_asset_address (asset_id, address),
            KEY idx_asset_addresses_address (address),
            CONSTRAINT fk_asset_addresses_asset FOREIGN KEY (asset_id) REFERENCES assets(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE asset_address_networks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            asset_id BIGINT UNSIGNED NOT NULL,
            address VARCHAR(64) NOT NULL,
            network_id BIGINT UNSIGNED NOT NULL,
            first_seen DATETIME(6) NOT NULL,
            last_seen DATETIME(6) NOT NULL,
            UNIQUE KEY uq_asset_address_network (asset_id, address, network_id),
            KEY idx_asset_address_networks_lookup (network_id, address),
            CONSTRAINT fk_aan_asset FOREIGN KEY (asset_id) REFERENCES assets(id),
            CONSTRAINT fk_aan_network FOREIGN KEY (network_id) REFERENCES networks(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE asset_identities (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            asset_id BIGINT UNSIGNED NOT NULL,
            source VARCHAR(32) NOT NULL,
            identity_kind VARCHAR(64) NOT NULL,
            identity_key VARCHAR(255) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_asset_identity (source, identity_kind, identity_key),
            KEY idx_asset_identities_asset (asset_id),
            CONSTRAINT fk_asset_identities_asset FOREIGN KEY (asset_id) REFERENCES assets(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE import_batches (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            status VARCHAR(32) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            finished_at DATETIME(6) NULL,
            CONSTRAINT fk_import_batches_user FOREIGN KEY (user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE import_files (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            batch_id BIGINT UNSIGNED NOT NULL,
            original_filename VARCHAR(255) NOT NULL,
            stored_name VARCHAR(64) NULL,
            byte_size BIGINT UNSIGNED NOT NULL,
            content_sha256 CHAR(64) NOT NULL,
            status VARCHAR(32) NOT NULL,
            row_count INT NOT NULL DEFAULT 0,
            host_count INT NOT NULL DEFAULT 0,
            error_summary TEXT NULL,
            retain_original TINYINT NOT NULL DEFAULT 1,
            created_at DATETIME(6) NOT NULL,
            KEY idx_import_files_batch (batch_id),
            CONSTRAINT fk_import_files_batch FOREIGN KEY (batch_id) REFERENCES import_batches(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE imported_file_digests (
            content_sha256 CHAR(64) NOT NULL PRIMARY KEY,
            import_file_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL,
            CONSTRAINT fk_imported_digests_file FOREIGN KEY (import_file_id) REFERENCES import_files(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE import_previews (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token CHAR(32) NOT NULL,
            status VARCHAR(32) NOT NULL,
            created_at DATETIME(6) NOT NULL,
            expires_at DATETIME(6) NOT NULL,
            UNIQUE KEY uq_import_previews_token (token),
            CONSTRAINT fk_import_previews_user FOREIGN KEY (user_id) REFERENCES users(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE import_preview_files (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            preview_id BIGINT UNSIGNED NOT NULL,
            stored_name VARCHAR(64) NOT NULL,
            original_filename VARCHAR(255) NOT NULL,
            byte_size BIGINT UNSIGNED NOT NULL,
            content_sha256 CHAR(64) NOT NULL,
            summary_json MEDIUMTEXT NOT NULL,
            CONSTRAINT fk_import_preview_files_preview FOREIGN KEY (preview_id) REFERENCES import_previews(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE plugins (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source VARCHAR(32) NOT NULL,
            plugin_id VARCHAR(32) NOT NULL,
            name VARCHAR(512) NOT NULL,
            UNIQUE KEY uq_plugins_source (source, plugin_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE vulnerability_references (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            plugin_row_id BIGINT UNSIGNED NOT NULL,
            cve VARCHAR(32) NOT NULL,
            UNIQUE KEY uq_vuln_ref (plugin_row_id, cve),
            CONSTRAINT fk_vuln_ref_plugin FOREIGN KEY (plugin_row_id) REFERENCES plugins(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE scans (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            source VARCHAR(32) NOT NULL,
            name VARCHAR(255) NOT NULL,
            started_at DATETIME(6) NULL,
            finished_at DATETIME(6) NULL,
            policy VARCHAR(255) NULL,
            scanner VARCHAR(255) NULL,
            metadata_text MEDIUMTEXT NULL,
            import_file_id BIGINT UNSIGNED NULL,
            imported_at DATETIME(6) NOT NULL,
            KEY idx_scans_started (started_at),
            CONSTRAINT fk_scans_import_file FOREIGN KEY (import_file_id) REFERENCES import_files(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE scan_hosts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            scan_id BIGINT UNSIGNED NOT NULL,
            asset_id BIGINT UNSIGNED NOT NULL,
            network_id BIGINT UNSIGNED NULL,
            reported_hostname VARCHAR(255) NULL,
            reported_address VARCHAR(64) NOT NULL,
            observed_at DATETIME(6) NOT NULL,
            KEY idx_scan_hosts_asset (asset_id),
            CONSTRAINT fk_scan_hosts_scan FOREIGN KEY (scan_id) REFERENCES scans(id),
            CONSTRAINT fk_scan_hosts_asset FOREIGN KEY (asset_id) REFERENCES assets(id),
            CONSTRAINT fk_scan_hosts_network FOREIGN KEY (network_id) REFERENCES networks(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE findings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            asset_id BIGINT UNSIGNED NOT NULL,
            plugin_row_id BIGINT UNSIGNED NOT NULL,
            protocol VARCHAR(32) NOT NULL,
            port VARCHAR(32) NOT NULL,
            state VARCHAR(32) NOT NULL DEFAULT \'open\',
            current_severity VARCHAR(16) NOT NULL,
            first_seen DATETIME(6) NOT NULL,
            last_seen DATETIME(6) NOT NULL,
            UNIQUE KEY uq_findings_identity (asset_id, plugin_row_id, protocol, port),
            KEY idx_findings_severity (current_severity),
            KEY idx_findings_last_seen (last_seen),
            CONSTRAINT fk_findings_asset FOREIGN KEY (asset_id) REFERENCES assets(id),
            CONSTRAINT fk_findings_plugin FOREIGN KEY (plugin_row_id) REFERENCES plugins(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE observations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            finding_id BIGINT UNSIGNED NOT NULL,
            scan_id BIGINT UNSIGNED NOT NULL,
            network_id BIGINT UNSIGNED NULL,
            observed_at DATETIME(6) NOT NULL,
            imported_at DATETIME(6) NOT NULL,
            severity VARCHAR(16) NOT NULL,
            original_risk VARCHAR(32) NULL,
            cvss_score VARCHAR(16) NULL,
            cvss_version VARCHAR(16) NULL,
            synopsis TEXT NULL,
            description MEDIUMTEXT NULL,
            solution MEDIUMTEXT NULL,
            see_also TEXT NULL,
            plugin_output MEDIUMTEXT NULL,
            protocol VARCHAR(32) NOT NULL,
            port VARCHAR(32) NOT NULL,
            reported_hostname VARCHAR(255) NULL,
            reported_address VARCHAR(64) NOT NULL,
            KEY idx_observations_finding_time (finding_id, observed_at),
            KEY idx_observations_network (network_id),
            KEY idx_observations_observed (observed_at),
            CONSTRAINT fk_observations_finding FOREIGN KEY (finding_id) REFERENCES findings(id),
            CONSTRAINT fk_observations_scan FOREIGN KEY (scan_id) REFERENCES scans(id),
            CONSTRAINT fk_observations_network FOREIGN KEY (network_id) REFERENCES networks(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ],
];
