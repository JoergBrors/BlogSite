# Enrichment Ende-zu-Ende – Stand und Bericht (Branch `feature/enrichment-e2e`)

Stand 2026-12-30. Entscheidungen: ADR-CATALOG-029, ADR-DATA-005, ADR-AI-012. **Nichts davon ist deployt oder veröffentlicht.**

## Behoben (mit Tests)
| Befund | Änderung | Test |
|---|---|---|
| 304/Fehler/Neustart verlor die Datenbasis | `LocalStore` (`catalogs-local.db`), nur `ok` ersetzt | `agent/test/enrich-e2e.test.mjs` |
| Kennung in mehreren Quellen kollidierte | Identität `catalog+source+external_id`, `ambiguous` | `EnrichmentE2ETest` |
| Fehlversuch überschrieb letzten Erfolg | `last_ok_at` getrennt von `attempt_*` | `EnrichmentE2ETest` |
| Quittung `stored/rejected` ignoriert | `acks`/`reasons`, Ausgang mit Wiederholung | beide Suiten |
| Queue ging beim Neustart verloren | `enrich_queue` mit Wiederaufnahme, Backoff, Fairness | `enrich-e2e.test.mjs` |
| Wissensmodell ohne V2-Daten | `KnowledgeItem`, MCP `knowledge_get_item`, `detail` | `EnrichmentE2ETest` |
| LLM-Kontext ohne Kennungen/Stand, Hash ohne Anreicherung | `knowledgeText`, `omitted`, `itemsHash` | `context-enrichment.test.mjs` |
| Kein Nachlauf/Bestand sichtbar | Karte „Bestand und Nachlauf“, Befehl `catalog.backfill` (ADR-UX-014) | `EnrichmentE2ETest`, `enrich-e2e.test.mjs` |
| Lauf startet mitten in der Anreicherung | `enrichWaitSeconds`, Hinweis „unvollständig“ (ADR-AI-012) | `context-enrichment.test.mjs` |

## Noch offen (nicht umgesetzt)
- Server-seitige Snapshot-Kennung, Pause/Fortsetzen des Nachlaufs, Pipeline-Korrelations-ID (ADR-MONITOR-004).
- Protokollversion `enrichProto`, Kompatibilitätsmatrix-Generator, MCP-Cursor und `knowledge_find_by_identifier`.
- Kombinierter Durchstich mit Golden-Dateien.
- Hilfe-Paket (`LlmKit`) um neue MCP-Felder.

## Migration und Reihenfolge
Migration `063_enrichment_v2.sql` ist additiv und idempotent (`IF NOT EXISTS`). Reihenfolge: Server (Migration über `App::autoMigrate`), danach Agent 0.2.7. Alter Agent + neuer Server funktioniert über den Adapter; neuer Agent + alter Server fällt auf Zähler zurück. Rollback: Spalten bleiben ungenutzt.

## Ausgeführte Prüfungen (lokal)
PHPUnit 824 Tests grün (1 bekannte Deprecation), Agent 255, Runner 36, `check-release-parity` ok. Nur synthetische Daten und Mock-Provider.

## Grenzen
Nicht geprüft: reale Provider/Modelle, produktive Catalogs (z. B. Commvault V2), echte MCP-Clients, Admin-Oberflächen im Browser, iPhone/Safari. Aussagen zur Produktionskompatibilität von Catalog-Definitionen sind ohne Zugriff nicht möglich.
