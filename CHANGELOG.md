# Changelog

## 0.2.0-alpha.1 — 2026-12-04

Practical acceptance of commit `3985dbd` is recorded in STATUS.md. This version is not merged and not published.

### Added
- Nessus CSV import for v0.2.0-alpha.1: multi-file upload, per-file preview, VLAN suggestion, and one transaction per accepted file.
- Import recognizes `Scan Start Date`, including a numeric UTC offset, and shows that time in the application timezone.
- Administration → Settings → Import exposes batch, size, row, host, and preview limits. The import page shows the effective PHP-capped values.
- Drag-and-drop CSV selection, native date and time fields, sticky navigation, local Lucide icons, dashboard severity and network charts, and shared table pagination.
- Dashboard, Networks, Hosts, Vulnerabilities, and Scans views with severity counts, filters, and finding history.
- Schema 6 on SQLite and MariaDB for networks, assets, scans, findings, and observations. Schema 7 stores the preferred page size.
- MIT License for SecDesk (`LICENSE`), Bootstrap vendor license file, and `THIRD_PARTY_NOTICES.md`. Portable packages require `LICENSE`.

### Changed
- Asset tables, filters, and host pages show one label: the stored hostname or FQDN, otherwise one unambiguous NetBIOS computer name, otherwise the IP. NetBIOS stays a display fallback.
- Human-readable times use `Y-m-d H:i` in the application timezone. Stored timestamps, comparisons, filters, and exports keep full UTC precision.
- The signed-in layout uses 95% of the viewport, matching the navigation bar. Login and installation stay narrow. Table headers stay in the table instead of overlapping the first row.
- `composer.json` license is MIT. README documents the license and third-party notices.
- The default import batch size is 100 files. Duplicate-only batches are Skipped. A mix of imported files and duplicates is Completed with skipped files. The application timezone defaults to Europe/Prague. Database timestamps stay UTC.
- Main navigation uses a 95% bar: Dashboard, Networks, Hosts, Vulnerabilities, Scans, and Import stay primary. Users, Settings, Database, Updates, and Audit are under Administration. Profile and Logout are under the user menu. Language, theme, the active section, and a collapsed menu are preserved.
- An upgrade creates or repairs new directories so the runtime user can traverse them. `mkdir` no longer leaves umask `0700` directories, and enforcing SELinux copies the parent label onto those paths.

### Fixed
- Networks, Hosts, Vulnerabilities, Scans, and Import no longer fail after an upgrade from schema 5 when the new view directories were not group-traversable. An unexpected failure is no longer reported as "Access denied." Authorization failures stay HTTP 403.
- Rows per page submits from `app.js`. The control no longer depends on an inline handler blocked by Content Security Policy.
- A mixed drop of CSV, PDF, and HTML keeps the CSV files and skips the rest. Batch limits count the CSV files.
- Different host start times in one Nessus report set the scan start to the earliest time and keep each host time. A real contradiction still requires an explicit choice. Every preview states whether the time was detected, derived, missing, conflicting, or typed.
- Plugin 12053, 46180, and 10150 can name an IP-only host. The asset id is kept, aliases stay searchable, and a conflicting name is not overwritten.

### Security
- Previews stay outside `public/` and belong to the signed-in user. Acceptance rechecks permission, CSRF, file hash, and options.
- Original CSVs are retained outside the web root unless the operator opts out. Duplicate file hashes cannot commit twice.
- Imported text is escaped. Import commits pause while updater maintenance is on.

### Limitations
- The same NetBIOS computer name cannot be stored for two assets. The identity key is unique per source and kind, so the second device stays separate and shows its IP.
- Manual display-name overrides are not implemented.
- Table headers are intentionally ordinary. They are not sticky.
- Import processing remains synchronous.
- On Windows, the updater directory-mode tests and `ConcurrentLastAdminTest` still fail for local PHP process reasons. Linux CI is the verification for those tests.
- A native updater transition from this accepted build to the next version has not been practically tested. The Oracle deployment was reconciled manually.

## 0.1.0-alpha.3 — 2026-12-03

### Added
- Release Management & Updater: online private GitHub Releases and offline packages with shared SHA-256 + Ed25519 verification.
- Privileged CLI `bin/update.php` (`status`, `check`, `prepare`, `apply`, `rollback --confirm`, `recover`) and standalone `bin/update-recover.php`.
- Admin → Updates (check/import/prepare only; CSRF + `admin.updates.manage`); web status mirror is not authoritative.
- Deploy-owned `var/secdesk-update` workspace (lock, journal, recovery, trusted staging) separate from web inbox.
- Backup/maintenance/rollback/health-check pipeline; configuration migrator preserving operator settings.
- Migration `005_update_management`; signing tooling `bin/sign-release-bundle.php`; `docs/updater.md`.

