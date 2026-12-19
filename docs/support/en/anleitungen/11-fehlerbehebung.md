# Troubleshooting

- **Pairing rejected:** the code expired (15 minutes), was already used or was mistyped – create a new code.
- **“Rejected (revoked, disabled, expired or clock differs)”:** check the connection status in the admin area; the device clock must be within ±2 minutes.
- **Status stays “pending”:** the connection must be confirmed in the admin area.
- **Agent interface unreachable:** is port 8787 in use? Use the link with the token from `docker logs`; it is reachable only via `127.0.0.1`/`localhost`.
- **No connection behind certain web hosts:** some hosts strip unknown headers such as `Signature`. This is not yet conclusively verified for STRATO; if you suspect it, ask your host’s support.
