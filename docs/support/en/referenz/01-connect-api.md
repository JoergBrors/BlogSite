# Connect API

All requests use JSON over HTTPS.

| Endpoint | Purpose |
|---|---|
| `POST /api/connect/pair` | Pairing with code, certificate and proof of possession |
| `GET /api/connect/status` | Status and permissions (signed) |
| `POST /api/connect/renew` | Certificate renewal (signed with the current key) |
| `POST /api/connect/agent/sync` | Registration, heartbeat, scheduler state; response carries the execution grant and commands (function `agent.sync`) |
| `POST /api/connect/agent/events` | Run started, failed, cancelled, skipped |
| `POST /api/connect/agent/results` | Result as age ciphertext; `201` new, `200` duplicate, `409` different content for the same run identity (function `agent.result`) |
| `POST /api/connect/agent/commands/ack` | Acknowledge a command |
| `POST /api/connect/agent/definition` | Propose a local definition to the control plane (approved fields only, never secrets; function `agent.sync`) |

**Signature:** HTTP Message Signatures (RFC 9421), algorithm `ecdsa-p256-sha256`, covered: `@method`, `@target-uri`, `content-digest` (RFC 9530, SHA-256), `content-type`; parameters `created`, `expires`, `nonce`, `keyid` (SHA-256 fingerprint of the certificate). Time window ±120 s, validity at most 300 s, each identifier only once. Error responses look uniformly like `401` from outside.

**Sync fields (version 2, additive):** request `config{applied_version,checksum,state,error}`, `capabilities`, `released`; response `desired{version,checksum,package}` only when it differs. Results and events are accepted only for active or handover assignments (otherwise `409 not_assigned`).
