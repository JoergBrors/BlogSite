# ADR-DATA-001 – STRATO Knowledge Store
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- MariaDB auf STRATO ist die zentrale strukturierte Wissensbasis **nur für öffentliche** technische Informationen (Zweckbindung wie ADR-CONNECT-013/015; private Inhalte bleiben age-verschlüsselt/lokal, private Catalogs speichern nie Klartext zentral).
- Bestehende Tabellen (`catalog_records`, `_revisions`, `_runs`) werden erweitert statt dupliziert (Reuse first). Agenten schreiben nur über die authentifizierte Connect-API (`agent.sync`), nie direkt in die Datenbank.
- Kein Vektorspeicher, Elasticsearch oder Redis als Voraussetzung; Suche per Indizes und InnoDB-FULLTEXT (auf der Dev-Instanz MariaDB 12.3.4 und in Migration 001 bereits verwendet). Embeddings später, separat schaltbar.

## Umsetzung (Slice C, Stand)
Migration 039: `evidence_records`, `technical_entities`, `technical_facts`, `technical_relationships`, `technical_documents`, `technical_document_sections` (+ FULLTEXT auf `catalog_records(title, summary)` und Abschnitten). `Knowledge\KnowledgeRepository` erzwingt: extrahierte/abgeleitete Fakten nur mit Beleg, KI-Fakten nie bestätigt, „confirmed“ nur über `confirm()`, Widersprüche (einwertige Prädikate) bleiben als getrennte Fakten und werden über `contradictions()` sichtbar. Der Agent extrahiert deterministisch (`agent/src/catalog/facts.mjs`: CVE-IDs, Einstellungs-/Retirement-Datum, Produktversionen); `CatalogRepository::ingest` speichert sie mit Beleg (Herkunft `extracted`). Bedingte Abrufe (ETag/Last-Modified → 304) erst nach erfolgreicher Übertragung gemerkt, Retry mit Backoff+Jitter, Prüfstatus der Source Registry aus echten Abrufen.
**Offen (nicht umgesetzt):** HTML-/CSAF-Adapter, REST-Pagination/Cursor, GitHub-Releases-Adapter, erweiterte Template-Bibliothek mit neu geprüften Hersteller-/Community-Quellen, Speicherverbrauch-Anzeige je Catalog, Quoten. Tests: `CatalogTest::testFactsAreStoredWithEvidenceAndContradictionsSurvive`, Agent-Test „Fakten, bedingte Abrufe, Retry“.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
