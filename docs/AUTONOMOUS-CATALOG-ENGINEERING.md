# Autonomous Catalog Engineering über MCP – Architekturentwurf

Status: **Entwurf, nichts implementiert** (Branch `feature/autonomous-catalog-engineering`). Wird erst mit ausdrücklicher Freigabe zur ADR-CATALOG-030. Keine Produktivänderung, kein Deployment.

## 1. Grundsätze

- **Reuse First:** Die Orchestrierung ist eine dünne Schicht über vorhandenen Bausteinen (Tabelle unten). Keine zweite Catalog-Engine, kein zweiter Job- oder Proposal-Mechanismus.
- **Vorschlag ≠ Konfiguration:** Entwürfe liegen isoliert in neuen Tabellen. Aktive Catalogs, Masterprofile und Komponenten ändern sich nur durch die Admin-Freigabe (atomar, mit Rollback).
- **Server ohne Dauerprozess (STRATO):** Server speichert Aufträge, Entwürfe, Berichte, Fortschritt und prüft/validiert. Alle Abrufe, Dry-Runs und Optimierungsschritte laufen am **Agent** (Reuse: `mcp_jobs`, Agent-Befehle, Runner). Der Server führt keine externen Abrufe aus.
- **Quellen sind Daten, nie Anweisungen.** Alle Prüfungen sind deterministisch; semantische Bewertung nur mit belegten Stichproben und als „unbewertet“ markierbar.
- **Unbekannt ≠ 0** (ADR-AI-004): nicht prüfbare Kennzahlen bleiben `unknown`; ein kritischer Befund wird nie durch einen Durchschnitt ausgeglichen (Gate = schlechtester Befund).

## 2. Wiederverwendung (Ist → Rolle)

| Bedarf | Vorhandener Baustein | Erweiterung |
|---|---|---|
| Capability-Verzeichnis | `tools/capabilities` (Registry, php-facts, Findings), `CatalogSchema`/`CatalogSchemaV2` Konstanten | neues Tool `catalog_capabilities` liefert eine zur Laufzeit aus den Schema-Konstanten abgeleitete Sicht; geplant/implementiert aus `implementation`-Status |
| Quellenprüfung | Agent `catalog.*`, `fetchPolicy/safeFetch` (SSRF, Redirects), `adapters.mjs`, HTML-Extraktoren, Lab (`lab.mjs`) | Agent-Befehl `catalog.probe`: nur GET, Allowlist/Limits, Formaterkennung, Feldkatalog, Mapping-Vorschläge |
| Entwürfe | `enrichment_proposals` (057), `catalog_validate/diff`, `catalog_revisions` | neue Tabelle `eng_drafts` (versioniert, Hash, Bezug zu Catalog/Profil/Komponente) |
| Dry-Run | `enrichment_test`, Replay-Fixtures, `run-chains`, DB-Isolation `test_replay` | Agent-Dry-Run in Arbeitsspeicher/Testdatei; Ergebnisse nur als Bericht, nie in aktive Tabellen |
| Asynchrone Jobs | `mcp_jobs` (062: Lebenszyklus, `payload_hash`, Abbruch) | neue Jobart `engineering_run`; Idempotenz über `payload_hash` |
| Workflow-Fortschritt | `mcp_jobs` + `eng_runs/eng_steps` | persistente Schritte, fortsetzbar |
| Freigabe | `EnrichmentMaster::propose/apply`, Admin `/admin/anreicherung`, Audit | zentraler Bereich „Freigaben“ im Cockpit (ADR-UX) |
| Monitoring | `EnrichmentMonitor`, ADR-MONITOR-002 | Drift/Qualitätsabfall → automatischer Vorschlag (kein Aktivieren) |

## 3. Datenmodell (neue Migration 064, additiv, `IF NOT EXISTS`)

