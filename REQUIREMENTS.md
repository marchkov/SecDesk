# Functional requirements
Implemented scope is 0.1 and 0.2 in ROADMAP.md. Later items in this document are planning milestones, not a claim that they exist in 0.2.0-alpha.1.
## Deployment and operations
- Primary deployment: internal corporate LAN / VPN. No public inbound Internet access required.
- Direct HTTPS (Apache / PHP-FPM, optional aaPanel) is the primary scenario; reverse proxy and Cloudflare are optional.
- No mandatory Internet connectivity during normal operation; no CDN or telemetry.
- Support TLS with internal CA certificates (origin and MariaDB client CA as configured).
- Updater (0.1.0-alpha.3): online private GitHub Releases and offline packages share one signed verification pipeline; web inbox separate from deploy-owned privileged workspace; privileged CLI apply/rollback/recover; Admin → Updates for check/import/prepare only.
- Never send vulnerability, inventory or infrastructure data to external services.

## Application
- Installer checks PHP extensions and permissions, supports SQLite/MariaDB, creates admin and schema, locks after setup. Setup token required; refuses non-empty databases; atomic config write. (Implemented in 0.1.0-alpha.1)
- Auth roles: Admin manages users, settings, audit and database info; Technician operational access (future scan/work modules); Viewer read-only. Server-side enforcement. LDAP/AD/OIDC later via AuthProviderInterface. (Local auth + RBAC implemented in 0.1.0-alpha.1)
- Client IP: default direct `REMOTE_ADDR`; optional mutually exclusive profiles for Cloudflare (`CF-Connecting-IP` only), generic proxy (XFF / X-Real-IP only), or Apache `mod_remoteip`. (0.1.0-alpha.2)
- Networks: editable VLAN name/ID, optional confirmed CIDR, description/location/notes. Auto-create unknown labels on import, never infer masks as facts.
- Assets: internal ID, external source identities, multiple addresses, hostname, OS, groups/tags, criticality (Critical/High/Normal/Low/Unclassified), manual creation, ambiguous matches reviewed.
- Import: multiple CSVs, preview, metadata/date override, hash duplicate protection, transactional import per scan, errors and row counts. Original reports optional attachments. Scans grouped into campaigns.
- Views: latest per scope or historical date/campaign, filter VLAN/asset/IP/hostname/plugin/CVE/port/source/severity/workflow/assignee; Info opt-in. Distinguish observations, findings and unique affected hosts in counts.
- Findings: original severity, scoring version, evidence, description, solution, links, first/last seen, detection state, workflow, history, bulk operations. Workflow: Open, In progress, Pending verification, Resolved, Accepted risk, False positive, Not verified. Reopened tracked on recurrence; accepted risk requires reason, owner, review date and mitigations.
- Tasks: multiple findings/assets, owner, deadline, per-asset progress, comments; completion requests verification, not automatic closure.
- Comparison: new/persistent/not detected/reopened/not verified, comparable scan coverage and history. No resolution from silence.
- Inventory: packages, versions, services, ports, OS and source freshness. Wazuh optional, not needed for Nessus use.
- Reports: filtered CSV, printable HTML, later PDF; trends, new/resolved/accepted/overdue. Notifications later via SMTP/Teams/webhook/in-app (organization-controlled endpoints only).
- Administration: audit history, portable backup/restore and DB switch, integration settings; safe upgrade migrations and rollback plan. The updater shipped in 0.1.0-alpha.3. Online updates stay disabled. Portable database migration remains planned and is not milestone 0.6.
