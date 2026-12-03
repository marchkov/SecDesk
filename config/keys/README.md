# Release verification keys

Place the **public** Ed25519 verification key at `secdesk-release.pub` (raw 32 bytes, base64, or PEM).

- Provision this file independently of downloaded packages.
- Never commit or distribute the private signing key.
- Rotation: install the new public key on all hosts before publishing releases signed with the new private key; keep the previous public key available until all hosts are updated.

See `docs/updater.md` for signing and rotation procedures.
