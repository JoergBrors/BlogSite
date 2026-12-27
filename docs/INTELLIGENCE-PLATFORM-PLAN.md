# Catalog-first Intelligence Platform – Plan und Stand

Ausgangscommit der Bestandsaufnahme: `d40c312` (Branch `feature/mcp-platform`, lokal, nicht gepusht/deployt). Basis: Catalog Center M11–M18 ([CATALOG-PLAN.md](CATALOG-PLAN.md)).
Entscheidungen (2026-12-27): Umsetzung in Slices A–I; **keine Migration** bestehender Komponenten-Quellen; Aufbau auf dem vorhandenen Catalog Center.

## Prüfbefund (Slice A)
- Dev-Datenbank: MariaDB 12.3.4, `utf8mb4`, Row-Format dynamic, `max_allowed_packet` 16 MB, `innodb_ft_min_token_size` 3, 59 Tabellen, 8,1 MB. InnoDB-FULLTEXT und JSON-Spalten werden bereits in Migration 001/005/006 verwendet (damit auf Dev und – sofern angewendet – Produktion nutzbar). Der Dev-Benutzer darf keine TEMPORARY-Tabellen anlegen.
- **Nicht ermittelbar aus dem Repository:** STRATO-Tarifgrenzen (Datenbankgröße, Verbindungen, Backup), Produktions-MariaDB-Version und -Variablen. Sie müssen vom Betreiber bestätigt werden (offener Punkt); bis dahin gelten Quoten als konfigurierbare Annahme.
- Direkte Quellen heute: `definition.sources`, `webSearch`, Recherche-MCP-Werkzeuge, `@source`/`sources_allowlist` (Agent `localdef.mjs`, Runner `llm.mjs`/`sources.mjs`), Formulare `_workload-fields`/`_komponente-assistent`. Entfernung in Slice B.

## Datenmodell-Entwurf (Reuse zuerst)
| Logische Entität | Umsetzung |
|---|---|
| catalogs, catalog_versions | vorhanden (036) |
| catalog_records / _revisions / _runs | vorhanden; werden zu Items/Versionen/Fetch-Runs erweitert (Slice C) |
| source_definitions, source_versions, source_access_policies, catalog_sources | neu (Slice B) |
| source_sync_state, source_fetch_runs | neu (C) |
| technical_documents, _sections, document_references | neu (C/D) |
| technical_entities, technical_facts, technical_relationships, evidence_records | neu (C/D) |
| research_definitions, runs, run_items, results, result_evidence | neu (E) |
| processing_cache, ai_usage, ai_pricing_versions, ai_jobs, ai_batches, ai_batch_items | neu (F/G) |
| monitoring_events, health_snapshots | nur falls vorhandene Metriken nicht genügen (H) |

## ADRs
CATALOG-012..015, DATA-001..004, RESEARCH-001..003, AI-001..005, MONITOR-001..003 (alle „vorgeschlagen“); ADR-CATALOG-008 teilweise abgelöst durch ADR-CATALOG-012.

## Stand der Slices
| Slice | Inhalt | Stand |
|---|---|---|
| A | Bestandsaufnahme, ADRs | erledigt (Dokumentation) |
| B | Catalog-first, Source Registry | erledigt (lokal; Ausnahme Monitor-Komponenten, Prüfstatus noch manuell) |
| C | Collection, Knowledge Store | teilweise (Fakten/Belege/Widersprüche, ETag/304, Retry; Adapter HTML/CSAF/Pagination/GitHub und neue Templates offen) |
| D | Deep Research | teilweise (Fetcher, Extraktion, Ablage, Lücken, Abfrage-API; PDF/JS-Rendering/robots.txt/Tool-Anbindung offen) |
| E | Research UX, Orchestrator | teilweise (Wizard-Felder, Profil, Orchestrator: Auswahl, Aenderungserkennung, Wiederverwendung, Regelbericht; Testlauf-Vorschau und Kostenschaetzung offen) |
| F | Kostenoptimierung | teilweise (Context Builder, ai_usage gemessen/geschaetzt, Analyse-Cache agentlokal; Routing, Preisversionen, Budget-Reservierung, Prompt Library offen) |
| G | Batch | teilweise (Registry, Entscheidung, BatchManager nur Mock-getestet; kein echter Provider geprueft/angebunden, kein Queue-Fallback) |
| H | Monitoring/Cockpit | teilweise (Abschnitt Wissensbasis/KI-Nutzung; Drill-down, Aktionen, Leases offen) |
| I | Abnahme | teilweise (Tests, Backup-Doku; kein Kostenvergleich, da keine gemessenen Vergleichslaeufe; Restore-Seed nicht erweitert) |
