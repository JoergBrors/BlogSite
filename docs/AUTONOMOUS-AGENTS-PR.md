# PR: Autonome BlogSite-Agenten mit Push-Kommunikation

> Stand: PR #4 gemergt (`b34362c`), am 20.12.2026 nach Backup und Dry-Run mit Freigabe nach brors.org deployt. Betriebsprüfung: `docs/AUTONOMOUS-AGENTS-PLAN.md`, Abschnitt „Deploy und Betriebsprüfung“.

## Was
Agenten führen Definitionen, Zeitpläne, Läufe und Wiederholungen **selbst** (lokaler Scheduler, SQLite im Agent-Volume) und **senden** Ergebnisse (age-Chiffrat), Ereignisse und Zustand an BlogSite. BlogSite führt Verbindung, Zertifikat, Berechtigungen, Überwachung, Ergebnisempfang, Prüfung und Veröffentlichung und kann Steuerbefehle einstellen. Der zentrale Scheduler, der Abrufweg (`/api/agent/*`), die Entra-Maschinenidentität und der GitHub-Runner sind entfernt. Es gibt keinen globalen Scope `agent.tick`.

Details: `docs/AUTONOMOUS-AGENTS-PLAN.md` (Stand je Slice, 20 Abnahmetests mit Beleg und Lücke), ADR-AGENT-003…007, ADR-CONNECT-009 (Status „vorgeschlagen“) und zehn ADR-Fortschreibungen.

## Slices (je ein Commit)
1 Scheduler/SQLite/Outbox · 2 Server-Push, Migration 017, Connect-API 2 · 3 Push-Client, Laufzeit, Oberfläche · 4 Admin „Zeitpläne und Jobs“ (nur Gemeldetes, Befehle) · 5 Rückbau, Migration 018 · 6 zwölf Bereiche, Cron-Mindestabstand, Support de/en, ADRs · 7 Integrationstest mit Container.

## Migrationshinweise (vor dem Deploy lesen)
- **017** (additiv): Spalten `agents.connection_id/local_key`, Tabellen `connect_runtime`, `connect_agent_status`, `connect_commands`; Verbindungen mit `agent.claim` erhalten zusätzlich `agent.sync`.
- **018** (Datenaktualisierung): entfernt `agent.claim` aus `connect_connections.scopes`.
- Beide laufen beim ersten Request automatisch (Auto-Migration). Historien (Jobs, Ergebnisse, Prüfaufgaben) bleiben. **Vorher Backup; Deploy nur mit ausdrücklicher Freigabe.**
- **Bruch:** Connect-API-Version 2 (Release-Manifest `min 2, max 2`). Agent-Images müssen auf den neuen Stand; alte Agenten werden abgewiesen. Der Container des Nutzers muss neu gebaut werden.
- Nach dem Deploy: Federated Credential/Variablen der alten Entra-Runner-Identität in Entra entfernen (manuell).

## Tests (lokal)
PHPUnit 288 Tests · agent 55 · runner 19 · E2E `agent-interop` (20 Prüfungen), `agents-admin`, `connect-admin`, `author-interop`, `security`, `connect-http`, `restore` · Release-Parität. **Integrationstest mit Container** (Kopplung, geplanter und manueller Lauf, Neustart mit Volume, Serverausfall mit Nachsenden, Befehl `run_now`; Details im Plan) – dabei Fehler gefunden und behoben (Lauf bei `catchupMinutes = 0` wurde übersprungen).

## Nicht geprüft
brors.org (nichts deployt), ARM64-Image, Oberfläche im Browser/mit Screenreader, langer Ausfall über die Grant-Dauer hinaus, Wiederherstellung in ein neues Volume, 15-Minuten-Intervall in Echtzeit, Leak-Test (SQL-Dump/Webspace) neu, Azure-Functions-Variante (nur beschrieben).

## Risiken
`node:sqlite` ist in Node 22 experimentell (Image fixiert die Version; Alternative `better-sqlite3`). Grant-Dauer (72 h) ist eine Konstante, kein Admin-Feld. Befehlslatenz = Sync-Intervall (20 s). Der Branch baut auf lokalem `main` mit zwei noch nicht gepushten Commits auf (`7fe1b7e`, `39b6c9c`).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
