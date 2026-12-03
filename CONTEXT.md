# Project context
SecDesk is an internal security management workspace for administrators who currently receive periodic Nessus CSV/HTML/PDF reports across VLANs and plan to deploy Wazuh. The problem is finding affected systems quickly, recording work, and verifying remediation without opening dozens of reports. Nessus scans; Wazuh supplies endpoint inventory and vulnerability evidence; SecDesk organizes work, not scanning or SIEM.
## Agreed decisions
- Plain PHP 8.4+ lightweight MVC (CI on 8.4 and 8.5), PDO, SQLite default and MariaDB equally supported; Bootstrap 5, vanilla JS, Chart.js, local assets, Czech/English and light/dark.
- Private corporate deployment first: internal LAN/VPN, direct HTTPS primary; reverse proxy/Cloudflare optional; no mandatory Internet, CDN or telemetry; never exfiltrate vulnerability/inventory/infrastructure data.
- Web installer; Apache/Nginx; no mandatory Docker, Node, heavyweight framework or external CDN.
- Import multiple Nessus CSV files, preserve historical observations, offer views by VLAN, asset, vulnerability and campaign. Info hidden by default, retained for inventory.
- Track remediation, comments, tasks, responsibility, deadlines, accepted risks and verification. Support bulk operations.
- Wazuh integration starts read-only; design source adapters and asset identities from the start. Software inventory is a planned feature, not a guarantee of complete coverage.
- Portable archive export/import and bidirectional database migration through administration.
- Open-source MIT License (Copyright (c) 2026 Denis Marchkov). Real infrastructure data never committed. Deployment remains a private corporate posture by design even when the source is public.
## Roles
Owner approves requirements and releases and tests on real infrastructure. Cursor implements scoped tasks, tests, documents and publishes approved releases. ChatGPT reviews code and architecture when asked. Git is the shared source of truth; no agent assumes access to another agent's chat.
## Unresolved
Exact VLAN/CIDR mapping, deployed Wazuh version and configuration, detailed API contracts, deployment environment and retention policy require confirmation. VLAN labels are not masks. Do not invent topology.