- `eng_runs` (id ULID, goal, state `queued|running|paused|done|failed|cancelled|exhausted`, owner, budget_json, used_json, iteration, created/updated).
- `eng_steps` (run_id, step `analyze|discover|probe|draft|validate|dryrun|score|diagnose|revise|compare|propose`, iteration, state, input_hash, result_ref, error_code, ms, requests).
- `eng_drafts` (id, run_id, version, target_kind `catalog|profile|component`, target_key, config JSON, config_hash, parent_hash, status `draft|tested|submitted|approved|rejected|rework`).
- `eng_reports` (draft_id, kind `source|rule|component`, metrics JSON, verdict, findings JSON, evidence refs; unveränderlich, Hash).
- `eng_approvals` (draft_id, config_hash, decision, decided_by, decided_at, snapshot_ref): Freigabe gilt **nur** für `config_hash`.
- Beweisdaten (Beispiele, Fixtures) nur öffentlich/synthetisch; private Daten gelangen nie in diese Tabellen.

## 4. MCP-Orchestrierungsschicht (kompakt, `detail=summary|standard|full`, Pagination)

Neu: `catalog_capabilities`, `engineering_start` (idempotent, Budgets), `engineering_status`, `engineering_resume`, `engineering_cancel` (nutzt `job_cancel`), `source_probe`, `source_preview`, `draft_get/list/diff`, `draft_validate`, `draft_test`, `quality_report_get`, `draft_submit` (Freigabeantrag). Wiederverwendet: `catalog_validate/diff/lookup/search`, `enrichment_test/status`, `job_get_status/result`, `knowledge_*`. Strukturierte Fehlercodes (`budget_exhausted`, `source_unreachable`, `unsupported_config`, `not_authorized` …). **Kein** MCP-Tool aktiviert Konfigurationen; `catalog_update`/`catalog_rollback` bleiben unberührt und für diese Rolle nicht freigegeben.

Neuer Scope `engineering:propose` (least privilege); Aktivierung nur Admin-Session mit CSRF.

## 5. Quality Gate

Berechenbare, in `quality-profile.json` konfigurierbare Kennzahlen je Quelle/Regel/Komponente: Erreichbarkeit, Aktualität (Alter des neuesten Eintrags), Mapping-Vollständigkeit (Pflichtfelder), Extraktionsquote, Dublettenrate, CVE-/Versionsabdeckung, Provenienz-Quote, Konsistenz zwischen Quellen, MCP-/LLM-Verfügbarkeit (Dry-Run bis Kontext), Laufzeit/Requests/Kosten (geschätzt und gemessen getrennt). Verdikt je Prüfung `pass|fail|unknown`; Gesamt = schlechtester Befund; sicherheitskritisch ⇒ Freigabe blockiert. Wiederverwendung der Statuslogik aus `tools/capabilities/evaluate.mjs` (getestete Auswertung inkl. synthetischer Fehlerfälle).

## 6. Optimierungszyklus

Zustandsautomat über `eng_steps`; je Iteration nur betroffene Schritte (Hash-Vergleich der Eingaben). Grenzen: `maxIterations`, `maxRequests`, `maxSeconds`, `maxCostEur` (unbekannte Kosten = `unknown`, blockieren nicht stillschweigend, Limit auf Requests/Zeit bleibt). Korrekturen sind regelbasiert (Mapping-Pfad aus Feldkatalog, Filter lockern/verschärfen, alternative Quelle, Lookup ergänzen) – kein freies LLM-Raten ohne Freigabe. Erschöpft ⇒ Ende mit Befund und Empfehlung.

## 7. Sicherheit

SSRF/DNS/Redirect-Schutz und Host-Allowlist unverändert (`safeFetch`); Secrets hostgebunden und nie in Entwürfen/Berichten; Limits für Requests/Größe/Zeit/Parallelität am Agent; Prompt-Injection: Quelltext nur als Daten, begrenzt und bereinigt (vorhandene `clean`-Pfade); Audit-Einträge append-only mit Hash; Test-/Produktivdaten getrennte Tabellen und DB (`test_replay`); keine automatische Veröffentlichung.

