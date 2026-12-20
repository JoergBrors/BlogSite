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
| 7 | Integrationstest mit laufendem Container gegen einen Server, PR | **Integrationstest durchgeführt** (manuell gesteuert, siehe unten); PR-Text in `docs/AUTONOMOUS-AGENTS-PR.md`; nicht gepusht |

## Abnahmetests (20)
| # | Prüfung | Beleg | Lücke |
|---|---|---|---|
| 1 | Kopplung und Registrierung | E2E `agent-interop` (Node ↔ PHP); **Container-Test** (Image `blogsite-agent:dev` ↔ lokaler PHP-Server, Kopplung über die Agent-Oberfläche, Bestätigung, Registrierung sichtbar) | Live: siehe „Deploy und Betriebsprüfung“ (Synchronisation mit brors.org bestätigt) |
| 2 | 15-Minuten-Intervall erzeugt lokal Jobs | Unit `scheduler.test` (Testuhr); Container-Test mit täglichem Lauf (kam pünktlich, ohne Runner und Cron) | 15 Minuten real nicht abgewartet |
| 3 | Ergebnisse ohne GitHub-Runner und ohne STRATO-Cron | E2E `agent-interop`; Container-Test (geplanter und manueller Lauf kamen als Chiffrat mit je einer Prüfaufgabe an) | nicht gegen brors.org |
| 4 | Manuelle Auslösung aus BlogSite | E2E `agent-interop` und `agents-admin` | – |
| 5 | Neustart erhält Zeitplan | Unit (Datei-DB neu geöffnet); Container-Test (Container neu erzeugt, gleiches Volume: Kopplung, Agent und Zeitplan blieben, nächster Lauf korrekt) | – |
| 6 | Neustart erhält ausstehende Ergebnisse | Unit `push.test`; Container-Test (Ergebnis lag bei Serverausfall in „Ausstehende Übertragungen“) | – |
| 7 | Serverausfall verhindert lokale Ausführung nicht (gültiger Grant) | Unit; **Container-Test**: Server beendet, der geplante Lauf lief pünktlich (Zustand erfolgreich), Ergebnis wartete | Ausfall nur wenige Minuten |
| 8 | Nach Wiederverbindung werden Ergebnisse übertragen | Unit; Container-Test (nach Serverstart 0 wartend, genau ein Job und eine Prüfaufgabe je Lauf) | – |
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
| 20 | Backup und Restore | Unit (`backup()`, Wiederöffnen); Neustart mit vorhandenem Volume im Container | Wiederherstellung aus Sicherung in neues Volume im Container nicht erprobt |

## Bekannte Risiken
- `node:sqlite` ist in Node 22 „experimentell“ (Warnung beim Start). Das Image fixiert die Node-Version; ADR-AGENT-005 beschreibt das Risiko. Fällt die API weg, ist `better-sqlite3` die Alternative.
- Standardmäßig gilt die Ausführungsfreigabe 72 Stunden ab der letzten bestätigten Synchronisation. Ein Admin-Einstellungsfeld dafür gibt es noch nicht (Konstante `AgentPush::GRANT_HOURS`).
- Befehlslatenz = Synchronisationsintervall (20 s im Agenten).
- Cron hat seit Slice 6 einen Mindestabstand von 5 Minuten.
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

