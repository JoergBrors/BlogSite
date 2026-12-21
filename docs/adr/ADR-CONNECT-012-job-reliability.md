# ADR-CONNECT-012 – Auftragszuverlässigkeit
Status: vorgeschlagen (2026-12-21); ergänzt ADR-CONNECT-005

## Entscheidung
- Zustände: `registered → enqueued → claimed → running → result_received → done | failed | poison`. Auftrag wird **vor** dem Senden registriert.
- Mindestens einmal; Idempotenz über `jobId`/`idempotencyKey` (UNIQUE); keine Exactly-once-Zusage.
- Erneutes Senden nur opportunistisch (MCP-Aufruf, Agent-Sync, Admin) – kein Cron.
- Agent: lokale Inbox (`INSERT OR IGNORE`), Visibility-Timeout verlängern, Backoff mit Jitter, Poison nach `dequeueCount`-Grenze, Nachricht erst nach bestätigter Ergebnisübertragung löschen.
- Queue-Zugriff ≠ Berechtigung: Agent prüft Vertrauensrichtlinie, Konfigurationsversion, Ablauf und Operations-Allowlist.
- Schreibende Artikeloperationen mit Versionsprüfung.