## 8. Freigabebereich (Cockpit)

Seite „Freigaben“: Ziel, Auftrag, Quellenprüfung, Konfiguration, Diff zur aktiven Version, Beispiele, Qualitätsbericht, Testnachweise, offene Findings, Kosten/Laufzeit (geschätzt/gemessen getrennt), Optimierungsverlauf, betroffene Objekte. Aktionen: freigeben+aktivieren, ablehnen, Nachbearbeitung, weitere Tests, Vergleich, Wiederherstellung. Aktivierung in **einer Transaktion** über alle zugehörigen Konfigurationen mit Revisionssnapshot; Fehler ⇒ vollständiger Rollback. Hash-Abweichung ⇒ erneute Prüfung. Gestaltung nach Designsystem (ADR-UX, keine Inline-Styles, Tastatur, Mobile).

## 9. Kontinuierliche Verbesserung

Geplanter Agent-Lauf (Scheduler) vergleicht Metriken aktiver Catalogs mit dem Qualitätsprofil; Abweichung ⇒ Entwurf plus begrenzter Test, Status `submitted`. Aktive Konfiguration bleibt unverändert.

## 10. Arbeitspakete (je ein lokaler, getesteter Commit)

1. ADR-CATALOG-030 + `catalog_capabilities` + Capability-Verzeichnis-Test (Abgleich mit Schema).
2. Migration 064 + Repository (`eng_*`), Unit-Tests inkl. Hash-Bindung der Freigabe.
3. Agent `catalog.probe` + Formaterkennung/Feldkatalog/Mapping-Vorschläge (Fixtures: synthetisch + aufgezeichnet).
4. Entwurfs-Tools (`draft_*`, Validierung, Diff) + Berechtigungstests.
5. Dry-Run-Kette Discovery→LLM-Kontext mit Schritt-Telemetrie (Reuse Replay).
6. Quality Gate + Profil + Selbsttest mit synthetischen Fehlerfällen.
7. Workflow-Zustandsautomat, Budgets, Fortsetzen/Abbrechen, Idempotenz.
8. Freigabebereich (Cockpit) + atomare Aktivierung + Rollback + Fehlschlag-Test.
9. Monitoring/Drift-Vorschläge.
10. Abnahmefälle Apple, Commvault, Azure, Security Radar (Fixtures/Replay, keine Live-Abrufe) in Capability Coverage; Abnahmebericht.

## 11. Offene Entscheidungen (bitte klären)

- Ob Kosten-Limits (EUR) in Phase 1 nur Request-/Zeit-Limits ersetzen (empfohlen: ja, Kosten nur erfasst).
- Neuer Scope `engineering:propose` und Rollenzuordnung.
- Ob die „Freigaben“-Seite die bestehende Vorschlagsliste unter `/admin/anreicherung` ablöst oder ergänzt (empfohlen: ergänzt, gleiche Tabelle als Quelle wird später migriert).
- Ob echte GET-Live-Probes je Auftrag einzeln freigegeben werden müssen (empfohlen: ja, Standard = Fixtures/Replay).

## 12. Umsetzungsstand