## Slice 7 (Integrationstest mit Container)
Aufbau (alles lokal, synthetische Daten, kein Provider-Zugang): frisch gebautes Image `blogsite-agent:dev` (Node 22.24) mit eigenem Volume; PHP-Dev-Server auf Port 8766 (eigene Instanz, `APP_URL` passend, an alle Schnittstellen gebunden); da der Agent http nur für `localhost` zulässt, leitet ein Hilfscontainer im selben Netzwerk `127.0.0.1:8766` an den Host weiter. Der Container des Nutzers (`vigilant_shtern`) und der Dev-Server auf 8765 blieben unberührt.
Ablauf und Ergebnis:
1. Kopplung über die Agent-Oberfläche (Start-Token, CSRF), Bestätigung in BlogSite: Verbindung aktiv, Scope `agent.sync`.
2. Mock-Agent mit Tageszeitplan, manuell ausgelöst: Job erfolgreich, Ergebnis als age-Chiffrat, 1 Prüfaufgabe, 0 neue Artikel.
3. **Fehler gefunden und behoben:** Bei `catchupMinutes = 0` galt schon 1 Sekunde Verspätung als „verpasst“ und der pünktliche Lauf wurde übersprungen. Jetzt gilt eine Pünktlichkeitstoleranz von 60 s (`ON_TIME_MS`), Regressionstest in `scheduler.test`.
4. Image neu gebaut, Container mit gleichem Volume neu erzeugt: Verbindung, Agent und Zeitplan blieben erhalten.
5. Server beendet vor dem geplanten Lauf: Lauf erfolgreich, Ergebnis und Ereignis standen in „Ausstehende Übertragungen“ (Grund: Netzwerk). Server gestartet: 0 wartend; im Server genau ein Job und eine Prüfaufgabe je Lauf, keine Dopplung.
6. Befehl `run_now` aus BlogSite: nach der nächsten Synchronisation ausgeführt, Befehl `acknowledged`, Ergebnis `ok`.
Aufgeräumt: Container, Hilfscontainer, Volume, Testverbindung samt Spiegel-Agent, eigener PHP-Prozess.
Nicht erprobt: ARM64-Image, brors.org, langer Serverausfall (> Grant-Dauer), Wiederherstellung in ein neues Volume, Windows-Firewall-/Docker-Netzwerke anderer Rechner.

## Deploy und Betriebsprüfung (20.12.2026)
**Ablauf (alle Schritte mit ausdrücklicher Freigabe des Auftraggebers)**
1. Push des Branches `feature/autonomous-agents`, PR #4, Checks `php`, `node`, `image` grün; Merge nach `main` als Merge-Commit `b34362c`. `ci-blogsite` auf `main` grün.
2. Dry-Run `deploy-strato` (Lauf 50616819488, `dry_run=true`): Build mit PHPUnit grün, Deploy-Job übersprungen. Paket geprüft: Prüfsumme stimmt, Migrationen bis 018, keine Alt-Klassen (`JobQueue`, `Scheduler`, `AgentApi`), in `config/` nur `.env.example` und `.htaccess`.
3. Backup durch den Auftraggeber (STRATO-Datenbank-Export und Kopie von `config/`); ich habe keinen Zugriff auf die Produktionsdatenbank. Bestätigt, nicht von mir geprüft.
4. Deploy `deploy-strato` (Lauf 50617151493, `dry_run=false`, Commit `b34362c`): Build grün, Freigabe in `strato-production` durch den Auftraggeber, Deploy grün.

**Prüfung nach dem Deploy (von außen, ohne Anmeldung)**
- `https://brors.org/` 200; Support-Seite „Agenten“ zeigt den neuen Text.
- `POST /api/connect/agent/sync` und `/results` ohne Signatur: 401 (Route existiert, geschützt). Alter Weg `POST /api/agent/jobs/claim`: 405 (vorher 503).
- Migrationen 017/018 laufen beim ersten Request automatisch. Direkt nicht prüfbar (kein Datenbankzugriff, kein Admin-Login); indirekt bestätigt durch Punkt „Container“ (Server liefert die Funktionen `agent.sync` und `agent.result` an die bestehende Verbindung).

