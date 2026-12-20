# Connect-API

Alle Anfragen verwenden JSON über HTTPS.

| Endpunkt | Zweck |
|---|---|
| `POST /api/connect/pair` | Kopplung mit Code, Zertifikat und Besitznachweis |
| `GET /api/connect/status` | Status und Rechte (signiert) |
| `POST /api/connect/renew` | Zertifikatserneuerung (signiert mit dem bisherigen Schlüssel) |
| `POST /api/connect/agent/sync` | Registrierung, Heartbeat, Scheduler-Zustand; Antwort mit Ausführungsfreigabe und Befehlen (Funktion `agent.sync`) |
| `POST /api/connect/agent/events` | Lauf gestartet, fehlgeschlagen, abgebrochen, übersprungen |
| `POST /api/connect/agent/results` | Ergebnis als age-Chiffrat; `201` neu, `200` Duplikat, `409` abweichender Inhalt zur selben Lauf-Identität (Funktion `agent.result`) |
| `POST /api/connect/agent/commands/ack` | Befehl bestätigen |
| `POST /api/connect/agent/definition` | Lokale Definition der Zentrale vorschlagen (nur freigegebene Felder, nie Geheimnisse; Funktion `agent.sync`) |

**Signatur:** HTTP Message Signatures (RFC 9421), Algorithmus `ecdsa-p256-sha256`, abgedeckt: `@method`, `@target-uri`, `content-digest` (RFC 9530, SHA-256), `content-type`; Parameter `created`, `expires`, `nonce`, `keyid` (SHA-256-Fingerabdruck des Zertifikats). Zeitfenster ±120 s, Gültigkeit höchstens 300 s, jede Kennung nur einmal. Fehlerantworten sind nach außen einheitlich `401`.

**Sync-Felder (Version 2, additiv):** Anfrage `config{applied_version,checksum,state,error}`, `capabilities`, `released`; Antwort `desired{version,checksum,package}` nur bei Abweichung. Ergebnisse und Ereignisse nehmen nur aktive oder auslaufende Zuweisungen an (sonst `409 not_assigned`).