- AP1 `catalog_capabilities`, ADR-CATALOG-030 (Entwurf) · AP2 Migration 064 + `EngineeringStore` · AP3 `catalog.probe` am Agent · **AP4** MCP-Werkzeuge `engineering_start/status`, `source_probe`/`source_probe_result`, `draft_save/get/list/validate/diff/submit` (Scope `engineering:propose`: nur persönliche Tokens von Administratoren, nie über OAuth, Tokenlaufzeit wie `catalog:admin`, standardmäßig aus; Läufe gehören ihrem Besitzer; schreiben nur in `eng_*`; Audit je Schreibaktion). Offen: AP5–AP10.
- **AP5** `agent/src/catalog/dryrun.mjs`: isolierter Dry-Run über zwölf Stufen (discovery → … → llm_context) mit Telemetrie je Stufe (Eingabe/Ausgabe, Fehlercodes, Laufzeit, Requests, Cache-Treffer, Datenlücken). Fixtures standardmäßig; Live-GET nur mit `allowLive` und hartem Request-Limit; nur GET, keine Schreibzugriffe, leerer verworfener Zwischenspeicher. `persistence`/`knowledge`/`mcp` sind ohne eigene Senke **simuliert** und zählen nie als bestanden (serverseitig durch PHP-Tests belegt). `compareRuns` vergleicht Läufe stufenweise. Anbindung an den Workflow (Agent-Befehl mit Entwurfs-Konfiguration) folgt in AP7.
- **AP6** `agent/src/catalog/quality.mjs` + `quality-profile.json`: Quality Gate je Quelle (erreichbar, Datensätze, Aktualität, Datums-/URL-Abdeckung, Dubletten, Mapping), je Regel (Fehlerquote, Provenienz, gemessene Requests/Bytes) und Komponente (Kette ohne fehlgeschlagene Stufe, Kennungen im LLM-Kontext, Quellenkonsistenz, Budget, Tokens, Sicherheitsprüfung der Konfiguration). Schwellen konfigurierbar; **kein Durchschnitt**: Gesamturteil = schlechtester Befund, kritische Befunde (Erreichbarkeit, Zugangsdaten, nicht öffentliche Hosts, automatische Veröffentlichung, fehlgeschlagene Stufe) blockieren; nicht prüfbare Werte bleiben `unknown` (z. B. MCP-Verfügbarkeit, Geldkosten). Belege: Stichproben mit Quelle/URL je Prüfung. Selbsttest mit synthetischen Fehlerfällen.
- **AP7** `agent/src/catalog/engineer.mjs`: persistenter Optimierungszyklus (analyze → probe → draft → validate → dryrun → score → diagnose → revise → compare → propose). Grenzen für Iterationen/Requests/Laufzeit (Obergrenzen fest), Zustand nach jedem Schritt gesichert (`fileState`, atomar), unveränderte Schritte werden beim Fortsetzen nicht wiederholt, Pause/Abbruch über `shouldStop`. Regelbasierte Korrekturen: alternative Quelle, Mapping aus Probe, Filter entfernen, Regel mit hoher Fehlerquote deaktivieren; nicht behebbare Datenqualität endet mit Befund und Handlungsempfehlung. Server: `engineering_resume`, `engineering_cancel`, `quality_report_get` (fehlende Berichte = nicht nachgewiesen). **Grenze:** die Übermittlung der am Agent berechneten Dry-Run-/Qualitätsberichte an den Server ist noch nicht gebaut; MCP-Clients dürfen sie bewusst nicht selbst schreiben. Bis dahin liegt serverseitig nur der Konfigurationsbericht vor.
- **AP8** Cockpit „Freigaben“ (`/admin/freigaben`, Sidebar-Eintrag; Anzeigen `control.view`, Entscheiden `workload.manage`, CSRF, Ratenbegrenzung, Audit; keine Inline-Styles, vorhandene Muster): Ziel, Rechercheauftrag, Quellen, Konfiguration, Diff zur aktiven Version, Berichte (config/dryrun/quality, fehlende = „nicht nachgewiesen“), offene Befunde, Kosten (geschätzt unbekannt, gemessen Requests/ms getrennt), Optimierungsverlauf, betroffene Objekte. `EngineeringActivator`: Freigabe gilt nur für den gesehenen Hash; alle eingereichten Entwürfe eines Laufs werden in **einer Transaktion** aktiviert (Fehler ⇒ vollständiger Rollback, belegt durch Test mit injiziertem Fehler); Sicherheitsbefunde und `fail`-Berichte blockieren; fehlende Nachweise nur mit ausdrücklicher Bestätigung; Ablehnen, Nachbearbeitung/weitere Tests, Wiederherstellen (Snapshot der Vorversion; neuer Catalog wird deaktiviert). Neue Entwurfsversion ersetzt frühere (`superseded`).
- **AP9** `EngineeringMonitor` + `tools/engineering-monitor.php` (Cron-fähig, `--dry`) + Schaltfläche „Jetzt prüfen“: erkennt bei aktiven Catalogs Quellenfehler, Schema-Drift, veraltete Abrufe, hohe Fehlerquote der Anreicherung, steigende Requests (Vorwoche) und fehlende Anreicherungen (Schwellen konfigurierbar, fehlende Messwerte lösen nichts aus). Ergebnis: höchstens 5 idempotente Verbesserungsaufträge je Lauf und Woche (`eng_runs`, Besitzer `system:monitor`, Zustand `queued`); die aktive Konfiguration bleibt unverändert, Quelldaten werden weiter nach Zeitplan aktualisiert. Die Ausführung des Auftrags am Agent (Optimierungszyklus, Entwurf, Einreichen) ist an die in AP7 genannte Berichtsübermittlung gebunden und noch nicht automatisch verdrahtet.
- **AP10 Abnahme** (`agent/test/engineering-acceptance.test.mjs`, `tests/Unit/EngineeringCompatTest.php`, Capability-Gruppe `engineering`): acht synthetische Fälle (Apple, Commvault als synthetische Variante auf Beispiel-Hosts, Azure mit Ersatzquelle, Security Radar mit Quellenabgleich, unerreichbare/ungültige Quellen, unvollständige Daten, Budgeterschöpfung, Dry-Run aller RSS/Atom-Quellen der Vorlagen) und PHP-Kompatibilität aller mitgelieferten Vorlagen als Entwurf (Hash stabil, keine Catalog-Versionen erzeugt). Ergebnisse: `artifacts/capability-coverage/engineering-acceptance.json` (`synthetic: true`, `live: false`). Gruppe `engineering`: 76 bestanden, 0 fehlgeschlagen. **Grenzen:** keine Live-Abrufe, kein echter Anbieter/Modelllauf, kein MCP-Client, nichts deployt; Übertragung von Agent-Berichten zum Server und automatische Verdrahtung des Monitors mit dem Optimierer sind nicht gebaut.

