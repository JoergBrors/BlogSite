# Knowledge Platform (DEV): Ist-/Soll-Matrix und Status

Stand 2027-01-01. Umsetzung nur DEV (`feature/unified-knowledge`). ADR: [ADR-CATALOG-031](adr/ADR-CATALOG-031-unified-knowledge.md). Referenz-Catalog: `blogsite.german-moto-masters-600-v2` (Fixtures mit synthetischen Namen unter `agent/test/fixtures/gmm/`, keine echten Personen- oder Quelldaten).

## Ist-/Soll-Matrix
| Bereich | Ist (vor diesem Stand) | Soll | Meilenstein |
|---|---|---|---|
| Config-Hash je Ergebnis | nur Regel-`configHash`; kein LinkPolicy-/Adapter-/Schema-Bezug; kein `evaluatedAt` | `evaluatedConfigHash` aus allen Teilen, Zustände `stale_*` | M1 |
| Reenrichment | Backfill-Befehl je Catalog | Aufträge nach Catalog/Quelle/Regel/Datensatz/Dokument/Adapter/Version, Modi, Budget, Abbruch, MCP/UI | M2 |
| Deep Links | Policy Host/Pfadpräfix, Abruf, Dry-Run-Stufe, Replay | relative URLs, exakte Pfade, Ausschlüsse, Priorisierung, Tiefe/Gesamtbudgets, PDF | M3 |
| Adapter | Transport/Quelle/Probe/Dry-Run/Quality | + `html.table`, `pdf.text`, `pdf.table`, `reference.links`, `facts.normalize` | M4 |
| HTML-Tabellen | Tabellen werden zu Fließtext | Gitter (rowspan/colspan), Mapping, Typen, Validierung, Provenance | M5 |
| PDF | `type_not_allowed` | Textextraktion im Agent mit Limits | M6 |
| Fakten | EAV-Aussagen | versionierte strukturierte Fakten, Natural Keys, Revisionen | M7 |
| Dokumente | Abschnitte + Hash | Revisionen, Extraktions-/Indexstatus, Tabellen | M8 |
| Freshness | Quellenbezogen | Datenklassen, Gültigkeit, Reglement-Logik | M9 |
| Public MCP | `knowledge_*` | `catalog_*` Lesewerkzeuge mit Paginierung/Kürzungsangaben | M10 |
| Kosten | Requests/Bytes | + Tokens, Delta, Kürzungsindikatoren | M11 |
| UI | Anreicherungsmonitor, Freigaben | Knowledge Browser, Adapter Health Center, Editor-Bausteine | M12 |
| Recherche | Komponenten, Entwürfe | Outline/Update-Modus, GMM-Testkomponente (deaktiviert) | M13 |
| Tests | Teilmengen | Matrix A–H, E2E-Skript, Runbook | M14 |

## Meilenstein-Status
(Wird je Commit aktualisiert; nur was ausgeführt wurde, gilt als getestet.)

