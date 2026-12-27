# ADR-DATA-003 – Evidence, Historie und Quellenbelege
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- `evidence_records` verknüpfen Aussagen mit Quelle, Abrufzeit, Content-Hash und Ausschnitt (soweit speicherbar); Versionierung bei Änderung (Revision bei neuem Hash). Belege bleiben dauerhaft zuordenbar, auch wenn die Quelle verschwindet.
- Fremde Volltexte nur, wenn rechtlich zulässig und fachlich nötig; sonst strukturierte Fakten, Kurzausschnitte, Hashes und Referenzen; Rohdaten/PDFs bleiben unter Retention am Agent.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
