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
