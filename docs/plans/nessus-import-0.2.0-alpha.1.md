# Nessus Import — v0.2.0-alpha.1

Status: accepted as the implementation baseline, with the amendments below. Implementation is on `feature/nessus-import`. Do not merge, publish, or deploy until the owner reviews the application.

Target branch: `feature/nessus-import`. Target version: `v0.2.0-alpha.1`.

No real vulnerability reports, hostnames, addresses, or institutional infrastructure data may be committed. Fixtures use documentation names and documentation IP ranges only.

## Accepted amendments

- An IP-only Host cell is a valid asset observation. Repeated scans of that address in the same confirmed network reuse the asset. The address is not a permanent global identity. A changed hostname, a changed address that conflicts with another asset, or more than one asset already seen at that address on that network requires an operator choice. Assets are not merged silently. `asset_identities` keeps source, kind, and key so a later Wazuh agent identity can be added without reusing the Nessus port key.
- A network is a label, not a permanent home for an asset. An asset may have several addresses. Each address sighting and each observation keeps the network it was seen on. VLAN id and confirmed CIDR are different columns. Import never derives a CIDR from a host address. Filename tokens such as VLAN195, VLAN197, and VLAN199 are editable suggestions. Case and filename suffixes do not create a second label.
- Preview writes no canonical vulnerability rows. Uploads live under `storage/tmp/nessus-preview/` and are bound to the authenticated user. Accept rechecks authorization, CSRF, file bytes, and options. Parsing streams the CSV. Limits for file size, rows, and batch size are configurable. Abandoned previews expire. `imported_file_digests` rejects a concurrent duplicate at the database. Import commits take the updater shared writer lock and refuse maintenance mode.
- Original CSV retention is on by default, with an explicit opt-out. Retained files use generated names under `storage/imports/`, outside the web root. Each accepted file is its own transaction. A retained copy is removed if that transaction rolls back.
- `first_seen` is the earliest observation time and `last_seen` is the latest. Current severity comes from the latest observation time, not from the latest import. Scan time and import time stay separate. Per-host start times are legitimate: the earliest is the overall scan start and each host keeps its own time. A contradiction inside one host's metadata, or a missing time, blocks acceptance until the operator chooses. Absence of a finding is not remediation. Missing CVSS scores stay null.
- Plugin 12053, 46180, and 10150 are hostname evidence for the reported host. They do not create a second asset for an IP already seen in that network, and they do not replace a conflicting name. No live DNS lookup is part of import or page rendering.

## Goal

Import Nessus CSV exports into a canonical vulnerability model and show a basic filtered dashboard. The Nessus parser stays behind a source boundary so a later Wazuh adapter can write the same tables without a schema redesign.

## Not in this version

- Remediation workflow, tasks, accepted risk, and bulk status changes (0.4). New findings are stored as `open` only.
- Scan comparison, “not detected”, and trends (0.5). Absence of a row is not treated as fixed.
- Wazuh CSV import, asset groups, and source correlation (0.3). Read-only API synchronization (0.6).
- HTML or PDF Nessus reports.
- Reports and notifications (0.8). LDAP (0.9). CESNET CyberFeed (0.7).
- Enabling online updates or changing the alpha.3 updater gate.
- Production sizing or deployment of this version.

## Source boundary

| Layer | Location | Responsibility |
| --- | --- | --- |
| Nessus parser | `app/Integrations/Nessus/` | Read one CSV. Know Nessus column names, plugin 19506, risk words, and multiline CSV rules. Return a document object. No SQL and no canonical IDs. |
| Canonical import | `app/Services/Import/` plus repositories | Map that document onto networks, assets, scans, plugins, findings, and observations. |
| Later Wazuh adapter | `app/Integrations/Wazuh/` (not built now) | Produce its own document and call the same canonical import with a different source identity. |

The parser output is a plain value: scan metadata, host list, and row list. Canonical code must not call `fgetcsv` or look for a Nessus header.

## Canonical model

