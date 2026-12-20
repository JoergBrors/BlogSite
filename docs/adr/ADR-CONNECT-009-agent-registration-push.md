# ADR-CONNECT-009 – Agentenregistrierung und Push-Protokoll
Status: vorgeschlagen (2026-12-20) · Connect-API-Version 2 (additiv zu Version 1)

## Endpunkte (alle signiert nach ADR-CONNECT-002, JSON, nur `POST`)
| Pfad | Scope | Zweck |
|---|---|---|
| `/api/connect/agent/sync` | `agent.sync` | Registrierung und Abgleich eigener Agenten (Metadaten, Version, Schedulerzustand, nächster Lauf), Heartbeat; Antwort: `grant`, Serverzeit, ausstehende Befehle |
| `/api/connect/agent/events` | `agent.sync` | Lauf begonnen, Fortschritt, Lauf fehlgeschlagen/abgebrochen (Batch ≤ 50) |
| `/api/connect/agent/results` | `agent.result` | Ergebnis als age-Chiffrat (idempotent) |
| `/api/connect/agent/commands/ack` | `agent.sync` | Bestätigung ausgeführter Befehle |

`agent.claim`, `/api/agent/jobs/*` und `agent.tick` entfallen nach Ablösung (Slice 5). Es gibt keinen globalen Scope und keine Veröffentlichungsfunktion.

## Prüfungen je Anfrage (Reihenfolge)
Größenlimit → Rate Limit → Zertifikat (gültig, Status `active`, nicht widerrufen) → Signatur und Content-Digest → Nonce/Zeitfenster → Scope → **Objektzugehörigkeit** (Agent-Schlüssel gehört zur authentifizierten Verbindung; Befehle und Läufe nur der eigenen Verbindung) → Schemaprüfung (unbekannte Felder abgelehnt) → Verarbeitung → Audit mit neutralem Code.

## Spiegel und Historie
Der Server führt je gemeldetem Agenten einen **Spiegel** im bestehenden Register (`agents`/`agent_versions`, Herkunft `connect`, an Verbindung und lokalen Schlüssel gebunden) und je Lauf eine Zeile in `agent_jobs`/`agent_results`/`review_tasks`. Dadurch gelten Review, Übernahme, Ablehnung, Versionshistorie und Benachrichtigung unverändert; es entsteht kein zweiter Redaktionsworkflow. Der Spiegel ist **nicht führend**: Er wird nur aus `sync` befüllt und nie als Konfiguration an den Agenten zurückgegeben. Laufzeitdaten (Heartbeat, Schedulerzustand, gemeldeter nächster Lauf, ausstehende Übertragungen, Fehlerstatus) liegen in `connect_agent_status`, Befehle in `connect_commands` (Migration 017, additiv).

## Idempotenz
Der Server bildet `idempotency_key = SHA-256(connection_id ‖ agent_key ‖ config_version ‖ window_utc | trigger_id)` (nie vom Agenten geliefert, damit keine Kollision über Verbindungen hinweg möglich ist) und nutzt den vorhandenen Unique-Constraint `uq_job_idem`. Wiederholung mit gleichem `cipher_sha256` → `200` mit derselben Bestätigung (`duplicate: true`), keine zweite Prüfaufgabe (`uq_task_result`, `uq_result_job`); gleicher Schlüssel mit abweichendem Inhalt → `409 conflict`. Prüfung und Speicherung laufen in einer Transaktion. Ein erneuter Upload verändert nie eine bereits geprüfte Version.

## Anzeige und Zustände
Die Administration zeigt nur gemeldete Werte mit Zeitpunkt der letzten Aktualisierung. Berechnete „nächste Läufe“ ohne bestätigten Scheduler entfallen. Zustände: `online` (Heartbeat ≤ 3 × Intervall), `offline`, `paused`, `error`, `unsynced` (noch nie gemeldet), `cert_expired`.

## Berechtigungen nach Typ
`docker`, `mcp`, `azure_*`, `foundry`, `openai`, `google`, `anthropic`, `research`: `agent.sync` + `agent.result`. `author_app`: weiter nur `author.submit`.

Verwandt: [ADR-CONNECT-001](ADR-CONNECT-001-integration-platform.md), [ADR-CONNECT-002](ADR-CONNECT-002-certificate-auth.md), [ADR-AGENT-004](ADR-AGENT-004-push-and-outbox.md), [ADR-AGENT-007](ADR-AGENT-007-central-control.md).

**Fortschreibung (Control Plane):** `sync` trägt `config` und `capabilities` und liefert `desired`; Ereignisse und Ergebnisse gelten nur für die aktive Zuweisungsepoche (ADR-PLATFORM-004/-005). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
