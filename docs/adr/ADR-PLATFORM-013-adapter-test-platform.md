# ADR-PLATFORM-013 – Adapter-Registry und Adapter-Test-Runner

Status: vorgeschlagen (Kern umgesetzt) · Bezug: ADR-PLATFORM-011/012, ADR-CATALOG-030, ADR-CONNECT-021

## Kontext
Die DEV-Fehler der Engineering-Läufe (GMM-600) zeigten: Transportpfade (Probe, Catalog-Fetch, Dry-Run, Enrichment) waren nicht nachweisbar identisch, Testergebnisse waren nicht an Runtime-Version und Ausführung gebunden, und veraltete Ergebnisse wurden als aktuell wiederverwendet. Es gibt bereits eine Capability-Registry (`tools/capabilities`, Kennungen in `coverage-map.json`) und viele Einzeltests, aber keine abfragbare Adapterliste und keinen generischen Runner.

## Entscheidung
1. **Registry** (`agent/src/adapters/registry.mjs`): zentrale, per Discovery abfragbare Liste der tatsächlich vorhandenen Adapter mit ID, Typ, Version, Build-Commit, Capabilities (Kennungen der bestehenden Capability-Registry), Konfigurationsschema, Abhängigkeiten, unterstützten Testarten, Health und `runnerBinding` (`available`, `planned`, `none`). Nicht Unterstütztes (z. B. PDF) steht ausdrücklich mit `supported:false`. Keine festverdrahteten UI-Listen.
2. **Runner** (`agent/src/adapters/runner.mjs`) in der bestehenden externen Agent-Runtime (kein Dauerprozess auf STRATO). Testarten: fixture, contract, integration, live, parity, regression, fault. Tests rufen exakt den produktiven Adaptercode auf; Fehler werden über den eingespeisten Transport (`fetchImpl`) und Fake-DNS injiziert, nie über eine zweite HTTP-Implementierung.
3. **Suiten** sind deklarative, versionierte JSON-Dateien (`agent/suites/*.suite.json`, Schema `agent/schemas/adapter-suite.schema.json`); Einzeltest (`--only`), Adapter-Suite und gesamte Suite-Liste.
4. **Berichte** (`adapter-report.schema.json`): je Ausführung neue `executionId`; Adapter-/Suite-Version, Build, Runtime, Konfigurationshash, Zeiten, Versuch, Modus, Status (PASS, FAIL, UNKNOWN, SKIPPED, NOT_APPLICABLE), Kategorie (runtime, security, transport, parsing, mapping, data_quality, configuration, harness), Code, bereinigte Ursachenkette, Messwerte, erwartet/tatsächlich, Empfehlung. `contentHash` erlaubt Deduplizierung; die Referenz bleibt je `executionId`. Nicht ausgeführt heißt nie PASS; das Gesamturteil ist nur bei vollständigem PASS `PASS`.
5. **Isolation/Sicherheit:** Fixture-Modus ohne Netz, Provider und KI-Kosten (Test belegt 0 Netzaufrufe). Live nur mit `allowLive`, HTTPS, Host-Allowlist und Budgets – im Kern **nicht implementiert** (SKIPPED). Keine Aktivierung/Veröffentlichung. Keine Secrets oder Query-Parameter in Berichten.
6. **CI:** `npm run adapters:gate` (Pflicht-Suiten transport-faults und source-parity-gmm) läuft in `ci-agent`; ein FAIL bricht ab.

## Bewusst noch nicht umgesetzt (Folgeschritte)
Persistenz der Berichte auf dem Server (Migration), Adapter Health Center (Cockpit und lokale Agent-Oberfläche), geplante Health-Checks, die zehn MCP-Werkzeuge (`adapter_list`, `adapter_get`, `adapter_health`, `adapter_test`, `adapter_test_suite`, `adapter_test_status`, `adapter_test_report`, `adapter_compare`, `adapter_regression_list`, `adapter_runtime_info`) mit getrennten Lese-/Ausführungsrechten, Live- und Integrationstests, Runner-Anbindung für Enrichment, Lookup und KI-Provider (kostenpflichtig nur ausdrücklich), Release-Gate gegen die installierte Runtime.

## Folgen
Ein Adapter gilt erst dann als „getestet“, wenn eine Suite mit `runnerBinding:available` ihn abdeckt; `planned`-Adapter sind sichtbar als Lücke markiert.

## Nachtrag: lesende MCP-Tools (adapter_list/get/health/runtime_info)

