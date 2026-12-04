# Roadmap
Status legend: unchecked = planned, checked = implemented and verified with evidence in STATUS.md. Future versions are planning milestones, not delivery commitments. A checked milestone is not a published release.

- [x] 0.1 — Foundation. Authentication, RBAC, installation, SQLite and MariaDB support, security foundations, release packaging and updater. Evidence: tags `v0.1.0-alpha.1`, `v0.1.0-alpha.2` and `v0.1.0-alpha.3`, with owner acceptance recorded in STATUS.md. Three manual updater scenarios were excluded from the alpha.3 gate and remain unverified there.
- [x] 0.2 — Nessus integration. CSV import, asset inventory, networks, vulnerability findings, observations, identity enrichment, Dashboard, search and pagination. Evidence: practical acceptance of `3985dbd` on the Oracle AlmaLinux test environment, schema 7, recorded in STATUS.md. Not merged and not published.
- [ ] 0.3 — Wazuh and Asset Groups. Wazuh agent inventory CSV import. Wazuh vulnerability inventory CSV import. Source-aware asset correlation. Asset identity enrichment. Manual, dynamic and mixed asset groups. Multiple group membership. Manual membership overrides. Group-based filtering. Review identity uniqueness constraints, including NetBIOS alias collisions.
- [ ] 0.4 — Rules, Alerts and Remediation. Scoped administrative rules. Ignore, Warning and Critical classifications. Action Center. Persistent alerts with affected assets. Remediation tasks and workflow states. Audit history and administrative decisions.
- [ ] 0.5 — Verification. Comparison of scan results. Detection of new, persistent and reopened findings. Verified remediation. Explicit distinction between resolved and not verified. Incomplete source snapshots must never be treated as evidence of remediation.
- [ ] 0.6 — Automated integrations. Read-only API integrations. Scheduled synchronization. Independent CLI integration workers. Data freshness and synchronization status.
- [ ] 0.7 — CESNET CyberFeed. Security advisory ingestion. CVE correlation. Identification of affected and potentially affected assets. Vendor advisory and backport-aware evaluation.
- [ ] 0.8 — Reporting and notifications.
- [ ] 0.9 — LDAP / Active Directory and stabilization.
- [ ] 1.0 — Stable release.