| M | Implementiert | Automatisiert getestet | Manuell getestet | In DEV bereitgestellt | Nicht verifiziert / Einschränkungen |
|---|---|---|---|---|---|
| M0 | ADR, Matrix, Fixtures | – | – | – | Fixtures sind synthetisch |
| M1 | Auswertungs-Hash je Paar (Regel, Link-Richtlinie, Faktenschema, Adapterversion), `stale_config`/`stale_adapter`/`stale_content`, Migration 076 | Agent A01–A09, PHPUnit Store | – | Migration 076 nur auf der lokalen Dev-DB | Altzeilen ohne Hash gelten als aktuell (kein Abruf-Sturm); Adapterversion nur für Regeltypen mit Registry-Eintrag, sonst `unknown`; Roh-Inhalts-Cache (`from_cache` über Agent-Cache, begrenzt auf Cache-Lebensdauer) |
| M2 | Reenrichment-Läufe: Modi `dry_run`/`stale_only`/`from_cache`/`force_fetch`/`retry_failed`/`full`, Scope Quelle/Regel/Datensatz/Adapter/Konfigurationsstand, Budget ≤500, idempotent, Befehl `enrichment.run`, MCP `enrichment_plan`/`request_run`/`run_status`/`run_report`/`cancel`, Migration 077 | Agent A10–A15, PHPUnit `EnrichmentRunsTest` | – | Migration 077 nur auf der lokalen Dev-DB; Befehl erst mit einem Agent, der `enrichment.run` meldet | Scope „Dokument“ folgt mit M3/M7 (Dokumente im Lauf); Abbruch stoppt einen bereits gestarteten, begrenzten Durchgang am Agent nicht; Cockpit-Panel folgt in M12; kein Live-Lauf |
| M3 | Link-Richtlinie: `exactPaths`, `exclude`, `maxDepth` (1–2), Budgets (`maxRequests`, `maxTotalBytes`, `maxRunSeconds`), `pdf`-Typ, relative Adressen/`<base>`, Relevanz-Sortierung; Schema, `LinkPolicy`, Agent gespiegelt | Agent D01–D08, PHPUnit `LinkPolicyTest` | – | nur lokal | Tiefe höchstens 2; Quellen „Tabellenzellen/JSON-Felder“ als Kandidaten folgen mit M7 (Fakten); Abbruch bei Budget wird als `skipped.*` gezählt, nicht als Fehler |
| M4 | Registry: `html.table`, `pdf.text`, `pdf.table`, `reference.links`; `document.pdf` ersetzt durch `document.ocr` (nicht unterstützt); Suite `extraction-gmm` (10 Fälle) | Agent M4-01..03, Suite 10/10 PASS (lokal, offline) | – | nur lokal | `facts.normalize` folgt mit M7; live = nicht implementiert (SKIPPED) |
| M5 | `html.table`: Gitter mit rowspan/colspan, mehrzeilige Köpfe, Alias-Zuordnung, Typen string/integer/decimal/boolean/date/datetime/duration/url/enum, Locale-sichere Zahlen, Zeilenfehler einzeln, Herkunft je Zeile | Agent E01–E07 (GMM-Fixtures: 36 Zeilen + 1 defekte, Gasttabelle, Rookie, Historie) | – | nur lokal | mehrdeutige Zahlen (`1.234` ohne Locale) sind Fehler statt geraten; verschachtelte Tabellen werden als Text der Zelle gelesen |
| M6 | `pdf.text`/`pdf.table`: eigener Minimal-Parser (Flate, Textoperatoren, Positionszeilen, Metadaten), harte Grenzen (Bytes, Objekte, Stream, Dekompressionsfaktor, Zeit) | Agent P01–P08 | – | nur lokal | nicht unterstützt: Verschlüsselung, Objektströme/Xref-Ströme, CID-/ToUnicode-Schriften, OCR; Tabellen nur best effort aus Positionen; kein echtes Fremd-PDF getestet (nur synthetische Fixtures) |
| M7 | Faktenschemas als Catalog-Daten (`definition.factSchemas`, `FactSchemas`), Agent `facts-engine.mjs` (html.table/pdf.table → Fakten, Dedupe, Konflikte im Lauf), Upload `op:'facts'`, `FactStore` (Schema-/Schlüsselprüfung serverseitig, Revisionen, Konflikte quellenübergreifend, Migration 078), Replay-Stufe `facts` im Server-Replay | Agent F01–F08, PHPUnit `FactStoreTest`, `EngineeringReplayTest::testFactsStage…` | – | Migration 078 nur auf der lokalen Dev-DB | Schemas lesen nur Tabellen (html.table, pdf.table); Felder aus Überschriften (z. B. Saison je Historientabelle) und JSON-/Text-Quellen folgen nicht; Fakten nur für öffentliche Catalogs; lesende MCP-Werkzeuge folgen in M10 |
| M8 | Dokumente: Revision bei Inhaltsänderung, Extraktions-/Indexstatus, Adapterversion, Größe, Datenklasse, Gültigkeit, Tabellenstruktur (`technical_document_tables`), Revisionsverlauf (Migration 079); Typ `pdf` | PHPUnit `FactStoreTest::testDocumentRevision…` | – | Migration 079 nur auf der lokalen Dev-DB | Tabellen-Stichprobe je Dokument höchstens 10 Tabellen × 20 Zeilen; Abfrage der neuen Felder über MCP folgt in M10 |
| M9 | Freshness-Arten `facts`/`documents` (Standard 90/365 Tage); Quality-Gates `facts_extracted` (kritisch), `facts_rows_valid`, `facts_required_fields`, `facts_conflicts`, `facts_freshness`, `facts_server_replay`; ohne Ausführungsnachweis `unknown`, ohne Schemas `not_applicable` | Agent F05–F08 | – | nur lokal | Gate „Config-Hash aktuell“ und „MCP-Abruf der Fakten“ folgen mit M10/M11 (brauchen die Lese-Werkzeuge); Reglement-Fakten gelten nie automatisch als aktuell, Bewertung nur mit Gültigkeitsfeld |
| M10 | Acht öffentliche, lesende MCP-Werkzeuge (`src/Mcp/KnowledgeReadTools.php`, Scope `articles:read`, Standard aus): `catalog_get_enrichments`, `catalog_list_documents`, `catalog_get_document`, `catalog_search_documents`, `catalog_get_facts`, `catalog_search_facts`, `catalog_get_delta`, `catalog_get_statistics`; nur öffentliche, aktivierte Catalogs; Paginierung (`offset`/`nextOffset`), Feldauswahl (`fields`), Filter, Zeichenbudget mit `truncated`, Herkunft dedupliziert, HTML-Entities dekodiert; Gate `facts_mcp_readable` (Abruf über den echten JSON-RPC-Pfad im Rollback-Replay) | PHPUnit `KnowledgeReadToolsTest`, `EngineeringReplayTest`, `McpFullCoverageTest`; Agent F06 | – | nicht in DEV aktiviert (Tool-Gruppe muss vom Nutzer freigeschaltet, Clients müssen neu verbinden) | Keine echte MCP-Client-Sitzung getestet; Volltext (`catalog_search_documents`) im Rollback nicht belegbar; boolean-/array-Parameter werden vermieden, weil die Schema-Prüfung sie nicht validiert |
| M11 | Kürzungsindikatoren (`truncated`, `nextOffset`, `charsUsed`, `tokensEst` ≈ Zeichen/4), Delta (`catalog_get_delta`), Statistik | PHPUnit `KnowledgeReadToolsTest` | – | – | Token-/Kostenmessung je Lauf (Eingabe/Ausgabe-Token) ist NICHT umgesetzt (keine bezahlten KI-Aufrufe erlaubt); Kosten bleiben „unbekannt“, nie 0 |
| M12–M14 | offen | – | – | – | – |