- **AP11 Agent-Server-Integration** (Migration 065, `EngineeringJobs`, Agent-Befehl `engineering.run`, `engineering-job.mjs`): Aufträge werden per Befehl zugestellt, atomar mit Lease beansprucht (120 s, höchstens 3 Versuche), Heartbeat mit monotonem Budget und Stoppsignalen (Abbruch/Pause/Budget/Lease verloren), Berichte hash- und versionsgebunden, idempotent per Schlüssel, Herkunft `agent`; Abbruch gewinnt gegen Abschluss. MCP: `engineering_start` startet in einem Aufruf.
- **AP12 Server-Replay** (`EngineeringReplay`): Persistenz, Wissensabfrage und MCP-Antwort (`knowledge_get_item`) laufen real in einer immer zurückgerollten Transaktion mit Wegwerf-Catalog; private Catalogs werden nicht wiedergegeben (`private_not_replayed`); die LLM-Kontext-Stufe nutzt die Serverdaten. Nicht erreichbare Senke ⇒ Stufe bleibt `simulated` und zählt nicht als bestanden.
- **AP13 Autonomer Zyklus**: Monitor-Aufträge tragen ihre Eingabe (`needs: live_approval`); `engineering_list/adopt/dispatch/overview` erlauben externen MCP-Agenten Übernahme, Retest und vollständigen Freigabeantrag; Budgets sind kumulativ; aktive Konfiguration ändert nur der Admin.
- **AP14 Fetch Policy** (`gateway/fetch-governor.mjs`): versionierter User-Agent mit Zweck, Host-Pausen, Retry-After-Sperre, robots.txt (RFC 9309), Cache, hostgebundene Zugangsdaten, SSRF-/Schema-Prüfung, Größen-/Zeitgrenzen; alle Abrufpfade (Catalog, Lookup, Anreicherung, Probe, Dry-Run, Discovery) laufen darüber; Nutzungsbedingungen werden berichtet, nicht automatisch ausgewertet.
- **AP15 Cockpit**: Aufträge, Fortschritt, Quellenprüfung, Herkunft/simuliert, Versionsverlauf im Freigabebereich.
- **AP16 Abnahme**: Browser-E2E (23 Prüfungen, Desktop/Mobil/Tastatur) und MCP-Transport-E2E (18 Prüfungen inkl. Auth und Scope) gegen eigene isolierte Server; sie fanden zwei echte Fehler (falscher Namespace in `EngineeringRoutes` ⇒ 500 auf `/admin/freigaben`; fehlende POST-Erlaubnis ⇒ 405 bei allen Entscheidungen), beide behoben und per Test abgesichert. Befundentscheidungen: `docs/ENGINEERING-FINDINGS-DECISIONS.md`. **Grenzen:** keine Live-Quellen, keine echten Anbieter/MCP-Clients, nichts deployt.

