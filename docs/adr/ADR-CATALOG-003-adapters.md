# ADR-CATALOG-003 – Source Adapter und Catalog-Engine am Agent
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Abruf und Verarbeitung laufen ausschließlich am Agent (`agent/src/catalog/`): `xml.mjs` (eigener minimaler Parser: DOCTYPE/ENTITY werden abgelehnt, nur Standard-/numerische Entitäten, Tiefen- und Knotenlimit), `adapters.mjs` (RSS, Atom, JSON, CSV, OPML; Feldpfade `a.b[0].c`, kein Ausdruck, kein Code), `engine.mjs` (Abruf über `safeFetch`: https, Host nur der Quelle, SSRF-/Rebinding-Schutz, 5 MB (auch dekomprimiert; gzip/deflate/br), 15 s; Host der Quelle und seine www-Variante; Map → Filter → Normalize → Dedupe; höchstens 200 Datensätze je Lauf), `worker.mjs`.
- Fehlercodes statt stiller Falschergebnisse: `blocked`, `network`, `too_large`, `rate_limited`, `http_<n>`, `format`, `xml_invalid`, `xml_unsafe`, `schema` (Zuordnung liefert nichts), `unsupported`. **Schema-Drift:** Hash der Feldnamen des ersten Eintrags je Quelle, lokal gespeichert; Abweichung wird mit dem Lauf gemeldet (`drift`).
- Der Worker holt über `POST /api/connect/agent/catalogs` (`op: list`) die aktiven Catalogs, ruft nur **aktive** Quellen höchstens stündlich ab und überträgt Datensätze **öffentlicher** Catalogs in Paketen zu 50 (`op: ingest`). Private Catalogs werden lokal verarbeitet und nie übertragen. Inhalte bleiben untrusted Daten.
- Server: `AgentPush::catalogs` (Scope `agent.sync`, Rate-Limit, Audit), Ablage nach ADR-CATALOG-011.
- Noch nicht Teil: Scoring/Anreicherung/KI-Schritte und Zusammenführung mehrerer Quellen (Rule Builder, M14); HTML-Adapter.

Tests: `agent/test/catalog.test.mjs`, `CatalogTest::testAgentApiListsActiveCatalogsAndIngests`.
