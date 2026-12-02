# Database design
SQLite default, MariaDB first-class. PDO repositories; common SQL where possible and explicit dialect adapters for identity, upserts, DDL, pagination/collation differences. Separate migrations with common logical version. UTC timestamps, UTF-8/utf8mb4, explicit booleans, validated string enums; avoid vendor-only JSON queries. SQLite local filesystem, WAL, foreign_keys ON, busy_timeout, synchronous FULL; updater backups use `VACUUM INTO` (no live-file-copy) and exclude DB/WAL/SHM from storage zips. MariaDB InnoDB and foreign keys; updater backups use `mariadb-dump --single-transaction` and restore via client `--one-database` after dropping base tables in the dedicated SecDesk database only.
## Schema versions
- **1 `foundation`**: `schema_migrations`, `users`, `user_sessions`, `settings`, `audit_log`, `login_attempts`.
- **2 `default_dark_theme`**: insert-if-missing `settings.app.theme=dark` (does not overwrite explicit light/dark values).
- **3 `user_preferences`**: nullable `users.preferred_theme` / `users.preferred_locale` for per-user UI preferences (separate from administrator defaults).
- **4 `username_binary_parity`**: MariaDB `username_normalized` uses `utf8mb4_bin` so accent-sensitive uniqueness matches SQLite; SQLite records a matching logical version.
- **5 `update_management`**: `update_runs` and `update_checks` for updater history and last online/offline check metadata (no secrets).

Username uniqueness uses `username_normalized` (trim + Unicode lowercase; diacritics preserved — `Novak` ≠ `Novák`) on both engines. Users are deactivated, not physically deleted, to preserve audit identity. Applied migration checksums are verified on every migrate; gaps/unknown versions/duplicates fail closed.
## Logical model (later milestones)
networks, assets, asset_identities, asset_addresses, groups/tags and joins, sources, source_connections, sync_runs, campaigns, scans, scan_hosts, plugins/plugin_versions, vulnerabilities, vulnerability_references, findings, observations, finding_sources/correlation links, tasks and joins, software_inventory, attachments.
Nessus finding identity initially scope + asset + plugin ID + protocol + port; retain multiple distinct evidence rows, no destructive deduplication. Wazuh identity includes source instance, agent, CVE and package identity. Keep historical severity/description/version/evidence and provenance. Index foreign keys and filter/sort fields. Do not treat IP as global identity.
## Portability
Versioned ZIP manifest + per-table JSONL + attachments + checksums remains planned for 0.6.0. Foundation schema keeps stable integer IDs and UTC timestamps to support future export/import. Exclude active sessions and plaintext secrets from portable archives.
