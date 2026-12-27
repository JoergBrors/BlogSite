# ADR-DATA-004 – Datenbankkapazität und Retention
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Speicherverbrauch je Catalog und gesamt wird angezeigt; Quoten und Retention je Catalog (bestehend: 1–730 Tage) werden auf neue Tabellen erweitert; Bereinigung opportunistisch in begrenzten Paketen, kein Dauerprozess.
- Batch-Inserts in begrenzten Transaktionen, idempotente Upserts, Indizes für Abfragen; JSON nur für Erweiterungen, relevante Felder relational. Tarifgrenzen von STRATO sind aus dem Repository nicht ermittelbar und werden als Betreiberangabe konfiguriert (Dev-DB aktuell 8,1 MB, max_allowed_packet 16 MB – Annahme, nicht Produktion).

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
