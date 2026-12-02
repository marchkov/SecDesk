# Authentication and authorization (0.1.0-alpha.1)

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

- Session ID regeneration on login
- Secure / HttpOnly / SameSite cookies
- Idle timeout default 30 minutes
- Absolute timeout default 8 hours
- DB-backed `user_sessions` for revocation
- Password reset, deactivate, or security-relevant role change revokes sessions

## Themes

- Bootstrap 5.3 color modes via `data-bs-theme`
- Default theme is **dark** for new installs, new users and visitors without a preference
- Theme switcher is available on installer, login and authenticated pages
- Pre-login preference is stored in the `secdesk_theme` cookie
- Authenticated preference is stored in `settings.app.theme`
- Resolution order: cookie → session → database → config → dark
- Existing explicit preferences are preserved (migration `002_default_dark_theme` uses insert-if-missing)

## RBAC

Roles: `admin`, `technician`, `viewer`.

Server-side `Gate` checks permissions. Menu visibility is not authorization.

Future module permissions are defined but unfinished features are not exposed in navigation/routes.