Paired migration `006_nessus_import` for SQLite and MariaDB, logical schema version 6. Common SQL where the existing migration style allows it. UTC text timestamps. Integer primary keys. Foreign keys indexed. No vendor-only JSON queries. A `source` column (`nessus` now, `wazuh` later) records provenance.

Proposed tables, limited to what this import needs:

- `networks` — VLAN label, optional VLAN id, optional confirmed CIDR, notes. CIDR stays null unless an operator confirms it. Import never invents a mask from an address.
- `assets` — internal id, display name, hostname, criticality default `unclassified`.
- `asset_addresses` — asset, address, first seen, last seen. An address is not a global identity.
- `asset_identities` — source, external key, asset. Nessus key is the normalized host label from that file. Wazuh can later store agent id here without a new asset table.
- `scans` — source, campaign label, name, started_at, finished_at, policy, scanner, plugin set metadata, raw metadata text.
- `scan_hosts` — scan, asset, reported hostname, reported address.
- `plugins` — source, plugin id, name. Descriptions are historical and live on observations, not overwritten in place.
- `vulnerability_references` — plugin, CVE text. Multiple CVEs per plugin row are stored as multiple references. Missing CVE is allowed.
- `findings` — persistent identity, asset, plugin, protocol, port, current severity, first_seen, last_seen, state. Alpha.1 writes `open` only.
- `observations` — finding, scan, severity, cvss text and version as reported, synopsis, description, solution, see-also, plugin output, port, protocol. One Nessus data row is one observation.
- `import_batches` — user, created_at, status (`previewed`, `completed`, `partial_failure`, `failed`).
- `import_files` — batch, original filename, byte size, SHA-256, status, row counts, error summary. Original bytes are stored under `storage/imports/` unless the operator opts out.

Finding identity for Nessus, stored as columns and a unique key:

`asset + plugin id + protocol + port`

That matches `DATABASE.md`. The same host, plugin, protocol, and port updates the existing finding (`last_seen`, current severity) and inserts another observation. Different evidence is kept. Reimport of the same bytes is rejected before this rule runs. A later Wazuh finding identity (source instance, agent, CVE, package) uses `asset_identities` and its own unique key. It must not reuse the Nessus port key and must not require those Nessus columns to change meaning.

“Scope” in the current database note is the single SecDesk installation. Do not add organizations in this version.

## Import behavior

1. Technician or admin opens Import (`scans.import`). Viewer is read-only (`findings.read`).
2. The form accepts multiple `.csv` files in one submission. Each file is parsed independently.
3. Preview writes nothing except an audit event that an import was previewed (user, file count, no row text). The preview shows, per file: detected headers, scan name and start time, host count, row count, severity counts, VLAN labels, warnings, and blocking errors.
4. Validation rejects a file that is not CSV, has no recognized header row, or fails UTF-8 decoding. A warning does not block acceptance. Plugin 19506 is optional. Missing scan time, policy, or VLAN is a warning. The operator can set a scan name, start time, and VLAN label in the preview before accepting. Those overrides apply to that file only.
5. VLAN comes from a recognized column when present (`VLAN`, `NetBIOS` is not a VLAN). Otherwise the filename stem is offered as a label, marked as a filename fallback. The operator can replace it. Unknown labels are created. No CIDR is inferred.
6. Host matching follows the accepted amendments. An IP-only host matches an existing address sighting in the same confirmed network. A hostname matches `hostname_key` and can gain a new address. Conflicting hostname, address, or network evidence is listed for review. The operator chooses “use existing” or “create new”. Ambiguous assets are not merged silently.
7. Accept runs one database transaction per file. A failure rolls that file back, stores the error on `import_files`, and continues with the remaining accepted files. The batch is `completed` only when every accepted file commits, `partial_failure` when at least one commits and one rolls back, and `failed` when none commit. Preview data is discarded after the result page.
8. SHA-256 is the exact file bytes, not a hash of selected columns. A hash already stored on a `completed` import file is a duplicate: the new file is refused and the previous import id is shown. A hash that only exists on a failed attempt can be imported again.
9. “Retain original” stores the file under `storage/imports/` (not under `public/`), mode group-readable by the deploy user and not web-served. The checkbox is on by default. Unchecking it posts an explicit opt-out.

