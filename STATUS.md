# Current status
Date: 2026-12-04
Current phase: 0.2.0 Nessus Import — **v0.2.0-alpha.1** on `feature/nessus-import`, PR #5.
Latest focus: release preparation. Practical acceptance of application commit `3985dbd80cb45526ed65bed481c22f311d59d17b` is recorded below. Version remains 0.2.0-alpha.1. Schema remains 7. Not merged and not published.

## 0.1.0-alpha.2
Owner UAT accepted (PHP 8.5 / Apache / aaPanel / SQLite). Release: https://github.com/marchkov/SecDesk/releases/tag/v0.1.0-alpha.2

## 0.1.0-alpha.3
### Implemented
- Dual-identity deploy:runtime FS model (no world a+/0777; config 0640 group-read).
- Ancestors effectively writable by runtime refused (owner/group/supplementary groups/ACL write; sticky `/tmp` exception).
- Containment validated before privileged apply mutations; provision required before apply.
- Recovery backup includes every updater-managed path (incl. `resources/`, docs, top-level docs, `config.example.php`).
- `resources/` in managed release inventory + portable package builder.
- Front-controller (`public/index.php`) maintenance behavior covered by PHPUnit.
- MariaDB apply/rollback disabled until verified (`SECDESK_ALLOW_MARIADB_UPDATE=1` override).
- Disposable SQLite UAT: `bin/uat-prepare-disposable-update.php` + `docs/updater-uat.md`.
- Health-check `assertReady()` executes `--ready` and verifies effective runtime UID; AlmaLinux uses narrowly scoped sudoers + `health_check_php`; setuid runners rejected.
- `StorageBackupPolicy`: exclude sessions/tmp/cache/updates/install from `storage.zip`; unreadable persistent fails closed; recovery artifacts deploy-private; `rp-*.failed` quarantine.
- Rollback restores `fs_metadata` (mode/owner/ACL); health-check as runtime before success; journal+web mirror stay in sync; failure → `manual_recovery`.
- Introduced-file cleanup removes hidden release markers (e.g. `resources/update/.uat-release-marker`); never unlinks protected update tools.
- Rollback, automatic rollback, and crash recovery restore `installed-inventory.json` from the recovery snapshot, or remove it when the file was absent. Stale snapshot and legacy `previous_files` entries are trusted only when `application.zip` restored matching bytes. Inventory publish is atomic and fail-closed. A `committing` crash publishes `incoming_files` before `succeeded`.
- Disposable UAT: signed `0.1.0-alpha.4` success package, signed `0.1.0-alpha.5` post-mutation health-failure package, and `bin/uat-interrupt-apply.php` (waits for a real mutation phase and recovery point; not in the release ZIP).
- Clean AlmaLinux 10 deployment procedure: `docs/deployment-almalinux.md`.

### Accepted deployment
Owner decision, 2026-12-03. Environment: AlmaLinux 10.3, x86_64, Oracle Cloud Always Free; PHP 8.5.13; Caddy 2.10.2; SQLite 3.46.1; SELinux Enforcing; public HTTPS with Let's Encrypt; separate deployment and PHP-FPM identities. The tree was installed from the GitHub Actions release ZIP. The host had no Git clone, Composer installation, or development tools.

Accepted results:

- Clean ZIP deployment: PASS.
- Artifact and package SHA-256 verification: PASS.
- Web installer and administrator login: PASS.
- Configuration and runtime filesystem isolation: PASS.
- SQLite integrity check: PASS.
- SELinux Enforcing, no observed AVC denials during tested operations: PASS.
- Updater provisioning: PASS.
- Runtime readiness: PASS.
- Full runtime health check: 8/8 PASS.
- Restricted sudoers: PASS.
- HTTP protected-resource checks: PASS.
- Database schema version: 5.

Resource baseline, not a production sizing requirement: total RAM 949 MiB; available RAM after installation 476 MiB; swap usage 1.7 MiB; application footprint approximately 1.8 MiB.

The accepted procedure is in `docs/deployment-almalinux.md`: restrictive modes immediately after unzip; Caddy ACL on `public/` only; installer limited to a trusted client address until the lock exists; `config/` writable by PHP-FPM only during the wizard, then modes and SELinux labels restored; `update.privileged_root` is the absolute path `/opt/secdesk/var/secdesk-update`; sudoers allows the readiness command and the version-plus-schema verification command, not an unrestricted argument wildcard; two ondemand PHP-FPM workers on a 1 GB VPS; `expose_php` off. `update.online_enabled` stays false.

### Excluded from this release gate
By project owner decision, these additional manual Proxmox scenarios are not part of the alpha.3 gate and are not reported as manually passed. Automated regression coverage exists. Final manual infrastructure UAT on the latest HEAD was not completed:

- Two consecutive Apply → Rollback cycles.
- Automatic rollback after post-mutation health failure.
- Crash recovery after interrupted mutation.

MariaDB apply/rollback remains disabled until a disposable MariaDB verification. Online updates remain disabled by default.

### Verified in CI
Linux CI on the release commit (PHP 8.4, PHP 8.5, SQLite, MariaDB, portable release package) is required before merge. Run URLs and the published ZIP SHA-256 are in the GitHub pre-release `v0.1.0-alpha.3` notes. The attached manifest signature uses the release-package job's ephemeral Ed25519 key; `ci-release.pub` verifies that build only. It is not installed as the host update key. Online updates stay disabled.

## 0.2.0-alpha.1
### Implemented
- Schema 6 on SQLite and MariaDB: networks, assets, address history, source identities, scans, findings, observations, and import preview/acceptance tables.
- Streaming Nessus CSV parser and canonical import. IP-only hosts match inside one confirmed network. Conflicting hostname, address, or network evidence waits for an operator choice. `first_seen`, `last_seen`, and current severity follow observation time.
- Multi-file preview outside `public/`, bound to the signed-in user. Each accepted file is its own transaction. Originals are retained under `storage/imports/` unless the operator opts out.
- Dashboard, Networks, Hosts, Vulnerabilities, Scans, and Import. Czech and English, dark and light, existing roles. Info is excluded until the filter includes it.
- MIT License (`LICENSE`, Copyright (c) 2026 Denis Marchkov), README badge and license section, `composer.json` `"license": "MIT"`, Bootstrap vendor LICENSE, `THIRD_PARTY_NOTICES.md`. Portable packages require `LICENSE` and include third-party notices. Historical release assets were not modified.
- Not in this version: remediation, scan comparison, Wazuh, HTML/PDF parsing, LDAP, and online updater activation.

### Verified locally
PHP 8.5.1. PHPStan reports no errors. PHPCS reports no errors. `NessusImportTest`, `MigrationManagerTest`, `FoundationHttpTest`, and `ConcurrentLastAdminTest` passed on SQLite (124 assertions in that run). MariaDB was not configured locally, so those cases were skipped. A disposable local server showed the dashboard, finding list and detail, host, scan history, import form, and VLAN page in Czech and English and in both themes. The plugin name `Example <script>` stayed visible text.

The full local PHPUnit run still reports the existing Windows updater errors: privileged directories cannot be hardened to mode 0750. Those tests belong to Linux CI. They are not a Nessus result.

### Verified in CI
Linux CI on `a0e1805` passed for PHP 8.4 and PHP 8.5: 126 tests, 863 assertions, SQLite and MariaDB. https://github.com/marchkov/SecDesk/actions/runs/47085135897. The portable package built from that commit is https://github.com/marchkov/SecDesk/actions/runs/47085136039. No real reports were used.

### Oracle UAT
Owner UAT of the offline upgrade from schema 5 to schema 6: migration and the runtime health check (8/8) passed. The five new sections returned HTTP 500 with the text "Access denied." The dashboard, which lives in a directory created at install, still opened.

Cause: apply created new directories with `mkdir`, which keeps the process umask, and did not `chmod` or `chgrp` them. Files were hardened to `0640` and the runtime group; directories such as `app/Views/networks` could remain mode `0700`. PHP-FPM then could not read the new views. Production error handling mapped that exception to HTTP 500 and reused the forbidden-page text, so it looked like RBAC. A genuinely missing permission is still HTTP 403. When SELinux is enforcing, a new directory also copies its parent label with `chcon --reference`. SELinux stays enforcing.

Navigation is grouped: primary vulnerability sections, an Administration menu, and a user menu, at 95% width with a collapsed menu.

Local check after the fix, PHP 8.5.1 on Windows: PHPStan and PHPCS reported no errors. `UpgradeRoutesTest` and the SQLite Nessus UI case passed. The MariaDB upgrade case was skipped because MariaDB is not configured here. The POSIX umask directory test was skipped because this host is Windows. A disposable server confirmed the five routes return HTTP 200 for an administrator, the Czech dark navigation, the light English navigation, and the collapsed menu at 390px without horizontal overflow.

Linux CI on `52abf2f` failed Quality because that umask test used the already-copied `app/Views/networks` path, so `mkdir` never created a `0700` directory. The test now uses a fresh probe path. Linux CI on `6365454` then passed for PHP 8.4 and PHP 8.5, SQLite and MariaDB, and the portable ZIP build: https://github.com/marchkov/SecDesk/actions/runs/47111991937. Commit `2998148` also passed: https://github.com/marchkov/SecDesk/actions/runs/47113264818. Not merged and not published.

