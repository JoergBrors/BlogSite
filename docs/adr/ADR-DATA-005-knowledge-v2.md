# ADR-DATA-005 – Wissensmodell v2 (KnowledgeItem)

Status: umgesetzt auf Branch `feature/enrichment-e2e`, nicht deployt · ergänzt ADR-DATA-001..004, ADR-RESEARCH-002/006, ADR-PUBLIC-011

## Entscheidung
- `KnowledgeItem::forRecords(ids, level)` aggregiert **batchweise** (feste Zahl Abfragen, kein N+1) Kennungen, Referenzen und Regelergebnisse eines Datensatzes aus den vorhandenen Tabellen. Es ruft nichts ab und schreibt nichts (Reuse First: Fakten/Evidence/Dokumente bleiben in ihren Tabellen).
- Detailstufen `summary` (nur Hash/Status), `standard` (Kennungen, Referenzen, Regelstatus ohne Rohdaten), `full` (mit Daten und Herkunft). Je Regel: `lastOkAt` (letzter Erfolg), `lastAttempt` (Status, Code, Versuche), `validity`, `contentHash`. Status `complete|partial|failed|none`; Unbekanntes bleibt unbekannt.
- `KnowledgeQuery::select` liefert zusätzlich `knowledge` und `enrichmentHash`; Einträge sind auch bei **nur neuer Anreicherung** erneut auswählbar (`enriched_at`).
- MCP: `research_get_knowledge` mit `detail`, Antwortfelder `schemaVersion`, `returned`, `truncated`, `recordId`, `enrichmentHash`, `enrichment`; neues lesendes Werkzeug `knowledge_get_item` (nur öffentliche Catalogs, Scope `articles:read`). Alte Felder bleiben.
- **Public API und öffentlicher MCP** bleiben allowlist-basiert und erhalten keine Anreicherungs- oder Herkunftsfelder (ADR-PUBLIC-011).

## Grenzen
Cursor-Paginierung und `knowledge_find_by_identifier` sind noch nicht umgesetzt (aktuell `truncated` statt Cursor).
