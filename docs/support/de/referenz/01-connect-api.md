# Connect-API

Alle Anfragen verwenden JSON über HTTPS.

| Endpunkt | Zweck |
|---|---|
| `POST /api/connect/pair` | Kopplung mit Code, Zertifikat und Besitznachweis |
| `GET /api/connect/status` | Status und Rechte (signiert) |
| `POST /api/connect/renew` | Zertifikatserneuerung (signiert mit dem bisherigen Schlüssel) |
| `/api/agent/jobs/*` | Aufträge abholen und Ergebnisse liefern (signiert, nur mit passenden Rechten) |

**Signatur:** HTTP Message Signatures (RFC 9421), Algorithmus `ecdsa-p256-sha256`, abgedeckt: `@method`, `@target-uri`, `content-digest` (RFC 9530, SHA-256), `content-type`; Parameter `created`, `expires`, `nonce`, `keyid` (SHA-256-Fingerabdruck des Zertifikats). Zeitfenster ±120 s, Gültigkeit höchstens 300 s, jede Kennung nur einmal. Fehlerantworten sind nach außen einheitlich `401`.
