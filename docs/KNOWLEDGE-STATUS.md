# Status Unified Knowledge (DEV, Branch `feature/unified-knowledge`)

Statuswerte getrennt: PASS / FAIL / BLOCKED / SKIP / MANUAL / STALE / SIMULATED. Nur PASS zählt als belegt. Meilenstein-Details: `docs/KNOWLEDGE-PLATFORM.md`.

## Testmatrix A–H (Ausführungsnachweis: lokale Läufe, siehe Runbook)
| Gruppe | Inhalt | Tests | Status |
|---|---|---|---|
| A | Lebenszyklus, Auswertungs-Hash, stale_* | Agent `lifecycle.test.mjs` (A01–A09), PHPUnit `CatalogEnrichmentStoreTest` | PASS (bis auf 2 bekannte Umgebungsfehler, s. u.) |
| B | Reenrichment-Läufe, Budget, Idempotenz, Server-Läufe | Agent `reenrich.test.mjs` (A10–A15), PHPUnit `EnrichmentRunsTest` | PASS |
| C | Deep Links: relative URLs, exakte Pfade, Ausschlüsse, Budgets, PDF-Typ, SSRF | Agent `deeplink-ext.test.mjs` (D01–D08), PHPUnit `LinkPolicyTest`, `DeepLinkKnowledgeTest` | PASS |
| D | HTML-Tabellen (Gitter, Aliasse, Typen, Zeilenfehler) | Agent `html-table.test.mjs` (E01–E07), Adapter-Suite `extraction-gmm` | PASS |
| E | PDF-Minimalparser (Flate, Positionen, verschlüsselt/gescannt/zu groß) | Agent `pdf.test.mjs` (P01–P08) | PASS |
| F | Fakten: Schemas, Schlüssel, Revisionen, Konflikte, Gates | Agent `facts.test.mjs` (F01–F08), PHPUnit `FactStoreTest`, `EngineeringReplayTest` | PASS |
| G | Public-MCP, Scopes, Nur-öffentlich, Paginierung/Kürzung | PHPUnit `KnowledgeReadToolsTest`, `McpFullCoverageTest` | PASS |
| H | Cockpit-Seiten, Komponentenvorlage | PHPUnit `KnowledgeBrowserRenderTest`, `GmmComponentTemplateTest`; `tools/dev-e2e-knowledge.mjs` | PASS (Rendern/Offline); Browser MANUAL |

Bekannte Umgebungsfehler (3, vor dieser Arbeit vorhanden, nicht behoben): `EnrichmentMasterTest::testMigrationSharesIdenticalRulesAndLinksCatalogs` (Abhängigkeit von Daten `cv-community-docs`), `CatalogEnrichmentStoreTest::testRefusesPrivateDisabledV1AndInactiveRules` und `…testDeleteRemovesCatalogWithResultsAndV2CopyKeepsOriginal` („7 is identical to 0“, Dev-DB-Bestand).

## Meilensteine
| M | Implementiert | Automatisiert | Manuell getestet | In DEV bereitgestellt | Einschränkung |
|---|---|---|---|---|---|
| M0–M9 | ja | ja | nein | Migrationen 076–079 auf `blogsite_dev` | siehe Plattformdokument |
| M10 | ja | ja | nein | nein (Gruppe aus) | kein echter MCP-Client getestet |
| M11 | teilweise | ja | nein | nein | keine Token-/Kostenmessung je Lauf |
| M12 | teilweise | Rendern | nein | nein | keine Browserprüfung; Monitor-Erweiterung, Editor-Bausteine, Adapter-Testvergleich fehlen |
| M13 | teilweise | ja (Vorlage) | nein | nein | Outline-Revisionen und selektiver Abruf fehlen; kein KI-Lauf |
| M14 | ja (Skript, Runbook, Status) | ja | nein | – | Live-/Server-/Browser-Nachweise SKIPPED/MANUAL |

