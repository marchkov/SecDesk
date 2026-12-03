# Changelog

## Unreleased

## 0.1.0-alpha.3 — 2026-12-02 (unreleased / PR)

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
