# Current status
Date: 2026-12-02
Current phase: 0.1.0 Foundation — **0.1.0-alpha.2** release preparation on `feature/client-ip-trusted-proxies` (PR #3).
Latest focus: private-first client IP profiles; release docs (aaPanel `open_basedir`, upgrade guide); technical release of `v0.1.0-alpha.2`.

## Phase 0
Accepted and merged (PR #1).

## 0.1.0-alpha.1 — historical evidence
- Technically accepted, merged, tagged `v0.1.0-alpha.1`.
- Packaging/release commit lineage includes portable ZIP fix; rebuilt package SHA-256: `d7353e20e7b882f884eb7699ca9211e1c6b3b6e0ee697a8e282dcb256ab43a96`.
- Production acceptance / owner UAT: **still pending**.

## 0.1.0-alpha.2 — technical acceptance (PR #3)
- Owner technical acceptance recorded for HEAD `2e2d415` (private-first profiles + review regressions).
- Independently verified CI logs:
  - Quality `46931278190`: **81 tests / 439 assertions** on PHP 8.4 and PHP 8.5 — https://github.com/marchkov/SecDesk/actions/runs/46931278190
  - Release package `46931278197` (Linux portable ZIP verification) — https://github.com/marchkov/SecDesk/actions/runs/46931278197
- Note: those successful runs were produced for commit `ff79406`; HEAD `2e2d415` only updated STATUS evidence afterward. Final release commit CI is verified separately before tag.

### Implemented
- `ClientIpResolver` profiles: `direct` (default), `cloudflare`, `generic_proxy`, `mod_remoteip`
- Header provenance + overwrite rules documented (`X-Real-IP`, XFF, `X-Forwarded-Proto`, `CF-Connecting-IP`)
- aaPanel `public/.user.ini` `open_basedir` correction documented; packages/upgrades must preserve host `.user.ini`
- Manual alpha.1 → alpha.2 upgrade guide (`docs/upgrade.md`); Admin → Database shows `app.version`
- Docs: ARCHITECTURE / REQUIREMENTS / SECURITY / deployment / authentication / CONTEXT / ROADMAP — private-first

### Not done / pending
- Production acceptance / owner UAT (private direct HTTPS deployment)
- 0.1.0-alpha.3 updater (online GitHub Releases + offline packages)
- 0.2.0 Nessus Import

## Next
Merge PR #3, tag/publish `v0.1.0-alpha.2`, distribute ZIP + SHA-256, then owner UAT on the private host.
