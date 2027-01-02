# Agent-Rollout: Vorbereitung (Stand 2026-12-29)

Nur Vorbereitung. Nichts davon ist ausgeführt: kein Tag, kein Release, kein Paketbau, kein Rollout. Jeder Schritt unten braucht die ausdrückliche Freigabe des Betreibers.

## 1. Was ist neu gegenüber dem letzten veröffentlichten Stand?
- Letzter Tag: `agent-v0.1.2`. Seitdem 50 Commits in `agent/`, `runner/`, `packaging/`; `agent/package.json` steht auf **0.2.0** (Entscheidung des Betreibers am 2026-12-29, vorher 0.1.3; noch nicht getaggt). Ältere Doku nennt „Agent 0.1.3“ für Catalog-Funktionen: gemeint ist dieser Release 0.2.0.
- Der Tag `agent-v0.1.2` enthält **keinen** Catalog-Worker. Wer 0.1.2 betreibt, hat weder Catalog-Abrufe, Lookups, Recherche-Zeitplan noch Anreicherung. Das ist also kein kleiner Patch, sondern ein großer Sprung (Catalogs, Lookups, Knowledge Store, KI-Recherche, Anreicherung V2, Testlabor).
- Anreicherung (ADR-CATALOG-024..027): Engine in `agent/src/catalog/enrich/`, Probe `enrich_test`, Upload `op:'enrich'` nur für öffentliche Catalogs.

## 2. Entscheidung vor dem Release
| Frage | Empfehlung |
|---|---|
| Versionsnummer | **entschieden: 0.2.0** (großer Funktionssprung); `agent/package.json` und Lockfile sind angepasst. |
| Wege | Docker-Image (`release-docker`, Freigabe `RELEASE`, Umgebung `release`) und/oder Pakete .msi/.deb (`deploy-strato` mit `agent_packages=true`, Freigabe `strato-production`). |
| Zielgruppe | Welche Runtimes laufen aktuell mit welcher Version? Im Cockpit je Runtime prüfen (angewendete Version), bevor entschieden wird. |

## 3. Wirkung auf laufende Systeme
- Die Anreicherung ist **pro Catalog standardmäßig aus** (`enrichment.enabled=false`, neue Regeln deaktiviert). Ein neuer Agent ändert das Verhalten bestehender V1-Catalogs nicht.
- Server und Agent: Der Server (mit Migrationen 055–057, sehr wahrscheinlich automatisch eingespielt, **nicht verifiziert**) ist bereits live. Vorab prüfen: `/admin/anreicherung` lädt als Admin ohne Fehler.
- Keine neuen Pflichtvariablen in `agent.env`. Bestehende Schlüssel, Kopplung und Daten bleiben bei Paket-Updates erhalten (ADR-AGENT-008).
- Nicht getestet: Verhalten eines Agents 0.1.2 gegen den heutigen Server mit V2-Catalogs (er führt keine Catalogs aus), Windows-Installer-Update auf einer echten Maschine, Live-Abrufe der Anreicherung gegen echte Seiten.

## 4. Vorab-Prüfungen (lokal erledigt am 2026-12-29)
- `cd agent && npm test`: 192 von 192 bestanden (inkl. Sicherheits- und SSRF-Tests der Anreicherung).
- Pakete lokal nicht gebaut: Docker-Dienst antwortet nicht, WiX nicht installiert. Der Bau läuft in der CI (`agent-msi` auf Windows-Runner, `.deb` im Debian-Container).
- Noch offen vor dem Release: Trockenlauf des Paketbaus in der CI (`deploy-strato` mit `dry_run=true`, `agent_packages=true`) – baut und zeigt Dateiliste, überträgt nichts.