CSV rules, from `docs/integrations/nessus.md`:

- Map columns by header name, not position. Strip a UTF-8 BOM.
- `fgetcsv` with an explicit escape argument (required on PHP 8.4).
- Preserve quoted multiline fields.
- `Risk` `None` becomes severity `info`. Keep the original risk word on the observation.
- Do not invent CVSS v3, VPR, or EPSS from a v2 score or from a missing score.
- Plugin 19506 contributes scan name, start time, and scanner/policy/plugin metadata when the plugin output can be parsed. Unparsed output is kept as raw metadata. Per-host times stay on the host or observation. Import time is a separate column.

## Dashboard

Replace the empty-state-only dashboard with a vulnerability summary. Keep the existing statement that an empty screen is not proof of security.

Filters, all optional and combined with AND:

- scan date (default: the latest imported scan start date; the operator can pick another date or a range)
- VLAN label
- host (hostname or address substring)
- severity

`info` is excluded until the operator includes it.

Counts on the page are three different numbers: observations, findings, and unique assets in the current filter. The table lists findings (persistent identity), with last seen, severity, plugin, host, VLAN, protocol, and port. Opening a finding shows its observations. No workflow buttons in this version.

## Authorization, audit, and localization

Use the existing catalogue: `scans.import`, `findings.read`, `findings.manage`. Import and preview require `scans.import`. Dashboard and finding detail require `findings.read`. Do not publish `findings.manage` actions yet.

Audit records the acting user, batch id, file SHA-256, counts, and status. Audit text does not include plugin output, descriptions, or addresses beyond the counts.

Strings go in `lang/en.php` and `lang/cs.php` together. No hardcoded user-visible English in the new views. Defaults remain Czech and dark.

## Tests and fixtures

Synthetic files live under `tests/Fixtures/Nessus/`. Names such as `scan-a.csv`. Hosts such as `host-a.example.test`. Addresses only from `192.0.2.0/24`, `198.51.100.0/24`, and `203.0.113.0/24`. No copied customer export, even trimmed.

Required cases, on SQLite and on MariaDB when the destructive MariaDB gate is enabled:

- Multiline quoted plugin output and a comma inside a field.
- Several CVEs in one cell.
- Missing plugin 19506.
- `Risk` `None` stored as `info` with the original word preserved.
- Two data rows with the same host, plugin, protocol, and port become one finding and two observations.
- The same file bytes imported twice: the second is refused and the finding count does not change.
- A second file with the same identity and different output adds an observation and does not delete the first.
- One invalid file in a two-file accept rolls back only the invalid file.
- Address conflict is not auto-merged.
- VLAN fallback is the filename label and does not create a CIDR.
- Dashboard filters for date, VLAN, host, and severity, including info opt-in, agree on both engines.

## Suggested sequence after approval

1. Paired schema 6 and repositories, with parity tests and no UI.
2. Nessus parser and synthetic fixtures.
3. Preview and transactional accept, including duplicate hash and rollback.
4. Dashboard, filters, finding detail, both languages.
5. Docs: `docs/integrations/nessus.md` updated to the implemented behavior, `CHANGELOG.md`, `STATUS.md`, and `DATABASE.md` schema 6. Version becomes `0.2.0-alpha.1` only when that slice is accepted.

## Acceptance for the implementation PR

The owner reviews this plan first. After implementation, CI must pass on PHP 8.4 and 8.5 for SQLite and MariaDB, and the cases above must be in the automated suite. Manual UAT of a real report stays with the owner and must not be copied into Git.

## Decisions proposed here

The owner can change any of these before implementation:

- Retaining the original CSV is off unless the operator checks it.
- One upload may contain multiple files. Each file is its own scan and its own transaction.
- Conflicts of address versus hostname are resolved in the preview, not by a silent rule.
- Finding state is `open` only until remediation exists.
- The ephemeral alpha.3 release key is unrelated to this work and stays unused.
