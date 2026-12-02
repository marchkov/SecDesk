# Architecture
Lightweight MVC: `public/index.php` front controller; `app/Controllers`, `Views`, `Services`, `Repositories`, `Database`, `Auth`, `Authorization`, `Http`, `Integrations`; `config/`; `database/{sqlite,mariadb}/migrations`; `storage/` (private DB, uploads, backups, logs, install state); `bin/` CLI; `lang/`; `tests/`.
PSR-4 autoload (`SecDesk\` → `app/`), PDO + dialect/migration classes. SQL stays in repositories/migrations; controllers stay thin. Central auth, authorization (`Gate`), CSRF, validation, escaping and audit services.
## Database
`ConnectionFactory` builds SQLite/MariaDB PDO connections. SQLite: `foreign_keys=ON`, `journal_mode=WAL`, `busy_timeout=5000`, `synchronous=FULL`. MariaDB: strict DSN key allowlist, utf8mb4, UTC session time zone, optional TLS. `MigrationManager` applies paired logical versions; SQLite DDL is transactional, MariaDB DDL failure may require manual repair before retry and is never silently marked applied.
## Auth
`AuthProviderInterface` + `LocalAuthProvider` now; LDAP/OIDC later. `AuthManager` + `SessionManager` + DB `user_sessions`. RBAC roles admin/technician/viewer with permission catalogue including future modules (unpublished).
## Installer
Token-gated multi-step wizard writes `config/config.php` atomically, migrates schema, creates first admin, then locks via `storage/install/installed.lock`.
## UI
Bootstrap 5.3 color modes (`data-bs-theme`) + vanilla JS, local assets only, cs/en dictionaries. Dark is the default theme; light remains selectable. Preferences persist via cookie (pre-login) and `settings.app.theme` (authenticated). Dashboard explicitly states that empty/no-scan is not a security proof.
## Integrations
Source adapters remain future work (Nessus first, Wazuh later). Preserve provenance and avoid automatic merges on IP/CVE alone.