## 5. Ablauf (jeder Schritt einzeln freigeben)
1. Version 0.2.0 (in diesem PR gesetzt): PR, CI, Merge.
2. Trockenlauf Paketbau: `deploy-strato` mit `dry_run=true`, `agent_packages=true`. Ergebnis (Dateiliste, SHA-256) prüfen.
3. Tag `agent-v<version>` setzen.
4. Docker: zuerst Trockenlauf `release-docker` mit `dry_run=true` (baut amd64+arm64, scannt, veröffentlicht nie, ohne `confirm`); dann `release-docker` mit `version` und `confirm=RELEASE`, Freigabe in der Umgebung `release`; Digest, SBOM und Signatur prüfen.
5. Pakete: `deploy-strato` mit `dry_run=false`, `agent_packages=true`, Freigabe `strato-production`. Das deployt gleichzeitig die Website. Danach die Support-Seiten mit festen Versionsnummern anpassen (`docs/support/*/anleitungen/18-agent-installation.md`, bisher 0.1.2).
6. Je Runtime: Paket installieren bzw. Image-Digest in `docker-compose.yml` tauschen. Kopplung bleibt.
7. Prüfen: Cockpit zeigt die neue Version; ein Catalog-Lauf (Jetzt ausführen) läuft durch; Testlabor `enrich_test` an einer deaktivierten V2-Regel; Monitoring auf `/admin/anreicherung`.
8. Erst danach V2-Anreicherung in einem Test-Catalog einschalten.

## 6. Rückfall
- Paket: vorherige Version erneut installieren (Daten bleiben). Docker: vorherigen Digest zurücksetzen.
- Achtung: 0.1.2 hat keinen Catalog-Worker. Zurückfallen heißt für diese Runtime: keine Catalog-Abrufe. Den tatsächlichen Vorgängerstand je Runtime vorher notieren.
- Anreicherung selbst lässt sich ohne Agent-Wechsel abschalten: `enrichment.enabled=false` im Catalog (neue Catalog-Version, Rollback möglich).

## Agent 0.2.1 – Live-Status der Anreicherung (ADR-CATALOG-028)

- Inhalt: der Agent meldet während der Anreicherung die laufende Regel und den Fortschritt (nur Zähler, keine Inhalte). Sonst unverändert gegenüber 0.2.0; `agent/package.json` und Lockfile stehen auf **0.2.1** (noch nicht getaggt, nicht veröffentlicht).
- Reihenfolge: **zuerst den Server deployen** (Migration 059 läuft automatisch), dann Paketbau/Tag `agent-v0.2.1` und Ausrollen wie oben. Ein 0.2.1-Agent gegen einen Server ohne die Operation funktioniert weiter (Meldung wird ignoriert); ein 0.2.0-Agent gegen den neuen Server zeigt nur den bisherigen Abrufstatus.
- Support-Seiten, Download-Namen und Tag werden erst beim Release auf 0.2.1 umgestellt.

## Agent 0.2.3 – abgeschnittene KI-Antworten (ADR-RESEARCH-009)

- Inhalt: Der Runner erkennt Antworten, die am Token-Limit des Anbieters enden. Er wiederholt einmal mit doppeltem Limit (höchstens 32.000) und bricht sonst mit `antwort_abgeschnitten:<Kürzel>` ab; es entsteht kein Entwurf mit Teiltext. Neu: **Kostenmatrix-Verteilung** (ADR-AI-007). Die Datei `agent/pricing/cost-matrix.json` ist als Anfangsstand in MSI, deb und Docker-Image enthalten; der Agent holt beim ersten Zyklus und dann alle 6 Stunden die in der Zentrale eingespielte Matrix (`/admin/kostenmatrix`), prüft Prüfsumme und Aufbau und legt sie unter `<Datenverzeichnis>/pricing/` ab. Es gilt der Stand mit dem späteren Preisdatum; fehlerhafte Dateien werden ignoriert. Die Kostenerfassung ändert sich nicht. Sonst unverändert gegenüber 0.2.1.
- Nach dem Server-Deploy (Migration 060 läuft automatisch) ist die Seite `/admin/kostenmatrix` leer, bis eine Matrix eingespielt wird; Agents nutzen bis dahin die mitgelieferte Datei. Prüfen nach dem Paket-Release: Paketinhalt enthält `agent/pricing/cost-matrix.json`.
- Auswirkung: Läufe mit zu knappem Limit kosten bis zu doppelt so viel (beide Versuche werden berechnet) oder schlagen sichtbar fehl, statt einen abgeschnittenen Artikel zur Freigabe zu bringen. Bereits gespeicherte abgeschnittene Artikel bleiben und müssen per Aktualisierungslauf neu erzeugt werden.
- Version in `agent/package.json` und Lockfile: **0.2.3** (Tag `agent-v0.2.3` und Pakete erst nach Freigabe). Support-Seiten nennen bis zum Release 0.2.0.

