# Authentication and authorization (0.1.0-alpha.2)

## Client IP and sessions

SecDesk resolves the end-client IP through `ClientIpResolver` (see `docs/deployment.md`). Login rate limiting, audit `ip_address`, and optional `session_bind_ip` all use that resolved address. Default profile is `direct` (`REMOTE_ADDR` only) for private LAN/VPN HTTPS. Optional profiles: `cloudflare` (`CF-Connecting-IP` only), `generic_proxy` (XFF / X-Real-IP only), `mod_remoteip`. Behind Cloudflare, configure `trusted_proxies` with current Cloudflare CIDRs and `client_ip.profile=cloudflare` so changing edge `REMOTE_ADDR` values do not revoke sessions.

## Providers

- `AuthProviderInterface` — provider contract
- `LocalAuthProvider` — local database passwords
- Future: LDAP/AD and OIDC can implement the same interface without rewriting session/RBAC flows

## Local authentication

- `password_hash` / `password_verify`
- Argon2id when available, otherwise `PASSWORD_DEFAULT`
- Automatic rehash on successful login when needed
- Minimum password length: 12
- Generic failure messages
- Login rate limiting (configurable; default 5 / 15 minutes)
- No remember-me, no public registration

## Sessions

- Strict session mode (`session.use_strict_mode`)
- Session ID regeneration on login
- Secure cookies fail closed when `cookie_secure`/`require_https` is enabled (no silent HTTP downgrade)
- Trusted reverse proxies only via explicit `security.trusted_proxies`
- HttpOnly / SameSite cookies; `Cache-Control: no-store` on responses
- Idle timeout default 30 minutes; absolute timeout default 8 hours
- DB-backed `user_sessions` stores hashed session IDs; optional IP/UA binding
- Password reset, deactivate, or security-relevant role change revokes sessions

## Themes

- Bootstrap 5.3 color modes via `data-bs-theme`
- Default theme is **dark** for new installs, new users and visitors without a preference
- Theme switcher is available on installer, login and authenticated pages
- Pre-login theme/locale cookies: `secdesk_theme`, `secdesk_locale`
- Authenticated individual preferences: `users.preferred_theme` / `users.preferred_locale` (theme and locale update independently)
- Administrator defaults remain in `settings.app.theme` / `settings.app.locale` (Admin only)
- After login, explicit user preferences override anonymous cookies; `theme-boot.js` respects `data-theme-locked` for authenticated pages
- Username normalization: trim + Unicode lowercase with diacritics preserved; MariaDB column is `utf8mb4_bin`
- Existing explicit preferences are preserved (migration `002_default_dark_theme` uses insert-if-missing)

## RBAC

Roles: `admin`, `technician`, `viewer`.

Server-side `Gate` checks permissions. Menu visibility is not authorization.

Future module permissions are defined but unfinished features are not exposed in navigation/routes.
