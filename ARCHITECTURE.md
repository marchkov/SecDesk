# Architecture
Lightweight MVC: `public/index.php` front controller; `app/Controllers`, `Views`, `Services`, `Repositories`, `Database`, `Auth`, `Authorization`, `Http`, `Update`, `Integrations`; `config/`; `database/{sqlite,mariadb}/migrations`; `storage/` (private DB, uploads, backups, logs, install/update state); `bin/` CLI; `lang/`; `tests/`.
PSR-4 autoload (`SecDesk\` → `app/`), PDO + dialect/migration classes. SQL stays in repositories/migrations; controllers stay thin. Central auth, authorization (`Gate`), CSRF, validation, escaping and audit services.
## Deployment posture
SecDesk is a **private corporate** application. Primary deployment is internal LAN / VPN with **direct HTTPS** to Apache or PHP-FPM. Public inbound Internet access is not required. Reverse proxies and Cloudflare remain **optional**. No CDN, no telemetry, and no mandatory Internet connectivity during normal operation. Online private GitHub Releases **and** offline release packages share one verified update pipeline; vulnerability, inventory and infrastructure data must never leave the organization.
## Database
`ConnectionFactory` builds SQLite/MariaDB PDO connections. SQLite: `foreign_keys=ON`, `journal_mode=WAL`, `busy_timeout=5000`, `synchronous=FULL`. MariaDB: strict DSN key allowlist, utf8mb4, UTC session time zone, optional TLS (including internal CA via `ssl_ca`). `MigrationManager` applies paired logical versions; SQLite DDL is transactional, MariaDB DDL failure may require manual repair before retry and is never silently marked applied.
## Auth
`AuthProviderInterface` + `LocalAuthProvider` now; LDAP/OIDC later. `AuthManager` + `SessionManager` + DB `user_sessions`. `ClientIpResolver` resolves end-client IP (`direct` by default; optional `cloudflare` / `generic_proxy` / `mod_remoteip` profiles). RBAC roles admin/technician/viewer with permission catalogue including `admin.updates.manage`.
## Installer
Token-gated multi-step wizard; progress bound to the authorized setup session; admin password hashed immediately; stable flock; SQLite paths under `storage/` outside `public/`. Writes `config/config.php` atomically, migrates schema, creates first admin, then locks via `storage/install/installed.lock`.
## Updater
`app/Update/*`: `ReleaseProvider` (GitHub + offline), `PackageVerifier` (SHA-256 + Ed25519 sodium), `UpdatePlanner`, `BackupService`, `MaintenanceService`, `ConfigurationMigrator`, `UpdateEngine`, `RollbackService`, `HealthCheckService`. Privileged CLI `bin/update.php` applies/rolls back; Admin → Updates only checks/imports/prepares. See `docs/updater.md`.
## UI
Bootstrap 5.3 color modes (`data-bs-theme`) + vanilla JS, local assets only, cs/en dictionaries. Dark/cs are administrator defaults (`settings.*`). Per-user `preferred_theme` / `preferred_locale` override after login; anonymous theme uses cookie. Dashboard explicitly states that empty/no-scan is not a security proof.
## Integrations
Source adapters remain future work (Nessus first, Wazuh later). Preserve provenance and avoid automatic merges on IP/CVE alone. Integrations are pull/import oriented and must not exfiltrate corporate vulnerability or inventory data.
