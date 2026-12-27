# ADR-CATALOG-001 – Catalog Registry und Datenmodell
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Ein **Catalog** ist eine versionierte, prüfbare Definition (JSON, Schema v1) dafür, woher Informationen kommen und wie sie verarbeitet werden. Er enthält Quellen (`rss|atom|json|csv|html|opml`, https, Vertrauensstufe), Verarbeitung aus einer **festen Bausteinliste** (`fetch, parse, validate, map, filter, normalize, deduplicate, enrich, score, ai, output, classify`), Regeln (Feldzuordnung als Feldpfade, Filter `contains|not_contains|equals|word`) und eine feste Richtlinie (`reviewRequired:true`, `autoPublish:false`).
- Keine Zugangsdaten, kein Code: Felder wie `secret`, `password`, `token`, `apiKey`, `script`, `exec`, `command`, `shell` werden abgelehnt (`CatalogSchema`). Quellen sind standardmäßig **deaktiviert**; Catalogs sind standardmäßig nicht aktiv.
- Tabellen (Migration 036): `catalogs` (Kopf, Aufbewahrung), `catalog_versions` (Prüfsumme, Rollback als neue Version), `catalog_checks`, `catalog_records`, `catalog_record_revisions`, `catalog_runs`.
- Verarbeitung (Abruf, Parsing, Normalisierung) läuft am Agent; STRATO speichert Definitionen und Ergebnisse, keine Fetch-Last, kein Dauerprozess.

Code: `src/Catalog/CatalogSchema.php`, `CatalogRepository.php`. Tests: `tests/Unit/CatalogTest.php`.
