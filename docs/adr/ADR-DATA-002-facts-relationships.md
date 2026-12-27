# ADR-DATA-002 – Technische Fakten und Beziehungen
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Fakten (`technical_facts`) und Beziehungen (`technical_relationships`) zwischen Entitäten (Produkt, Version, CVE, Feature, API) tragen Herkunft, Beleg, Bezugsdatum und Validierungsstatus; Herkunftsart `extracted | derived | ai | confirmed`.
- KI-Aussagen ohne Beleg werden nie als bestätigter Fakt gespeichert. Widersprüche bleiben als getrennte Einträge erhalten, nie stilles Überschreiben.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