### Security
- Tokens/private keys never in browser, logs, audit, or packages; CLI copies inbox packages to exclusive trusted staging and re-verifies those bytes; ZIP traversal/symlink/exact-inventory guards.
- One exclusive lock across apply and automatic rollback; durable recovery journal; status is read-only; SQLite `VACUUM INTO` only; MariaDB native dump/restore.

### Changed
- Privileged apply blocked for merge until review of trust-boundary fixes on PR #4.
- Second review: pre-provisioned WriterGate (runtime read-only shared), authoritative privileged maintenance only, single recovery engine with MariaDB support, health checks under runtime identity, dual-identity Linux CI.
- Third review: refuse runtime-writable ancestors (aaPanel containment docs; no auto-chmod of shared parents); writers.lock 0640 with fail-closed missing/symlink/inaccessible; reject group-write on privileged tools/state; identity tests assert real int exit codes and HTTP probes.
- Dual-identity layout: deploy:runtime ownership with group-read code/config and group-write storage; no world-readable config fallback; privileged_root/storage setgid for group inheritance.
- Final stabilization: backup all updater-managed paths including `resources/`; containment before apply mutations; supplementary groups + ACL awareness; MariaDB updater gated until verified; disposable SQLite UAT fixture script.
- Health checks: `assertReady()` executes `--ready` and verifies effective runtime UID; AlmaLinux scoped sudoers + absolute `health_check_php`; reject setuid runners; validate helper ownership/ancestors; never substitute deploy identity.
- Recovery backups: exclude ephemeral storage (PHP sessions/tmp/cache/updates/install); fail closed on unreadable persistent files; recovery dirs/files `0700`/`0600` deploy-private; incomplete points quarantined as `rp-*.failed`.
- Rollback restores captured filesystem metadata/ACLs, requires runtime health check before success, and syncs the Admin status mirror (`rolled_back`).
- Rollback removes introduced release files including hidden markers under `resources/update/`; protected recovery tools are retained.
- Rollback restores the previous installed release inventory, including removing `installed-inventory.json` when the pre-update tree had none. Stale and legacy recovery inventories cannot keep files that were not in the backup. Manual rollback, automatic rollback, and crash recovery share that path.
- Disposable updater UAT can build a signed health-failure package and interrupt apply only after a recovery point exists (`docs/updater-uat.md`).
- Clean AlmaLinux 10 install with Caddy, PHP-FPM 8.5, SQLite, and SELinux enforcing is documented in `docs/deployment-almalinux.md`. The release ZIP has no Git metadata and no Composer dev dependencies.
- AlmaLinux procedure after the accepted install: restrictive modes immediately after unzip; Caddy read/traverse ACL on `public/` only; installer limited to a trusted client until the lock exists; temporary PHP-FPM write on `config/` with modes and SELinux labels restored afterward; absolute `update.privileged_root`; readiness and verification sudoers patterns instead of an argument wildcard; two ondemand PHP-FPM workers on a 1 GB VPS; PHP version exposure disabled.

### Notes
- Owner accepted a clean ZIP deployment on Oracle Cloud Always Free (AlmaLinux 10.3, PHP 8.5.13, Caddy 2.10.2, SQLite 3.46.1, SELinux Enforcing, public HTTPS, separate deploy and PHP-FPM identities, schema 5). Accepted checks: ZIP deploy, artifact and package SHA-256, installer and administrator login, configuration and runtime filesystem isolation, SQLite integrity, no observed AVC denials during tested operations, updater provisioning, runtime readiness, health check 8/8, restricted sudoers, and HTTP protection of config and storage.
- Resource figures from that host (949 MiB RAM, 476 MiB available after install, 1.7 MiB swap, about 1.8 MiB application footprint) are a baseline, not a production sizing requirement.
- Online updates stay disabled by default.
- Not manually passed, by owner decision: two consecutive Apply → Rollback cycles, automatic rollback after post-mutation health failure, and crash recovery after interrupted mutation. Those paths have automated regression coverage only.
- MariaDB updater apply/rollback stays gated.
- The pre-release manifest signature is from the release-package job's ephemeral Ed25519 key. The private key is discarded. `ci-release.pub` verifies that build only and is not the host update key. Online updates stay disabled.

## 0.1.0-alpha.2 — 2026-12-02