- **MCP-Berechtigungen und Einrichtung** (ADR-CONNECT-020): Die Aussage „nur persönliche Tokens“ aus AP4 gilt nicht mehr uneingeschränkt: `engineering:propose` kann auch ein einzeln durch einen Administrator freigegebener OAuth-Client erhalten (Zugriff 15 Minuten, sofortiger Entzug, keine Eskalation); `catalog:admin` bleibt persönlich. Profil „Autonomous Catalog Engineer“, Setup-Schritt, Cockpit-Assistent und Diagnose: [MCP-SCOPE-MANAGEMENT](MCP-SCOPE-MANAGEMENT.md). Alle 17 Engineering-Werkzeuge sind in Profil, Diagnose und Browser-E2E (`mcp-scope-ui`) abgedeckt; die Freigabe bleibt ausschließlich im Cockpit.

- **ACE-01..03 (Fixtures, Diff, Abnahme)**: `fixtures`/`alternatives` in `engineering_start`/`engineering_dispatch` sind typisierte dynamische Maps (Schlüssel = http(s)-URL, höchstens 60 Einträge je Fixture-Map, je Eintrag `status`/`headers`/`body`, Gesamtgröße höchstens 2.000.000 Zeichen; unbekannte Felder und Nicht-http(s)-Schlüssel werden abgelehnt; SSRF-/Host-Policy unverändert, im Fixture-Modus kein Netzwerkzugriff). Migration 069 weitet `eng_runs.input` auf MEDIUMTEXT. `CatalogDiff` liefert den semantischen Vergleich (Bereich, Art, vorher/nachher, Sicherheitsflag, Geheimnisse maskiert, Host-/Pfad-/Typlisten als Mengen) identisch für MCP (`draft_diff`, `catalog_diff`), Aktivierung und Freigabe-Cockpit. Abnahme `tests/e2e/ace-apple.mjs` (29 Prüfungen): 14 synthetische Fixtures zu neun Apple-Quellen, echter Agent-Job gegen echten `AgentPush`-Code, Stufe `lookup` ausdrücklich **übersprungen** (keine Lookup-Regel), keine simulierten Stufen, 0 Netzwerkversuche, Berichte hashgebunden, Urteil `unknown`, keine Aktivierung. **Grenzen:** der produktive Lauf und der Live-Catalog sind nicht zugänglich; die neunte Quelle ist synthetisch; Transport-Authentisierung (mTLS) ist nicht Teil des Tests.

