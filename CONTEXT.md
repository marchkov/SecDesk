# Project context
SecDesk connects findings from existing security tools to the administrator's daily work. It collects, correlates and prioritizes vulnerability information, turns it into remediation work, and later verifies that the problem is resolved. Nessus discovers network vulnerabilities. Wazuh supplies endpoint inventory and vulnerability evidence. CESNET CyberFeed supplies external advisories. SecDesk is the operational overview. It does not replace those tools, and it does not scan or act as a SIEM. Implemented scope is Foundation and Nessus import. Wazuh, remediation, verification, scheduled APIs, CyberFeed, reporting and LDAP follow ROADMAP.md and are not delivery commitments.
## Agreed decisions
- Plain PHP 8.4+ lightweight MVC (CI on 8.4 and 8.5), PDO, SQLite default and MariaDB equally supported; Bootstrap 5, vanilla JS, local assets, Czech/English and light/dark. Dashboard charts are drawn in the page. There is no chart library.
- Private corporate deployment first: internal LAN/VPN, direct HTTPS primary; reverse proxy/Cloudflare optional; no mandatory Internet, CDN or telemetry; never exfiltrate vulnerability/inventory/infrastructure data.
- Web installer; Apache/Nginx; no mandatory Docker, Node, heavyweight framework or external CDN.
- Import multiple Nessus CSV files, preserve historical observations, offer views by VLAN, asset, vulnerability and campaign. Info hidden by default, retained for inventory.
- Track remediation, comments, tasks, responsibility, deadlines, accepted risks and verification. Support bulk operations. This work is 0.4 and 0.5, not part of 0.2.
- Wazuh starts with CSV inventory import and asset groups in 0.3. Read-only API synchronization is 0.6. Software inventory is a planned feature, not a guarantee of complete coverage. CESNET CyberFeed is 0.7.
- Portable archive export/import and bidirectional database migration through administration.
- Open-source MIT License (Copyright (c) 2026 Denis Marchkov). Real infrastructure data never committed. Deployment remains a private corporate posture by design even when the source is public.
## Roles
Owner approves requirements and releases and tests on real infrastructure. Cursor implements scoped tasks, tests, documents and publishes approved releases. ChatGPT reviews code and architecture when asked. Git is the shared source of truth; no agent assumes access to another agent's chat.
## Unresolved
Exact VLAN/CIDR mapping, deployed Wazuh version and configuration, detailed API contracts, deployment environment and retention policy require confirmation. VLAN labels are not masks. Do not invent topology.
