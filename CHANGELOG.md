# Changelog
## Unreleased

### Added
- 0.1.0-alpha.1 Foundation: web installer, local authentication, RBAC, admin user/settings/audit/database pages.
- Paired SQLite/MariaDB foundation migrations, MigrationManager, dialect adapters, MariaDB TLS/DSN validation.
- Czech/English localization and light/dark themes with persistent preferences.
- Docs: `docs/installation.md`, `docs/authentication.md`, `docs/deployment.md`.

### Changed
- Front controller now boots the application MVC stack (no longer Phase 0 stub).
- Composer/dev tooling remain minimal; Bootstrap 5 assets hosted locally under `public/assets/vendor`.

### Notes
- No Nessus import, Wazuh, or portable database wizard yet.
- 0.1.0 is not accepted until technical review and owner testing.
