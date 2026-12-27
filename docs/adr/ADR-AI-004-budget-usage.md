# ADR-AI-004 – Kosten- und Budgetverwaltung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Budgets global/Provider/Agent/Catalog/Komponente/Recherche/Tag/Monat/Batch mit Reservierung vor dem Aufruf; Warn- und Hartlimit. Erfasst werden Tokens, Aufrufe, Modell, Preisversion, Währung; **Schätzung und gemessene Abrechnung getrennt, fehlende Daten nie als 0 €**.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
