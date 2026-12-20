# Autonome Agenten mit Push-Kommunikation – Plan und Stand

Branch `feature/autonomous-agents` (Stand 2026-12-20). Ausgangspunkt: Seit Entfernung des Entra-GitHub-Runners entstanden keine geplanten Jobs mehr (nur `Scheduler::tick()` über `/api/agent/jobs/tick` erzeugte sie; Connect-Verbindungen haben bewusst kein `agent.tick`). Ein globaler Scope `agent.tick` wurde **abgelehnt**; stattdessen sind Agenten autonom und melden sich per Push (ADR-AGENT-003 … -007, ADR-CONNECT-009).

## Stand je Arbeitspaket
| Slice | Inhalt | Stand |
|---|---|---|
| 0 | ADR-AGENT-003…007, ADR-CONNECT-009 | **geschrieben** (Status „vorgeschlagen“); die zehn Fortschreibungen und der README-Index sind ergänzt (Slice 6). |
| 1 | Agent: Zeitplan-Engine, SQLite (`node:sqlite`), Scheduler, Outbox | **umgesetzt und getestet** (Unit mit Testuhr) |
| 2 | Server: Migration 017 (additiv), `AgentPush` (sync, events, results, commands/ack), Connect-API 2, Scope `agent.sync` | **umgesetzt und getestet** (PHPUnit, E2E) |
| 3 | Agent: Push-Client, Laufzeit, Health, Formular mit Zeitplan/Pause/Jetzt ausführen/Outbox | **umgesetzt und getestet** (Unit, E2E gegen PHP-Server) |
| 4 | Administration „Zeitpläne und Jobs“: nur Gemeldetes, Befehle | **umgesetzt und getestet** (PHPUnit, E2E per HTTP) |
| 5 | Rückbau des alten zentralen Wegs | **umgesetzt und getestet** (Details unten, „Rückbau Slice 5“) |
| 6 | Oberfläche in zwölf Bereichen, Support de/en, ADR-Fortschreibungen, Cron-Mindestabstand | **umgesetzt und getestet** (Agent-Tests, Support-Build und -Tests); **offen**: einstellbare Grant-Dauer im Admin, ARM64-Build des neuen Agenten, Verbindungsfenster im Agenten, Browser-Test der Oberfläche |
| 7 | Integrationstest mit laufendem Container gegen einen Server, PR | **teilweise**: Container-Smoke-Test lokal; Kopplung Container↔Server nicht automatisiert |

## Abnahmetests (20)
| # | Prüfung | Beleg | Lücke |
|---|---|---|---|
| 1 | Kopplung und Registrierung | E2E `agent-interop` (Node-Prozess ↔ PHP-Server) | nicht mit Container ↔ Server |
| 2 | 15-Minuten-Intervall erzeugt lokal Jobs | Unit `scheduler.test` (Testuhr); E2E mit täglichem Lauf zur nächsten Minute | 15 Minuten real nicht abgewartet |
| 3 | Ergebnisse ohne GitHub-Runner und ohne STRATO-Cron | E2E `agent-interop` (geplanter Lauf kam an) | gegen Dev-Server, nicht gegen brors.org |
| 4 | Manuelle Auslösung aus BlogSite | E2E `agent-interop` und `agents-admin` | – |
| 5 | Neustart erhält Zeitplan | Unit (Datei-DB neu geöffnet) | Container-Neustart nur auf Health geprüft |
| 6 | Oberfläche in zwölf Bereichen, Support de/en, ADR-Fortschreibungen, Cron-Mindestabstand | **umgesetzt und getestet** (Agent-Tests, Support-Build und -Tests); **offen**: einstellbare Grant-Dauer im Admin, ARM64-Build des neuen Agenten, Verbindungsfenster im Agenten, Browser-Test der Oberfläche |
| 7 | Serverausfall verhindert lokale Ausführung nicht (gültiger Grant) | Unit mit gefälschtem Server | echter Serverausfall nicht erprobt |
| 8 | Nach Wiederverbindung werden Ergebnisse übertragen | Unit | – |
| 9 | Doppelte Übertragung erzeugt keine doppelte Prüfaufgabe; Konflikt bei abweichendem Inhalt | PHPUnit `AgentPushTest`, E2E | – |
| 10 | Widerrufenes Zertifikat verhindert Übertragungen | PHPUnit, E2E, Unit | – |
| 11 | Pausierte Agenten erzeugen keine Läufe | Unit | – |
| 12 | Abgelaufene Freigabe verhindert neue kostenpflichtige Läufe | Unit | – |
| 13 | Laufzeit- und Kostenlimits | Unit (Lauf-, Tageskosten- und Versuchslimit) | Laufzeit-Timeout selbst nur über Abbruchweg, kein Test mit echtem Zeitablauf |
| 14 | Mehrere Agenten unabhängig | Unit | – |
| 15 | Sommerzeit ohne Doppeljobs | Unit (Lücke und doppelte Ortszeit, Berlin) | – |
| 16 | Administration zeigt echte Laufzeitdaten | E2E `agents-admin`, PHPUnit | kein Test im Browser (nur HTTP) |
| 17 | Keine Klartexte/Schlüssel auf STRATO | PHPUnit (Server lehnt Nicht-age ab) | Leak-Test mit SQL-Dump und Webspace nicht neu ausgeführt |
| 18 | Agenten können nichts veröffentlichen | keine Route; Befehl `publish` wird abgelehnt (PHPUnit, E2E) | – |
| 19 | Bestehende Prüfaufgaben und Historien bleiben | Migration 017 rein additiv; PHPUnit | an Live-Daten nicht geprüft |
| 20 | Backup und Restore | Unit (`backup()`, Wiederöffnen) | Restore im Container und Volume-Sicherung nicht erprobt |