## Agent 0.2.12 (Release vorbereitet, nicht veröffentlicht) – Security Radar Quality Gates

- Gegenüber 0.2.11: vollständiger isolierter Server-Replay bis 200 Datensätze, nachvollziehbare Enrichment-Quittungen, getrennte Status für aufgeschobene/fehlgeschlagene Anreicherungen, kompakter Kennungsindex und CET/CEST-Datumsnormalisierung (PR #122, Engine-Revision `2027-01-02-quality-1`).
- Version/Lockfile stehen auf 0.2.12. Tag `agent-v0.2.12` neu anlegen, nie bestehende Tags oder 0.2.11-Artefakte überschreiben. Paket-/Imagebau und Deployment bleiben freigabepflichtig.
- Support-Downloads nennen 0.2.12; Server-Deploy nur zusammen mit den neuen MSI-/DEB-Paketen (`deploy-strato`, `agent_packages=true`), erst nach grünem CI und geprüftem Trockenlauf. Docker separat über `release-docker` mit Version 0.2.12 und `latest=false`; den resultierenden unveränderlichen Digest vor Umstellung prüfen.
- Nach Server-Deploy und Installation des passenden Agent-Pakets/Images: Datenvolumen/Kopplung unverändert lassen; Cockpit muss 0.2.12 und Engine-Revision `2027-01-02-quality-1` melden. Erst dann Security-Radar-Entwurf erneut live testen.
- Rückfall: 0.2.11-Paket bzw. dessen unveränderter Image-Digest. Der alte Agent bleibt mit dem neuen Server kompatibel; Engineering-Quality-Nachweis benötigt 0.2.12. Keine Catalog-Aktivierung durch Release/Deploy.

## Agent 0.2.11 (Version gesetzt, nicht veröffentlicht) – Build-Commit im Release-Image

- Behebt OP-10: Das Release-Image 0.2.10 (Digest `sha256:5d0bd7aa15e601d702856620dadeef4ad9ba529bd5f5d4e85c91869ed7c77a1b`) hat einen leeren `AGENT_BUILD_COMMIT`, weil `release-docker` das Build-Argument `BUILD_COMMIT` nicht durchreichte; die Runtime meldete den Build-Commit deshalb als unbekannt. Der Workflow übergibt ihn jetzt in allen drei Builds (Scan, Trockenlauf, Veröffentlichung); der Job `scan` bricht ab, wenn `AGENT_BUILD_COMMIT` im gebauten Image nicht dem Commit des Laufs entspricht. `tools/check-release-parity.py` prüft die Durchreichung.
- Sonst inhaltlich wie 0.2.10. Nicht getaggt, nicht veröffentlicht. 0.2.10 bleibt unveränderlich; Umstellung durch den Betreiber.

## Agent 0.2.10 (Version gesetzt, nicht veröffentlicht) – PDF-Textqualität

- Neu gegenüber 0.2.9: PDF-Adapter Version 2 (Objektströme, ToUnicode/CID/Differences, Textqualitätsprüfung, optionaler Fallback-Haken), Berichte des Reenrichment-Laufs erst nach der Übertragung (ADR-CATALOG-033/034). Server-Migrationen 081 und 082 (beim ersten Seitenaufruf nach dem Deploy).
- Nur DEV: nicht getaggt, kein Release-Image. Lokales Image (`agent/Dockerfile`, `BUILD_COMMIT`) gebaut; Umstellung der Runtime „Testdocker“ nur durch den Betreiber, das Datenvolumen `/data` bleibt.
- Rückfall: Image/Version 0.2.9; die Server-Spalten bleiben ungenutzt, alter Agent ignoriert sie.

## Agent 0.2.8 (Version gesetzt, Release vorbereitet) – Runtime Health V2, Adapter-Tests

- Noch nicht versioniert, getaggt oder veröffentlicht. Der Agent-Teil (`agent/src/runtime-health.mjs`) meldet Fähigkeiten, Komponentenzustand und Zeit, wertet die Antwort des Servers nur zur Anzeige und zum Sync-Takt aus und zeigt die Matrix im lokalen Cockpit. Reihenfolge: Server zuerst (Migration 070 läuft automatisch), danach Agent. Ein Agent 0.2.7 bleibt kompatibel; er meldet nur `commands`. Bericht: [RUNTIME-HEALTH-V2](RUNTIME-HEALTH-V2.md).

- **Vorbereitung 2027-01-01:** `agent/package.json` und Lockfile stehen auf **0.2.8**. Neu gegenüber 0.2.7: Runtime Health V2 (Fähigkeiten, Komponenten, Takt), Adapter-Snapshot im Health-Teil (`adapters`, Migration 075), Befehl `adapter.test` (lokale Fixture-Suites, kein Netz/Provider/KI), gemeinsamer sicherer Transport mit strukturierten Fehlern, source-aware Freshness, Quality-Engine-Ursachen. Nichts davon ist getaggt oder veröffentlicht.
- Server ist bereits deployt (main `3ca823f`, Deployment 2027-01-01); ein Agent 0.2.8 gegen diesen Server ist die vorgesehene Kombination, ein 0.2.7 bleibt kompatibel (meldet weder `adapter.test` noch Adapter-Snapshot; Adapter-Ausführungen ergeben `no_runtime`).
- Ablauf (jeder Schritt einzeln freigeben): 1. PR/CI/Merge dieser Version; 2. `deploy-strato` Trockenlauf mit `agent_packages=true`, `dry_run=true` (zeigt Dateiliste und SHA-256); 3. Tag `agent-v0.2.8`; 4. `release-docker` Trockenlauf, dann `confirm=RELEASE`; 5. Pakete über `deploy-strato` (`agent_packages=true`, `dry_run=false`; deployt auch die Website); 6. je Runtime Paket installieren bzw. Image-Digest tauschen; 7. Cockpit: Version 0.2.8 und Fähigkeit `adapter.test` sichtbar, dann `adapter_test_suite` mit Profil „Adapter Test Engineer“.
- Rückfall: vorheriges Paket 0.2.7 bzw. vorherigen Image-Digest; Daten bleiben erhalten. Support-Seiten mit festen Versionsnummern erst beim Release anpassen.

## Agent 0.2.7 – Engineering-Aufträge, Anreicherungs-Warteschlange, Befehlsmeldung (ADR-CONNECT-020, ADR-CATALOG-029)

- Version in `agent/package.json` und Lockfile: **0.2.7** (Tag `agent-v0.2.7` und Pakete erst nach Freigabe). Vorbereitung auf Branch `release/agent-0.2.7`; nichts ist getaggt, gebaut, gepusht oder ausgerollt. Die Support-Seiten nennen ab diesem Stand 0.2.7 – **vor dem Release kein Server-Deploy ohne Pakete**, sonst zeigen die Download-Links auf noch nicht vorhandene Dateien.
- Enthalten (seit `agent-v0.2.6`): Engineering-Aufträge (`engineering.run`) und Quellenprüfung (`catalog.probe`) mit Lease, Heartbeat und Abbruch; einheitliche Abrufregeln (Fetch Policy, Retry-After, robots.txt); dauerhafte Catalog-Datenbasis und Anreicherungs-Warteschlange mit Quittung; Anreicherung im LLM-Kontext mit deterministischer Priorisierung; **Meldung der ausführbaren Befehlsarten** (`commands`) im Sync. Die Zentrale beurteilt die Engineering-Fähigkeit daran statt an der Versionsnummer (Migration 068).
- Reihenfolge: Server zuerst (Migrationen bis 068 laufen automatisch, additiv), danach Pakete/Image. Ein älterer Agent bleibt kompatibel; er meldet keine Befehlsarten, die Diagnose fällt dann auf die Mindestversion 0.2.7 zurück (Annahme, nicht live geprüft).
- Prüfen nach dem Rollout: im Cockpit zeigt die Laufzeit „Engineering bereit“ ohne Versionshinweis; ein lokal aus dem Quellstand gestarteter Agent muss dafür neu gestartet werden, da er sonst weiter die alte Meldung sendet.
- Stand 2027-01-01: Release-Inhalt ist `main` (`91cc90e`), also einschließlich der Agent-Änderungen nach dem Versions-Bump (ACE-04..08: getrennte Telemetrie, atomarer Abschluss, Quality Report; Quellenfeld `maxRecords` 1–500). Eine Version 0.2.8 ist nicht nötig, weil 0.2.7 nie getaggt oder veröffentlicht wurde. Der Server läuft produktiv auf `589db73` (ohne Agent-Pakete deployt); Migrationen bis 069 sind Teil dieses Stands.
- Trockenlauf des Paketbaus (`deploy-strato`, `dry_run=true`, `agent_packages=true`, Lauf 53153088741): erfolgreich, SHA-256 der Pakete geprüft (damaliger Stand, überholt). **Veröffentlicht am 2027-01-01** (Details: `docs/DEPLOY-PROTOKOLL-2027-01-01.md`): Tag `agent-v0.2.7`; Image `ghcr.io/joergbrors/blogsite-agent:0.2.7`, Digest `sha256:2e5cbd953213798d46d7d8f51041e051f76b8d2a8e5d948f16dcc63f399e6985`, Cosign-Signatur und Provenance geprüft; Pakete über `deploy-strato` (Lauf 53162840667) ausgeliefert, msi `89068f5ee7d5e816c83f9adaa8d0271a2122f7b1c01a8ac2984c1f6a919313bc`, deb `2d28e725d9f5ad30cb9acb72f6bed7c7e2ff3c8599261d2a8e23f44dcc5d040f`. Installation und Lauf des Agents gegen echte Dienste sind nicht geprüft.
- Release-Schritte (Trockenlauf `release-docker`, Tag, Veröffentlichung, Server-Deploy mit Paketen) sind ausgeführt. Offen: Installation und Lauf des Agents, kein Live-Test gegen echte Dienste (auch nicht von `maxRecords` gegen NVD).

## Agent 0.2.6 – Teil-Update großer Artikel, Protokollkorrekturen (ADR-AI-011)

- Version in `agent/package.json` und Lockfile: **0.2.6** (Tag `agent-v0.2.6` und Pakete erst nach Freigabe). Der Server ist bereits auf dem passenden Stand (Deploy von `main` vom 2026-12-30); die Support-Seite „Agent installieren“ nennt ab diesem Stand 0.2.6 – **vor dem Release kein weiterer Server-Deploy ohne Pakete**, sonst zeigen die Download-Links auf noch nicht vorhandene Dateien. Der Release-Deploy (mit Paketen) liefert beides zusammen.
- Enthalten: Teil-Update großer Artikel (`research.contextDelta: auto`, Standard `off`, ADR-AI-011; Debug `research.delta*`), Protokollkorrekturen (unbekannte Kosten werden nicht als 0 geloggt, `batch_pending` zählt in `log-report.mjs` nicht als Fehler, PR #42).
- Auswirkung: Mit `off` unverändert. Mit `auto` sparen große Aktualisierungen Eingabe, Ausgabe und Laufzeit (Schätzung auf synthetischen Daten −78 % bis −88 % Eingabe); jede Unsicherheit ergibt ein Vollupdate (bis zu doppelte Kosten dieses Laufs), jeder 10. Lauf ist ohnehin voll.
- Prüfen nach dem Rollout: Komponente mit „Artikel aktualisieren“ auf „Aktualisierung großer Artikel: automatisch“ stellen, `AGENT_LOG=debug`, mehrere Läufe: `research.delta` (Entscheidung, Grund, Kapitel) und `research.delta.fallback` auswerten; Commvault-Text auf erhaltene Kennungen prüfen.

## Agent 0.2.5 – Ausgabelimits, Batch-Wiederholung, Token-Messung (ADR-AI-010)

- Version in `agent/package.json` und Lockfile: **0.2.5** (Tag `agent-v0.2.5` und Pakete erst nach Freigabe). Der Server ist bereits auf dem passenden Stand (Deploy von `main` vom 2026-12-30, Migration 061 läuft automatisch); Support-Seiten nennen bis zum Release 0.2.3.
- Enthalten: neue Ausgabelimits (quick 3000, standard 8000, detail 12000, deep 16000), einmalige Wiederholung abgeschnittener Batch-Läufe mit größerem Limit, Meldung gemessener Token je Lauf (Panel „Token-Größe“ je Komponente), ausführlicheres Debug-Protokoll (`llm.input`, `research.items`, `run.sys`, `batch.*`).
- Auswirkung: Ausgabelimits sind höher (mehr mögliche Ausgabekosten je Lauf); eine Batch-Wiederholung kostet bis zu doppelt. Ein älterer Server kennt `ai_mode` `batch` und die neuen Felder nicht, deshalb Server zuerst (erledigt).
- Prüfen nach dem Rollout: `AGENT_LOG=debug` setzen, einen Lauf ausführen, `llm.input` auswerten (Ursache des Eingabe-Overheads), Panel „Token-Größe“ der Komponente öffnen.

## Agent 0.2.4 – Research Engine V3 Stufe 1 und Betriebsprotokoll (ADR-AI-008/009, ADR-AGENT-009)

- Version in `agent/package.json` und Lockfile: **0.2.4** (Tag `agent-v0.2.4` und Pakete erst nach Freigabe). Der Server ist bereits auf dem passenden Stand (Deploy von `main` vom 2026-12-29); Support-Seiten nennen bis zum Release 0.2.3.
- Enthalten: Stufe 1 der Research Engine V3 und das Betriebsprotokoll (siehe unten). Beides ist standardmäßig aus; bestehende Komponenten und Installationen verhalten sich unverändert.
- Inhalt: Token-Budget mit Wiederholungsleiter, Verbrauch fehlgeschlagener Versuche wird gebucht, optional kapitelweise Artikelerzeugung (`research.chapterMode: auto`) und kompakter Kontext (`research.contextFormat: compact`). Beide Einstellungen sind standardmäßig aus; bestehende Komponenten laufen unverändert.
- Reihenfolge: Server zuerst (erledigt), dann Agent-Pakete. Ein älterer Agent ignoriert die neuen Felder.
- Prüfen nach dem Rollout: Komponente mit Tiefe „tief“ und `chapterMode: auto` einmal ausführen; Laufprotokoll zeigt je Kapitel einen Aufruf. Kosten fehlgeschlagener Versuche erscheinen in den Laufkosten.

### Betriebsprotokoll (ADR-AGENT-009)
- Neu: `AGENT_LOG=off|info|debug` (Standard aus), `AGENT_LOG_DIR`, `AGENT_LOG_KEEP_DAYS` (höchstens 3), `AGENT_LOG_MAX_MB` in `agent.env`; Neustart nötig. Dateien: Windows `C:\ProgramData\BlogSite Agent\data\logs`, Debian `/var/lib/blogsite-agent/logs`, Docker `/data/logs`. Täglich werden Vortage gzip-komprimiert, Dateien älter als 3 Tage gelöscht.
- Bestehende `agent.env` bleiben bei Updates unverändert; die auskommentierten Zeilen stehen nur in neuen Installationen und müssen sonst von Hand ergänzt werden.
- Auswertung: `node agent/bench/log-report.mjs <Ordner> --md` (liest auch `.gz`). Das Protokoll enthält nur Zahlen und Kennungen, keine Inhalte.

## Mindestversion für Engineering-Aufträge
Der Befehl `engineering.run` (autonomer Engineering-Auftrag, AP11) fehlt im veröffentlichten Agent 0.2.6; er ist erst in der nächsten Version (vorgesehen 0.2.7, noch nicht veröffentlicht) enthalten. Ältere Agents ignorieren Engineering-Aufträge; die MCP-Diagnose meldet dann VERSION_MISMATCH. Reihenfolge wie immer: zuerst den Server deployen (Migrationen 066/067 laufen automatisch), dann den Agent. Details: [MCP-SCOPE-MANAGEMENT](MCP-SCOPE-MANAGEMENT.md).
