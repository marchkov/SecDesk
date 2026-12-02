# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.2** Reverse Proxy & Client IP on `feature/client-ip-trusted-proxies` (PR pending review).
Latest focus: Cloudflare-safe client IP resolution so `session_bind_ip` no longer follows rotating edge `REMOTE_ADDR`.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1
Technically accepted, merged, tagged `v0.1.0-alpha.1`.

## 0.1.0-alpha.2 (this branch — not merged)
Implemented:
- `ClientIpResolver` (CIDR, CF-Connecting-IP, XFF chain, mod_remoteip `remote_addr` mode)
- Consistent resolved IP for auth / sessions / audit / login rate limiting
- `auth.session_invalidated` audit reasons (no raw session IDs)
- Deployment docs for Cloudflare / Apache / Nginx / direct + CF range maintenance

### Verified locally
- `composer validate --strict` — OK
- `composer test` — 76 tests, 310 assertions; 7 skipped (MariaDB not configured locally)
- `composer phpstan` — OK
- `composer cs` — OK
- `composer audit --locked` — no advisories

### CI (PR #3 / HEAD `e6cee93`)
- Quality PHP 8.4: OK (76 tests, 420 assertions) — https://github.com/marchkov/SecDesk/actions/runs/46929150310
- Quality PHP 8.5: OK (76 tests, 420 assertions)
- Release package workflow: pass

### Not done
- Merge / publish / tag (await technical review)
- Production `trusted_proxies` update with live Cloudflare ranges (owner)
- 0.1.0-alpha.3 updater; 0.2.0 Nessus Import

## Next
Technical review of PR https://github.com/marchkov/SecDesk/pull/3; then owner UAT behind Cloudflare Full (strict).