**Nicht verifiziert:** Verhalten gegen die echten GMM-Seiten, echte OAuth-Clients, Laufzeitverhalten auf STRATO, Volltextsuche im Rollback-Replay (InnoDB-FULLTEXT), Performance unter Last. Es wird keine Live-Integration behauptet.

## Regressionskorrektur GMM (Live-MCP-Befund, nur DEV)
| # | Punkt | Umsetzung | Nachweis | Status |
|---|---|---|---|---|
| 1 | P0 Dokument 2558 endete nach 4000 Zeichen, `truncated=false` | Abschnitte werden verlustfrei an Absatz-/Satzgrenzen geteilt (Agent `chunkText/packSections`, Server `KnowledgeQuery::chunk`), bis 200 Abschnitte; Kürzung nur darüber und ausdrücklich (`documentTruncated`, `originalChars`, `storedChars`, Migration 080) | Agent G01, deeplink-fetch; PHPUnit `DocumentRegressionTest` | PASS (synthetisch); Dokument 2558 selbst nicht neu abgerufen (Live nötig) |
| 2 | Tabellen-/Faktenadapter am GMM-Catalog | `catalogs/examples/german-moto-masters-600.v2.catalog.json` (echter Host, deaktiviert): Schemas standing/rookie_standing/race_result, Selektor über Kopfzeilen | Agent G06: 36 Meisterschafts- und 10 Rookie-Fakten aus den Referenzdaten | PASS auf Fixtures; **Live nicht verifiziert** (Selektoren/Saison 2026 als Konstante, Host-Seitenaufbau unbekannt) |
| 3 | PDF-Kette | PDF-Typ in der Richtlinie, Pfad `/wp-content/uploads/`, Link → Abruf `application/pdf` → Abschnitte → Fakten `race_result`; gescannt ⇒ `not_extractable`, Typ nicht erlaubt ⇒ `type_not_allowed` | Agent G05 | PASS auf Fixtures; echte GMM-PDFs nicht geprüft (Speicherort geraten) |
| 4 | Priorisierung nach Klasse, Saison, Dokumenttyp | Link-Richtlinie: `excludePatterns` (Pfad und Linktext), `prefer` (Gewichte), `classify` (Typ, Klasse, Saison); Ausgeschlossene zählen nicht auf `maxLinks`; serverseitig erneut geprüft (`excluded_pattern`) | Agent G02–G04, PHPUnit `DocumentRegressionTest` | PASS; Muster der echten Klassen (125/300/1000ccm) sind Annahmen |
| 5 | Metadaten, Parent, Status | `doc_type`, `season`, `doc_class`, `parent_record_id` (über `parentUrl`), Extraktions-/Indexstatus, Revision in `catalog_list_documents`/`catalog_get_document`; ungültige Werte verworfen | PHPUnit `DocumentRegressionTest` | PASS |
| 6 | evaluatedConfigHash/Regelhash nachweisbar | `catalog_get_enrichments` liefert `lifecycle` (ruleHash, linkPolicyHash, factSchemaHash, adapterVersion, evaluatedConfigHash, evaluatedAt, state, `proven`); `catalog_get_statistics` zählt Ergebnisse mit/ohne Hash; Altzeilen = unbekannt | PHPUnit `KnowledgeReadToolsTest` | PASS; echte Altzeilen der DEV-Datenbank tragen keinen Hash bis zum nächsten Lauf |
| 7 | Gates dokumentbezogen | `documents_not_truncated`, `documents_classified`, `documents_parent_linked`, `documents_in_scope`; Reenrichment-Auslöser (Klassen-Ausschluss ⇒ `stale_config` nur linkPolicy, Adapter ⇒ `stale_adapter`) | Agent G07, G08 | PASS; ohne Deep-Link-Lauf `unknown` |
| 8 | Public MCP separat | Dokumente/Fakten/Paginierung/Datenschutz je eigener Test (privater Catalog nie lesbar, auch nicht per URL/ID/Suche) | PHPUnit `DocumentRegressionTest`, `KnowledgeReadToolsTest` | PASS |
| 9 | Monatliche Outline-Komponente | `catalogs/examples/gmm-600-monatsreport.component.json` (Cron `0 6 2 * *`, Zeitraum 30 Tage, feste H2/H3-Gliederung, Quellen aus, kein Provider, keine Auto-Veröffentlichung) | PHPUnit `GmmComponentTemplateTest` | vorbereitet, nicht importiert, kein KI-Lauf |

