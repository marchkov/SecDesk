# Roadmap
Status legend: unchecked = planned, checked = implemented and verified with evidence in STATUS.md. Milestones are targets, not release claims.
- [x] Phase 0 — documentation, agent rules, initial project skeleton and CI plan/config; verify no secrets and validate docs; no feature implementation. Evidence: PR #1 commit `82a2864`, CI https://github.com/marchkov/SecDesk/actions/runs/46898851353, technical acceptance recorded on PR #1.
- [ ] 0.1.0 Foundation — installer, auth/RBAC, config, PDO drivers, paired migrations, localization/themes, CI on SQLite/MariaDB. Acceptance: clean install and auth tests on both, no public storage access. *(implementation on `feature/installer-auth-foundation`, version `0.1.0-alpha.1`; checkbox after technical review + owner testing)*
- [ ] 0.2.0 Nessus Import — normalized assets, scans/campaigns, CSV preview/batch/import/dedup, synthetic fixtures. Acceptance: multiline rows, metadata, repeated evidence, invalid file rollback and parity tests.
- [ ] 0.3.0 Vulnerability Management — dashboard, VLAN/asset/finding views, pagination/filtering, historical/latest modes. Acceptance: correct counts, severity/info and source filters.
- [ ] 0.4.0 Remediation — activity, statuses, bulk actions, tasks, accepted risks, roles. Acceptance: audit and authorization tests; completion never silently resolves.
- [ ] 0.5.0 Scan Comparison — new/persistent/not detected/reopened/not verified, history and trends. Acceptance: missing host and incomplete scope cases.
- [ ] 0.6.0 Database Portability — portable backup/restore, migration wizard, validation and failure rollback. Acceptance: round trips on all four engine pairs, preserve IDs/history and no config switch on failure.
- [ ] 0.7.0 Wazuh Integration — version-verified server/indexer read-only APIs, sync CLI and cron admin config, agents/packages/vulnerabilities. Acceptance: pagination, TLS, stale/failure handling and synthetic mocks; real environment validation pending deployment.
- [ ] 0.8.0 Correlation & Inventory — identity mapping and source evidence, package/asset views. Acceptance: ambiguous identities, multiple CVEs and conflicting source states handled.
- [ ] 0.9.0 Reporting & Notifications — management reports, CSV/HTML/PDF as appropriate, notifications, LDAP/AD. Acceptance: permission checks, no leaked data, delivery and directory tests.
- [ ] 1.0.0 Production — security review, performance, backup recovery drill, documentation, owner UAT and release approval.
