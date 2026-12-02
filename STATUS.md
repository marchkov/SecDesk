# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.2** Client IP & private deployment posture on `feature/client-ip-trusted-proxies` (PR #3).
Latest focus: mutually exclusive client-IP profiles (`direct` default); private LAN/VPN direct HTTPS as primary deployment; reverse proxy / Cloudflare optional.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1
Technically accepted, merged, tagged `v0.1.0-alpha.1`.

## 0.1.0-alpha.2 (this branch — not merged)
Implemented:
- `ClientIpResolver` profiles: `direct` (default), `cloudflare`, `generic_proxy`, `mod_remoteip`
- Header provenance: CF profile uses only `CF-Connecting-IP`; generic never trusts CF headers; single-value / empty / malformed rejection
- Consistent resolved IP for auth / sessions / audit / login rate limiting
- `auth.session_invalidated` audit reasons (no raw session IDs)
- Docs: ARCHITECTURE / REQUIREMENTS / SECURITY / deployment / authentication / CONTEXT / ROADMAP — private-first (LAN/VPN, no mandatory Internet, no CDN/telemetry, internal CA, online+offline future updater, no data exfiltration)

### Verified locally
- `composer validate --strict` — OK
- `composer test` — 81 tests, 329 assertions; 7 skipped (MariaDB not configured locally)
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories

### CI (HEAD `ff79406`)
- Quality PHP 8.4 + 8.5: success — https://github.com/marchkov/SecDesk/actions/runs/46931278190
- Release package (portable ZIP): success — https://github.com/marchkov/SecDesk/actions/runs/46931278197
- Prior HEAD `e6cee93` also green: https://github.com/marchkov/SecDesk/actions/runs/46929150310

### Not done
- Merge / publish / tag (await technical review)
- Optional owner UAT behind Cloudflare Full (strict) if that path is used
- 0.1.0-alpha.3 updater (online GitHub Releases + offline packages); 0.2.0 Nessus Import

## Next
Complete PR https://github.com/marchkov/SecDesk/pull/3 review; owner UAT on private direct HTTPS deployment.