## Bekannte Risiken
- `node:sqlite` ist in Node 22 „experimentell“ (Warnung beim Start). Das Image fixiert die Node-Version; ADR-AGENT-005 beschreibt das Risiko. Fällt die API weg, ist `better-sqlite3` die Alternative.
- Standardmäßig gilt die Ausführungsfreigabe 72 Stunden ab der letzten bestätigten Synchronisation. Ein Admin-Einstellungsfeld dafür gibt es noch nicht (Konstante `AgentPush::GRANT_HOURS`).
- Befehlslatenz = Synchronisationsintervall (20 s im Agenten).
- Cron-Ausdrücke sind nicht auf einen Mindestabstand begrenzt (Intervall: ≥ 5 Minuten). Das sollte vor der Veröffentlichung ergänzt werden, damit kein minütlicher kostenpflichtiger Lauf entstehen kann.
- Migration 017 ergänzt bestehenden Verbindungen mit `agent.claim` den Scope `agent.sync` (Datenaktualisierung, harmlos).

## Rückbau (Slice 5)
Entfernt: `Scheduler`, `Schedule`, `AgentDefinition`, `AgentApi`, `MachineTokenVerifier`, `JobQueue` (PHP), die Route `/api/agent/*` samt Bearer-Pfad, die Berechtigungen `agent.tick`/`agent.claim`/`agent.result` (Rolle `BlogSite.Agent` bleibt als Sperre gegen Veröffentlichung), der Scope `agent.claim`, die Einstellung `AGENT_API_AUDIENCE`, `Registry::save/setEnabled`, `Monitor::agents()`, die MCP-Registry-Prüfung zentraler Agenten sowie im Runner `runOnce` und die CLI (`createApi` verlangt nur noch eine Signaturfunktion; Adapter, `encryptFor`, `ProviderError` bleiben).
Additiv: Migration 018 entfernt `agent.claim` aus den Scopes bestehender Verbindungen (agent.sync kam mit 017). Historien (Jobs, Ergebnisse, Prüfaufgaben) und alte Migrationen bleiben unverändert; der Bestand in `agents`/`agent_versions` bleibt lesbar (`Registry::all`).
Tests: `AgentsTest` entfiel (DST, Budgets, Backoff, Lease sind im Agenten abgedeckt: `schedule.test`, `scheduler.test`); `AgentSeed` (tests/Unit) legt Agent, Lauf, Chiffrat und Prüfaufgabe für Notifier-, ReviewTasks- und Restore-Tests an; `AuthorizationTest` prüft, dass keine Rolle `agent.tick|claim|result` hat; E2E `security` und `connect-http` prüfen, dass `/api/agent/*` nicht mehr antwortet (404/405) und die Push-Routen ohne Signatur 401 liefern.
Ergebnisse: PHPUnit 288 Tests, agent 53, runner 19; E2E agent-interop, agents-admin, connect-admin, author-interop, security, connect-http, restore bestanden.
Nicht geprüft: Rückbau gegen brors.org (nicht deployt). Beim Deploy läuft Migration 018 automatisch; vorher Backup (Freigabe nötig).

## Slice 6 (Oberfläche, Support, ADRs)
- Agent-Oberfläche: zwölf Bereiche mit Navigation (`agent/src/areas.mjs`), Rücksprung nach Aktionen in den passenden Bereich, keine Zugangsdaten. Test: alle Bereiche liefern 200 ohne Geheimnisse (`agent.test`).
- Cron: Mindestabstand 5 Minuten (`cronMinGap`, `schedule.test`).
- Support de/en: Agenten (neu geschrieben, Azure-Functions-Variante), Docker, Backup (Agent-Datenvolumen), Connect-API. Die veralteten Beschreibungen von zentralem Scheduler/Abrufweg sind entfernt. Seiten neu gebaut.
- ADRs: README-Index um AGENT-003…007 und CONNECT-009 ergänzt; zehn Fortschreibungen als Abschnitt in den bestehenden ADRs.
- Nicht geprüft: Darstellung der neuen Oberfläche im Browser (nur HTTP-Tests), Bedienung mit Screenreader.
