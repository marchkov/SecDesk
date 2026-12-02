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

## RBAC

Roles: `admin`, `technician`, `viewer`.

Server-side `Gate` checks permissions. Menu visibility is not authorization.

Future module permissions are defined but unfinished features are not exposed in navigation/routes.
