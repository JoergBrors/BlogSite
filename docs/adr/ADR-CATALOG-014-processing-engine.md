# ADR-CATALOG-014 – Deterministische Processing Engine
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Pipeline je Quelle: Fetch → Validate → Parse → Extract → Normalize → Filter → Deduplicate → Change Detection → Deep Link Fetch → Fact Extraction → Evidence → Classify → Persist → (optional) AI Enrichment. Jeder Schritt mit Schema, Status, Zeitmessung, Fehlerklasse, Limits, Wiederholbarkeit.
- Regeln sind deklarativ (Feldpfade, JSONPath/XPath/CSS-Selektoren im Expertenmodus, feste Filter-Operatoren); **kein** ausführbarer Code aus Imports. Erweitert ADR-CATALOG-003/004.
- Inkrementell: ETag/Last-Modified/Content-Hash/Cursor je Quelle; Retry mit Backoff und Jitter; Fehlerklassen.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