### Added
- Centralized `ClientIpResolver` with mutually exclusive profiles: `direct` (default), `cloudflare`, `generic_proxy`, `mod_remoteip`; trusted proxy IPv4/IPv6 CIDR matching; validated single-value header parsing and XFF chain walking.
- Structured `auth.session_invalidated` audit events with reason codes (never logs raw session IDs/tokens).
- Private-deployment-first documentation: LAN/VPN direct HTTPS primary; reverse proxy and Cloudflare optional; internal CA; no CDN/telemetry; future online/offline updater constraints.
- aaPanel `public/.user.ini` `open_basedir` correction guidance; manual `docs/upgrade.md` for alpha.1 → alpha.2 without replacing config/storage.
- Admin → Database shows application version from `config.app.version` for upgrade verification.

### Changed
- Default client IP profile is `direct` (`REMOTE_ADDR` only). Cloudflare uses `CF-Connecting-IP` only; generic proxy never trusts CF headers.
- Authentication, session binding, audit `ip_address`, and login rate limiting use the resolved client IP consistently.
- `session_bind_ip` remains independently configurable and now binds to the resolved client IP (stable behind rotating Cloudflare edges when that optional path is configured).
- Architecture / requirements / security / deployment docs reoriented to private corporate deployment (no public inbound Internet required).
- Release packaging excludes host-managed `.user.ini` files.

### Notes
- Owner UAT accepted on PHP 8.5 / Apache / aaPanel / SQLite (login, sessions, version, users, audit, client IP, locale/theme, logout/login).

## 0.1.0-alpha.1 — 2026-12-02

Technical pre-release of the Foundation milestone. Production acceptance / manual UAT remain pending.

### Fixed
- Distribution ZIP packaging now always uses forward-slash entry paths (portable for Linux `unzip`); reusable `bin/build-release-package.php` plus GitHub Actions Linux extraction verification. Release assets for `v0.1.0-alpha.1` were rebuilt.
- Foundation review (PR #2): installer SQLite probe no longer creates the target DB; session-bound installer state; hashed admin passwords; stable flock; atomic last-admin protection; HTTPS fail-closed with explicit trusted proxies; portable login-attempt PDO placeholders; body-only secrets/CSRF; hashed session IDs; per-user theme preferences; migration checksum verification.
- Final review: destructive MariaDB tests require disposable `secdesk_test`/`secdesk_ci` DB + dedicated user + explicit opt-in; per-user locale switcher; independent theme/locale updates; authenticated `theme-boot` lock; username `utf8mb4_bin` parity; HTTPS-required setup secrets unless explicitly allowed; session `user_id` ownership; SQLite symlink rejection.
- Targeted security: PDO options merged with `array_replace` (integer `PDO::ATTR_*` keys preserved); remote MariaDB forces certificate verification and verifies negotiated TLS; installer requires HTTPS before any credential UI including the setup token; empty/HTTP application URLs no longer silently disable production HTTPS cookie policy.

### Changed
- CI quality matrix now runs on PHP 8.4 and PHP 8.5 (full SQLite + MariaDB suite on both); minimum supported PHP remains 8.4.
- MariaDB PDO TLS options use `Pdo\Mysql::ATTR_*` to avoid PHP 8.5 deprecation of `PDO::MYSQL_ATTR_*`.
- Default application theme is now Dark (Bootstrap 5.3 `data-bs-theme`), including installer and login.
- Theme and language switchers available before and after login; per-user preferences; administrator defaults remain in settings.
- Reduced custom CSS to neutral Bootstrap-based styling (no gradient backgrounds).
- Production HTTPS/session Secure cookies fail closed (no silent downgrade).

### Added
- 0.1.0-alpha.1 Foundation: web installer, local authentication, RBAC, admin user/settings/audit/database pages.
- Paired SQLite/MariaDB foundation migrations, MigrationManager, dialect adapters, MariaDB TLS/DSN validation.
- Migration `002_default_dark_theme` (insert-if-missing; preserves explicit preferences).
- Migration `003_user_preferences` (`preferred_theme` / `preferred_locale`).
- Migration `004_username_binary_parity` (MariaDB `utf8mb4_bin` for `username_normalized`).
- Czech/English localization and light/dark themes with persistent preferences.
- Docs: `docs/installation.md`, `docs/authentication.md`, `docs/deployment.md`.

### Notes
- No Nessus import, Wazuh, portable database wizard, or in-app updater yet.
- Distribution package ships Composer production dependencies (`--no-dev`, optimized autoload).