- Scope `catalog:review`, rein lesend. STRATO führt nichts aus: die Runtime meldet einen kompakten Adapter-Snapshot (`adapters`, max. 40 Einträge, ohne Secrets) im Health-Teil von `agent.sync`; Speicherung in `connect_runtime.adapters_json/adapters_at` (Migration 075).
- Ohne aktuellen Snapshot (älter als 15 Minuten oder nie gemeldet) wird nie „ready“ angezeigt, sondern „unknown“ (ADR-AI-004).
- Ausführende Tools (`adapter_test*`) sind nicht Teil dieses Schritts.

## Nachtrag: ausführende Tools (adapter_test, adapter_test_suite, adapter_test_status, adapter_test_report)

- Eigener Scope `adapter:test`: nur persönliches Token eines Administrators (`PERSONAL_ONLY`, `PRIVILEGED`, Berechtigung `workload.manage`); weder über OAuth noch über Public MCP erreichbar, standardmäßig ausgeschaltet.
- STRATO führt nichts aus: der Server legt nur den Befehl `adapter.test` (Parameter `suite` oder `adapter`) für eine bereite Runtime an (Fähigkeit `adapter.test`, Auswahl über RuntimeAssessment; optional `runtime`). Höchstens 5 offene Aufträge je Administrator; jeder Start wird im Audit vermerkt.
- Der Agent führt ausschließlich Fixture-Suites lokal aus: kein Netz, keine Provider, keine KI, kein Live-Test (`allowLive` wird nie gesetzt). Quittung ≤ 2048 Zeichen (Zähler, Gesamtergebnis, fehlgeschlagene und nicht ausgeführte Tests, Runtime-Version); der vollständige Bericht liegt am Agent unter `adapter-reports/`.
- Gesamtergebnis: nur `PASS`, wenn alle Tests bestanden; ohne Quittung `UNKNOWN`, abgelehnt/fehlgeschlagen `FAIL`. `SKIPPED`/`NOT_APPLICABLE` sind kein PASS. Alte Agents ohne `adapter.test` werden nicht angesprochen (`no_runtime`).
- Offen: Live-/Integrationstests, serverseitige Berichtsablage, `adapter_compare`, `adapter_regression_list`, Health-Center-UI.

## Nachtrag: Discovery, Profile und Diagnose (P0 Adapter MCP Discovery)

Ursachen, warum Adapter-Werkzeuge in `catalog_capabilities` standen, aber nicht aufrufbar waren:

1. **Scope:** Die lesenden Adapter-Werkzeuge verlangen `catalog:review`; das Profil `catalog_engineer` trägt nur `engineering:propose` (impliziert nur `enrichment:propose`). Lösung ohne Rechteausweitung: je Werkzeug ein ausdrücklicher Alternativ-Scope (`Profiles::TOOL_ALT_SCOPES`, nur `adapter_list/get/health/runtime_info` mit `engineering:propose`); alle anderen `catalog:review`-Werkzeuge bleiben unberührt.
2. **Ausführende Werkzeuge:** `adapter:test` war in keinem Profil. Neues Profil `adapter_engineer` (Catalog Engineer + `adapter:test`, nur persönliche Tokens, nie OAuth).
3. **Freigabe:** Neue Werkzeuge sind standardmäßig aus (`mcp_tool_grants`); ein Administrator schaltet die Gruppen „Anreicherung lesen“ bzw. „Adapter-Tests“ unter MCP-Plattform → Werkzeuge ein.
4. **Client-Cache:** `tools/list` meldet `listChanged: false`; bestehende Verbindungen sehen neue Werkzeuge erst nach Trennen und Neu-Verbinden, Tokens mit neuem Scope müssen neu ausgestellt werden (bestehende Zugriffe werden nie erweitert).
5. **Runtime:** Ausführungen brauchen einen Agent mit Befehl `adapter.test` (Fähigkeit wird gemeldet); ältere Agents ergeben `no_runtime`.

`mcp_diagnose` (forAuth) liefert jetzt `adapterTools` mit Zustand je Werkzeug (`READY`, `SCOPE_MISSING`, `NOT_IN_PROFILE`, `TOOL_DISABLED`), benötigtem Scope und Maßnahme sowie einen Check `adapter.tools` (inkl. `RUNTIME_CAPABILITY_MISSING`). `tools/list`, Profilzuordnung und Diagnose nutzen dieselbe Regel (`Profiles::toolAllowed`); ein Test sichert die Übereinstimmung. Neu: `adapter_compare`, `adapter_regression_list` (eigene Quittungen, neue Fehler gegenüber dem vorherigen Lauf).
