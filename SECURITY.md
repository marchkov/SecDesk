# Security requirements
SecDesk is a **private corporate** application. Primary deployment is internal LAN / VPN with direct HTTPS. Public inbound Internet exposure is not required and is not the default assumption. Document root **must** point to `public/`. Private config, storage, backups, uploads, logs and installer state must never be URL-accessible. Apache `.htaccess` deny rules are secondary only; Nginx needs equivalent server-block denies.

No CDN and no telemetry. Normal operation must not require outbound Internet. Never send vulnerability, inventory, asset, scan or other infrastructure data to external services. Future updater may fetch release metadata/packages from private GitHub Releases **or** consume offline packages; update channels must not upload tenant data.

TLS: support organization internal CA certificates for origin HTTPS and for MariaDB client verification (`ssl_ca`). Prefer fail-closed certificate verification for remote databases.

Client IP: default profile `direct` uses `REMOTE_ADDR` only. Optional profiles are mutually exclusive — `cloudflare` trusts only `CF-Connecting-IP` from trusted Cloudflare peers; `generic_proxy` trusts only sanitized `X-Forwarded-For` / `X-Real-IP` (never CF headers); `mod_remoteip` uses rewritten `REMOTE_ADDR` and must not double-process forwarded headers. Never trust forwarded headers from untrusted peers. Prefer maintaining Cloudflare published ranges over stale hard-coded lists when that optional path is used. For Cloudflare Full (strict) with HTTPS on origin, do not enable forwarded proto trust unless TLS is terminated upstream of an HTTP origin.

Never trust scanner input: validate CSV structure/size/encoding, safely escape text, sanitize CSV exports against spreadsheet formula injection, never render uploaded HTML inline or fetch arbitrary embedded URLs. Serve attachments as downloads after authorization.

Password hashing via password_hash/verify (Argon2id when available), session rotation, secure HttpOnly SameSite cookies, CSRF for mutations, login throttling, role enforcement for every endpoint, prepared statements, safe error messages. Installer one-time lock + setup token bootstrap; no default passwords. Audit actor, action, timestamp and target without secrets (session invalidation reasons are codes only; never raw session IDs/tokens). No production data in Git, CI or fixtures. Fixture allowlist is explicit (`.gitkeep` only until synthetic files are added intentionally).

Wazuh separate least-privilege read-only credentials, TLS certificate validation (including internal CA where applicable), controlled endpoints and timeout/response limits; no active response or patching. Store secrets outside web root, restrict permissions, redact logs. Protect portable archives (sensitive inventory and password hashes), restrict access, validate archive paths and resource limits, support encryption as a planned enhancement. No silent destructive restore. Back up before schema upgrades.

Before release run tests on both engines, dependency audit, static analysis, authorization/CSRF/XSS/upload/restore checks. Security findings must be reported privately to owner.
