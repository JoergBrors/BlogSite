# ADR-AI-004 – Kosten- und Budgetverwaltung
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Budgets global/Provider/Agent/Catalog/Komponente/Recherche/Tag/Monat/Batch mit Reservierung vor dem Aufruf; Warn- und Hartlimit. Erfasst werden Tokens, Aufrufe, Modell, Preisversion, Währung; **Schätzung und gemessene Abrechnung getrennt, fehlende Daten nie als 0 €**.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice F)

Migration 042 `ai_usage`: je Ergebnis Modus (live/rules/reuse), gemessene Kosten (NULL = unbekannt, nie 0), geschaetzte Token getrennt. Speisung ueber `results` (`ai_mode`, `tokens_est`, `context_items`). Preisversionen/Budgettabellen noch nicht umgesetzt.
