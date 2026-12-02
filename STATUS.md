# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **v0.1.0-alpha.2** technical pre-release on `main`.
Latest focus: Client IP profiles + private-first deployment docs; manual upgrade from alpha.1.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — historical evidence
- Technically accepted, merged, tagged `v0.1.0-alpha.1`.
- Rebuilt portable package SHA-256: `d7353e20e7b882f884eb7699ca9211e1c6b3b6e0ee697a8e282dcb256ab43a96`.
- Production acceptance / owner UAT: **still pending**.

## 0.1.0-alpha.2 — technical acceptance and release
- PR #3 technically accepted at HEAD `2e2d415` (owner review).
- Acceptance CI (inspected independently): Quality `46931278190` — **81 tests / 439 assertions** on PHP 8.4 and 8.5; package `46931278197`.
- Final release-prep commit `4395640` CI re-verified before merge: Quality `46932719197` — **81 tests / 439 assertions** on PHP 8.4 and 8.5; package `46932719260`.
- Merged to `main` as `661a6b6`.
- Tag: `v0.1.0-alpha.2` (pre-release) at `1fa2185`.
- Release: https://github.com/marchkov/SecDesk/releases/tag/v0.1.0-alpha.2
- Package SHA-256: `66a3726fc622db7b6ce1140e15a6bc41fc003dc811c2ee78581c037102d3520f` (build https://github.com/marchkov/SecDesk/actions/runs/46932924387).
- **Production acceptance / owner UAT:** pending on private LAN/VPN direct HTTPS deployment (aaPanel `open_basedir` corrected; upgrade via `docs/upgrade.md`).

### Implemented (alpha.2)
- `ClientIpResolver` profiles: `direct` (default), `cloudflare`, `generic_proxy`, `mod_remoteip`
- Session/audit/rate-limit use resolved client IP; `auth.session_invalidated` reason codes
- Private-first docs; aaPanel `public/.user.ini` `open_basedir` guidance; `docs/upgrade.md`
- Admin → Database shows `config.app.version`

### Not started
- 0.1.0-alpha.3 updater (online private GitHub Releases + offline packages)
- 0.2.0 Nessus Import

## Next
Owner UAT of alpha.2 on the private host; then alpha.3 updater when approved.
