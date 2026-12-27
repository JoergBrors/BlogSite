# ADR-DATA-001 – STRATO Knowledge Store
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- MariaDB auf STRATO ist die zentrale strukturierte Wissensbasis **nur für öffentliche** technische Informationen (Zweckbindung wie ADR-CONNECT-013/015; private Inhalte bleiben age-verschlüsselt/lokal, private Catalogs speichern nie Klartext zentral).
- Bestehende Tabellen (`catalog_records`, `_revisions`, `_runs`) werden erweitert statt dupliziert (Reuse first). Agenten schreiben nur über die authentifizierte Connect-API (`agent.sync`), nie direkt in die Datenbank.
- Kein Vektorspeicher, Elasticsearch oder Redis als Voraussetzung; Suche per Indizes und InnoDB-FULLTEXT (auf der Dev-Instanz MariaDB 12.3.4 und in Migration 001 bereits verwendet). Embeddings später, separat schaltbar.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