- **ACE-04..08 (Telemetrie, Abschluss, Quality Gate)**:
  - **Telemetrie (ACE-04):** `used` eines Auftrags trennt `requests` (nur externe Abrufe; allein dieses Feld zählt gegen `maxRequests`), `fixtureHits` (Fixture-Zugriffe, kein Netzwerk), `cacheHits`, `cycles` (Prüfdurchläufe aus Dry-Run und Bewertung), `iterations` (Nachbesserungsrunden) und `wallMs` (tatsächliche Laufzeit aus der Uhr; `seconds` daraus abgeleitet). Der Dry-Run meldet `usage.externalRequests/fixtureHits/cacheHits/durationMs` (`usage.requests` bleibt als Summe aller Zugriffe der Fetch-Schicht) sowie `dataSource` (Modus fixture/live). Heartbeat und Abschluss übertragen die Werte nur wachsend; Fixture-Zugriffe lösen nie den Budgetstopp aus. Fixture-Modus und Simulation sind getrennte Aussagen: `dataSource.mode` sagt, woher die Daten kamen, `simulation.simulatedStages/executedStages/skippedStages`, welche Stufen wirklich liefen.
  - **Atomarer Abschluss (ACE-05):** `finish` nimmt `used` und `progress` entgegen und schreibt Zustand, Verbrauch und finalen Fortschritt (`status` = Endzustand, `final: true`) in einer Anweisung. Beim Lesen (`engineering_overview`, Cockpit) wird der Fortschritt zusätzlich auf den Zustand normalisiert, sodass auch ältere Zeilen nie „running“ bei abgeschlossenem Auftrag zeigen.
  - **Quality Checks (ACE-06):** neues Urteil `not_applicable` (mit Begründung) für nicht benötigte Prüfungen (Lookup-Stufe ohne Lookup-Regel, Kosten einer Regel ohne Modellaufruf, Quellenkonsistenz ohne in mehreren Quellen vorkommende Kennung, Kennungen im Kontext ohne Kennungen); es zählt weder als bestanden noch als unbekannt. `mcp_availability` wird aus dem Server-Replay über den echten MCP-Pfad (`knowledge_get_item`) belegt, ohne Replay bleibt sie `unknown`; `server_replay_consistent` prüft, dass der Server genau die Datensätze des Dry-Runs übernommen hat.
  - **Quality Report (ACE-07):** bis 500 Befunde je Bericht (worst first) mit `value`, `threshold`, `op`, `scope`, höchstens drei Belegen und Begründung; Berichtsmetriken enthalten Gesamtzahl, Urteilsverteilung, `findingsTruncated` und die verwendeten Grenzwerte. `quality_report_get` liefert `counts` (Gesamtzahl je Urteil, Gesamtzahl an der Quelle, `truncatedAtSource`), `findingsPage` (total, returned, offset, limit, hasMore, filter), `thresholds`, `metrics` und akzeptiert `kind`, `verdict`, `offset`, `limit`.
  - **Bewertung (ACE-08):** `EngineeringReadiness` trennt *Einreichbarkeit* (kein fehlgeschlagener aktueller Bericht irgendeiner Art), *Prüfvollständigkeit* (config, dryrun, quality aktuell, dryrun/quality vom Agent, keine simulierte Stufe, nicht abgeschnitten) und *Aktivierungsbereitschaft* (`not_ready`, `conditional`, `ready`; `ready` nur ohne Lücken und ohne `unknown`). Fehlende oder simulierte Pflichtnachweise ergeben höchstens `conditional`. Die Aktivierung bleibt eine Entscheidung des Administrators im Cockpit; Bereitschaft ist keine Freigabe. Anzeige in `quality_report_get`, `draft_submit` und im Freigabe-Cockpit.
  - **Nachweis:** `agent/test/ace-quality.test.mjs`, `tests/Unit/EngineeringQualityGateTest.php`, `tests/e2e/ace-apple.mjs` (jetzt 41 Prüfungen inkl. Isolation: keine Zeile in aktiven Catalog-/Knowledge-Tabellen). Der Referenzlauf FQ00SR0BGW70ZX61DXBKDCWSZB (Apple V2, Entwurf 1002) ist lokal nicht zugänglich; die Nachweise stammen aus dem synthetischen Apple-Lauf.

