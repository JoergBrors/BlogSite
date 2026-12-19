# Connect API

All requests use JSON over HTTPS.

| Endpoint | Purpose |
|---|---|
| `POST /api/connect/pair` | Pairing with code, certificate and proof of possession |
| `GET /api/connect/status` | Status and permissions (signed) |
| `POST /api/connect/renew` | Certificate renewal (signed with the current key) |
| `/api/agent/jobs/*` | Claim jobs and deliver results (signed, only with matching permissions) |

**Signature:** HTTP Message Signatures (RFC 9421), algorithm `ecdsa-p256-sha256`, covered: `@method`, `@target-uri`, `content-digest` (RFC 9530, SHA-256), `content-type`; parameters `created`, `expires`, `nonce`, `keyid` (SHA-256 fingerprint of the certificate). Time window ±120 s, validity at most 300 s, each identifier only once. Error responses look uniformly like `401` from outside.