## Fixtures (GMM-Referenz)
`feed.xml` (7 Datensätze), `standings-2026.html` (36 Zeilen + 1 absichtlich fehlerhafte Zeile, Gaststarter getrennt, mehrzeiliger Tabellenkopf, Dezimalkomma), `rookie-2026.html` (10), `results-2026.html` (10 Laufreferenzen, relative Links, Tracking/Fragment), `race-01..10.html`, `history.html` (Saisons 2012–2025), `regulation-2024.html` (veraltet), `superpole-2027.html`, `saisonstart-2027.html`, `text.pdf` (textbasiert, mit Tabellenpositionen), `scanned.pdf` (nur Bild). Die festen Mengen gelten nur für die Fixtures, nicht für Live-Stände.

## Faktenschemas (ADR-CATALOG-031, M7)
Beispiel: [gmm-600-facts.v2.catalog.json](../catalogs/examples/gmm-600-facts.v2.catalog.json) (deaktiviert, synthetischer Host `www.gmm.example`, nur für Fixture-Tests).

- `definition.factSchemas[]`: `type`, `schemaVersion`, `dataClass` (`news|history|event|regulation|document|fact`), `naturalKey` (Pflichtfelder), `fields[]` (`string|integer|decimal|boolean|date|datetime|duration|url|enum`), optional `validity.fromField/untilField`, `effectiveField`, und `extract` (`kind: html.table|pdf.table`, `urlMatch`, `sourceIds`, `select`, `columns[{name, from[]}]`, `constants`, `locale`, `skipRowIf`, `headerStart`, `page`).
- Der Agent liest nach dem Abruf eines Dokuments die passenden Schemas, normalisiert je Zeile und überträgt höchstens 100 Fakten je Aufruf (`op: facts`). Der Server prüft Schema, Typen und Schlüssel **erneut** (dem Agent wird nicht vertraut), speichert in `catalog_facts` und hält Revisionen (`catalog_fact_revisions`, höchstens 20 je Fakt).
- Konflikte: gleicher Schlüssel, abweichender Inhalt aus einer **anderen Quelle** ⇒ Kennzeichen `conflict`, der bestehende Wert bleibt, der abweichende wird als Revision vom Typ `conflict` festgehalten. Die Quelle, die den Fakt angelegt hat, darf ihn aktualisieren (löst den Konflikt).
- Zeitachsen getrennt: `observed_at` (zuletzt gesehen), `effective_at`, `valid_from`/`valid_until`, `updated_at`; `verification_status` bleibt `extracted` (nur ein Mensch kann bestätigen – nicht implementiert).
- Sicherheit: nur öffentliche, aktive Catalogs; Herkunftsdokument muss der Link-Richtlinie entsprechen; keine Rohdokumente, keine Zugangsdaten; Limits (8 KB je Fakt, 100 je Aufruf, 500 im Replay).

**Rollback der Migrationen 076–079 (nur auf ausdrückliche Entscheidung):** Alle sind additiv. Rückbau: `DROP TABLE catalog_fact_revisions, catalog_facts, technical_document_tables, technical_document_revisions, enrichment_runs;` und `ALTER TABLE … DROP COLUMN` für die in 076/079 ergänzten Spalten. Alte Agents und alter Code ignorieren die neuen Spalten und Tabellen.