**Container des Auftraggebers**
Der frühere Container `vigilant_shtern` existierte nicht mehr; das Volume `blogsite-agent-data` mit der Kopplung war vorhanden. Neu gestartet (Image `blogsite-agent:dev`, gebaut aus `b34362c` plus Pünktlichkeitskorrektur):
```
docker run -d --name blogsite-agent --restart unless-stopped --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges \
  -v blogsite-agent-data:/data -e AGENT_PROFILE=worker -e AGENT_UI_BIND=0.0.0.0 -e AGENT_UI_PORT=8787 -e AGENT_DATA_DIR=/data \
  -p 127.0.0.1:8787:8787 blogsite-agent:dev
```
Provider-Schlüssel gehören in eine `--env-file`, nie in den Befehl oder ins Repo.
Ergebnis nach 45 s (über die lokale Oberfläche): Container `healthy`; Übersicht „gekoppelt mit https://brors.org“, Scheduler läuft, letzte Synchronisation 11:16 UTC, Ausführungsfreigabe bis 23.12., 0 wartende/fehlgeschlagene Übertragungen. Die alte Kopplung (Name „LocalTest“) funktionierte ohne Neukopplung.
Beobachtung: Die Oberfläche zeigte zunächst die lokal gespeicherte Funktionsliste der Kopplung (`agent.claim, agent.result`); nach „Verbindung testen“ stand dort `agent.result, agent.sync`. **Verbesserungsvorschlag:** den Funktionsstand bei jeder Synchronisation aktualisieren statt nur beim Test.
Das Volume enthielt keine übernehmbare Agentendefinition; es sind keine Agenten angelegt, also auf brors.org noch kein Lauf und keine Ergebnisse.

**Noch nicht geprüft / offen**
- Admin-Oberfläche auf brors.org (Verbindungen, „Zeitpläne und Jobs“) – braucht Anmeldung des Auftraggebers.
- Kompletter Weg Agent → brors.org mit Testagent (würde eine Prüfaufgabe in Produktion anlegen; nur nach Freigabe, danach verwerfen).
- Alte Entra-Runner-Identität/Federated Credential in Entra entfernen (manuell).
- Einstellbare Grant-Dauer, ARM64-Image, Oberfläche im Browser/Screenreader, Verbindungsfenster im Agenten.

## Control Plane (Branch `feature/control-plane`, S0–S9)

Legende: **I** implementiert · **A** automatisiert getestet (PHPUnit/Node/E2E) · **C** im Container getestet (`tests/e2e/control-plane-docker.mjs`) · **P** produktiv verifiziert.

| Slice | Inhalt | I | A | C | P |
|---|---|---|---|---|---|
| S0 | ADR-PLATFORM-001…010, Fortschreibungen | ja | – | – | nein |
| S1 | Migration 019, ConfigService, Sync-Felder, Epochen | ja | ja | ja | nein |
| S2 | Agent: zentrale Konfiguration, Vertrauensrichtlinie, Rollback | ja | ja | ja | nein |
| S3 | Admin-Navigation, Komponenten, Provider | ja | ja (E2E) | – | nein |
| S4 | Migration 020, `publish_definition`, Umwandlungs-Assistent | ja | ja | – | nein |
| S5 | Rollen/Berechtigungsmatrix, Runtime-Benutzer | ja | ja | ja (Benutzerliste) | nein |
| S6 | OIDC (PKCE), Recovery, lokales Audit | ja | ja (Fake-IdP) | – | nein |
| S7 | Design System im Agenten | ja | ja, Sichtprüfung Edge | – | nein |
| S8 | Provider-Profile, MCP-Wünsche, lokale Freigabe | ja | ja | ja | nein |
| S9 | Support de/en, Docker-Integrationstest, Doku | ja | ja | ja (18 Prüfungen) | nein |

Docker-Integrationstest (zwei Container, Mock-Provider): Kopplung, zwei Workloads mit Profil, `secret_missing`, Neustart mit Volume, Ergebnisse ohne Secret in der DB, Zeitplanänderung, lokale Freigabe, Benutzerzuordnung, Übergabe A→B ohne Doppelausführung. Dabei gefunden und behoben: `.dockerignore`/Dockerfile (tokens.css fehlte im Image-Kontext).