**Nicht belegt:** Nach Einspielen dieses Stands müssen Server und Agent neu bereitgestellt und ein Lauf für den GMM-Catalog ausgeführt werden (Reenrichment/Deep-Link-Abruf), bevor die Live-Zahlen (0 Fakten, 0 PDFs, 3 von 9 Dokumenten falsche Klasse) erneut gemessen werden können. Das braucht deine Freigabe.

## Sicherheitsbewertung
- **Lesen**: `catalog_*`-Werkzeuge nur mit `articles:read`, nur öffentliche und aktivierte Catalogs; keine Schreibpfade; Eingaben per Schema/Muster begrenzt; SQL nur mit Platzhaltern (DbPolicyTest). Inhalte gelten als unvertrauenswürdige Daten.
- **Schreiben**: Fakten/Dokumente nur über den Agent-Push; Server prüft Schema, Schlüssel, Link-Richtlinie und Größenlimits neu und vertraut dem Agent nicht. Reenrichment-Werkzeuge nur mit persönlichen Admin-Tokens; kein neuer OAuth-Scope.
- **Abruf**: Externe Abrufe und PDF-Parsing nur im Agent (SSRF-Schutz, Host-/Pfad-Richtlinie, Größen-, Objekt- und Zeitgrenzen, kein JS, keine Fremd-Links im PDF). Kein Dauerprozess auf STRATO, keine neuen npm-Pakete, keine eigene Kryptografie.
- **Daten**: Keine privaten Inhalte, Secrets oder Klartextentwürfe zentral; Fakten nur für öffentliche Catalogs. Importe aktivieren nie; keine automatische Veröffentlichung.
- **Offen**: Penetrationstest und Missbrauchsprüfung des PDF-Parsers mit feindlichen Dateien (Fuzzing) stehen aus.

## Performance und Kosten
- Gemessen: Offline-Lauf über die GMM-Fixtures (Feed, Deep Link, 37 Tabellenzeilen, Fakten, Gates) in unter 100 ms; keine externen Requests. Eine Tokenabschätzung gibt es je Antwort (`tokensEst`, Zeichen/4).
- Nicht gemessen: Request-/Token-Vergleich gegen den Referenzlauf (7 Datensätze / 1.746 Token), da kein Live-Lauf und kein KI-Aufruf erlaubt war. Kosten bleiben „unbekannt“, nie 0.

## Rollback
Alle Migrationen (076–079) sind additiv (`IF NOT EXISTS`); alte Agents/Clients bleiben kompatibel (fehlende Felder = unbekannt). Zurücknehmen nur auf ausdrückliche Entscheidung:
- Code: Branch nicht mergen bzw. Merge-Commit zurücknehmen; die MCP-Werkzeuge sind per Tool-Gruppe abschaltbar.
- 079: `DROP TABLE technical_document_revisions, technical_document_tables;` und Spalten `revision, extraction_status, index_status, adapter_version, bytes, data_class, valid_until` von `technical_documents` entfernen.
- 078: `DROP TABLE catalog_fact_revisions, catalog_facts;`
- 077: `DROP TABLE enrichment_runs;` 076: die sieben Lebenszyklus-Spalten von `catalog_enrichment_results` entfernen.
Vorher Sicherung (`tools/backup.php`). Agent-Lokalzustand: Migration 3 von `enrich_queue` ist additiv; ältere Agents ignorieren die Spalten.
