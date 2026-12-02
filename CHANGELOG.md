# Changelog
## Unreleased

### Changed
- Default application theme is now Dark (Bootstrap 5.3 `data-bs-theme`), including installer and login.
- Theme switcher available before and after login; cookie persistence for visitors, database persistence for authenticated users.
- Reduced custom CSS to neutral Bootstrap-based styling (no gradient backgrounds).

### Added
- 0.1.0-alpha.1 Foundation: web installer, local authentication, RBAC, admin user/settings/audit/database pages.
- Paired SQLite/MariaDB foundation migrations, MigrationManager, dialect adapters, MariaDB TLS/DSN validation.
- Migration `002_default_dark_theme` (insert-if-missing; preserves explicit preferences).
- Czech/English localization and light/dark themes with persistent preferences.
- Docs: `docs/installation.md`, `docs/authentication.md`, `docs/deployment.md`.

### Notes
- No Nessus import, Wazuh, or portable database wizard yet.
- 0.1.0 is not accepted until technical review and owner testing.