Nicht geprüft: echte Entra-Anmeldung (braucht Nutzer-App-Registrierung), Admin-Oberfläche auf brors.org, Browser/Screenreader außer Edge, ARM64, zentrale Übertragung des Audits, Rollen nur global (kein Runtime-Scoping).

### Deploy Control Plane (20.12.2026)
1. Push von `feature/control-plane` und Fast-Forward auf `main` (`0a54a28`), CI grün (`ci-blogsite`, `ci-agent`).
2. Dry-Run `deploy-strato` (Lauf 50632760513, `dry_run=true`): 650 Dateien, Secret-Scan 0 Funde, Deploy-Job übersprungen.
3. Backup durch den Auftraggeber; Deploy (Lauf 50633663193, `dry_run=false`), Freigabe in `strato-production` durch den Auftraggeber, grün.
4. Prüfung: von außen Startseite, Support-Seite „zentrale-verwaltung“ und Tokens 200, Admin 302 (Anmeldung), Connect-API 401. Admin-Übersicht (Screenshot des Auftraggebers): „20 Migrationen angewendet, keine ausstehend“ (019/020 automatisch), neue Navigation sichtbar.
5. Offen: Kopplungscode aus altem Screenshot ungültig machen; Entra-App-Registrierung/App Roles für lokale Anmeldung; neues Agent-Image für den Container des Auftraggebers (alter Agent bleibt kompatibel); Admin-Unterseiten auf brors.org manuell prüfen; englischer Support-Pfad (404 bei `/en/support/zentrale-verwaltung`) noch nicht geklärt.

## UX-Redesign, Agent Cockpit und Agent-Anmeldung (Branch `feature/management-center`, U1–U8)

Legende wie oben: **I** implementiert · **A** automatisiert · **C** Container · **V** visuell (Edge) · **P** produktiv.

| Slice | Inhalt | I | A | C | V | P |
|---|---|---|---|---|---|---|
| U1 | Konfigurations-Vorabprüfung, „Einrichtung erforderlich“ | ja | ja | – | – | nein |
| U2 | ADR-UX/IAM/INFRA/SEC, Design System 2.0, Sidebar-Shell | ja | ja (E2E) | – | ja | nein |
| U3 | Agent-Benutzer, Passwort + E-Mail-Code, PKCE über Zertifikatskanal, Rollen, Sitzungswiderruf (Migration 021) | ja | ja | ja (Login-Flow mit Mail-Fänger) | – | nein |
| U4 | Cockpit, Systemzustand | ja | ja | – | ja | nein |
| U5 | Komponenten-Assistent, Reiter, Zeitplaneditor, Empfängerverwaltung (Migration 022), lokale Freigabe `recipient` | ja | ja | ja | teilweise | nein |
| U6 | Monitoring, Monitormodus, Messwerte (Migration 023) | ja | ja | ja (Messwerte kommen an) | teilweise | nein |
| U7 | Lokales Agent Cockpit | ja | ja | ja (HTML-Prüfung) | nein | nein |
| U8 | Support de/en, ADR-Fortschreibungen, PR-Text | ja | – | – | – | nein |

Docker-Integrationstest: 32 Prüfungen grün. PHPUnit 468, Agent 79, Runner 20.

**Nachgezogen (Branch `feature/management-center-2`, Migration 024):** Laufhistorie-/Kosten-Reiter, Duplizieren/Archivieren, Monitoring-Filter nach Komponente/Provider, geschätzte Kosten (getrennt ausgewiesen), Ansichtswechsel im Monitormodus, Runtime-Detail mit Reitern; PHPUnit 470, E2E grün.
**Offen:** Sichtprüfung der neuen Reiter mit echten Daten.
**Nicht geprüft:** echter Mailversand über brors.net (SPF/DKIM/DMARC), Screenreader und Tastatur-Review, Browser außer Edge, ARM64, Produktion.