### Functional fixes
Scan Start Date, including `2026/11/5 2:57 EST (UTC -05:00)`, becomes `2026-11-05 07:57:00` UTC and `2026-11-05 08:57` in Europe/Prague. Conflicting and invalid dates are rejected. The import page uses a drop zone and native date/time fields in the application timezone. Database timestamps stay UTC. Duplicate-only batches are Skipped. The default batch size is 100 files, capped by PHP `max_file_uploads`, `upload_max_filesize`, and `post_max_size`. Administration → Settings → Import stores the limits. Lists use SQL pagination, default 50 rows. The navigation bar is sticky. Icons are local Lucide SVGs. The dashboard adds severity colors and two charts from the existing counts.

Local check, PHP 8.5.1 on Windows: PHPStan and PHPCS reported no errors. `NessusTimeTest`, `FunctionalFixesTest`, `NessusImportTest`, `MigrationManagerTest`, `UpgradeRoutesTest`, and `FoundationHttpTest` passed on SQLite (227 assertions). MariaDB cases were skipped because MariaDB is not configured here. The full SQLite group still fails the known Windows updater directory-mode errors. A disposable server confirmed the Czech dark dashboard, English light theme, import drop zone, settings, severity filter, sticky navigation, page 2 of networks (`26–45 of 45`), the Administration menu, and a 390px layout without horizontal overflow. The local PHP development binary advertises 20 files and 2 MB because those are its `max_file_uploads` and `upload_max_filesize` values. The screenshot tool could not present a browser frame, so theme images are not attached.

Linux CI on `d79a965` failed Quality: MariaDB `DATETIME(6)` returned `2026-11-05 07:57:00.000000`. `AppTime::normalizeUtc()` strips fractional seconds for both engines; `fromUtc` and the functional-fix helper use it.

### Display and layout
Pages resolve an asset label when they are read: stored hostname or FQDN, otherwise one unambiguous NetBIOS computer name, otherwise the IP. Existing rows change immediately. NetBIOS is not a hostname key and does not merge assets. Human-readable times use `Y-m-d H:i` in the application timezone. Stored UTC values are unchanged. The signed-in content width is 95%. Login and installation stay narrow. Table headers are ordinary so they cannot cover the first row inside a horizontally scrolling table. Wide tables scroll inside the page instead of widening it.

Local check, PHP 8.5.1 on Windows: PHPStan and PHPCS reported no errors. `DisplayRefinementTest` passed on SQLite and MariaDB 11.4 (5 tests, 51 assertions). The full PHPUnit run was 148 tests and 904 assertions. It still reports the known Windows updater directory-mode errors (25) and the two `ConcurrentLastAdmin` failures from a child PHP process that does not load mbstring or pdo_mysql. Twelve POSIX tests were skipped. A disposable server confirmed the hostname, NetBIOS, and IP labels, `2026-11-11 11:38` in Europe/Prague, headers in normal flow before and after scrolling, light and dark themes, a 95% content width at 1440px, a 420px login card, a 390px host list that does not widen the page, host page 2 (`26–33 of 33`), and the import drop zone. No file was uploaded in that browser pass.

Linux CI on `3985dbd` passed for PHP 8.4 and PHP 8.5, SQLite and MariaDB: push https://github.com/marchkov/SecDesk/actions/runs/47320451563 (PHP 8.4 job 144998290119, PHP 8.5 job 144998290561) and pull request https://github.com/marchkov/SecDesk/actions/runs/47320463281. The portable package builds succeeded: push https://github.com/marchkov/SecDesk/actions/runs/47320451583 artifact 15831694470, pull request https://github.com/marchkov/SecDesk/actions/runs/47320463392 artifact 15833730133. Each workflow verified the inner ZIP with `sha256sum -c`. The artifact download requires authentication, so the inner ZIP hash was not read from here.

### Practical acceptance
Owner acceptance, 2026-12-04, of application commit `3985dbd80cb45526ed65bed481c22f311d59d17b` on the existing Oracle AlmaLinux test environment. Feature development for this version is frozen.

Confirmed results:

- Final UI acceptance: 8/8.
- Runtime health check: 8/8.
- Database schema: 7.
- Installed release integrity: 222/222 managed files verified.
- Installed inventory manually reconciled against the verified release manifest.
- Privileged Workspace validation passed.
- Protected recovery and health-check tools match the packaged files.
- Previous recovery points and historical update journal preserved.
- Maintenance mode disabled.
- Oracle deployment remains operational.

This acceptance used a manual deployment and a manual inventory reconciliation. It is not a successful native updater operation. A native update from this final build to the next version has not been practically tested.

## Next
Owner decision on merge and publication. Do not merge PR #5, create a release tag, or publish a release without explicit approval. Do not commit real vulnerability reports or institutional infrastructure data.
