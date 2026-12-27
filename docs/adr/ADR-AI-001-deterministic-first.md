# ADR-AI-001 – Deterministic-first und AI-on-demand
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Abruf, Parsing, Schema, Datum, IDs, Versionsvergleich, CVE-Zuordnung, Filter, Deduplizierung, Hash, SQL und regelbasierte Priorisierung laufen ohne KI. KI nur für fachliche Analyse, wenn sich Quelle, Belege, Regeln, Catalog-/Prompt-Version, Ziel, Modell oder Policy geändert haben.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).
