# ADR-MONITOR-001 – Zentrales Intelligence Cockpit
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Das bestehende Monitoring/Agenten-Cockpit wird erweitert (kein separates System): Agenten, Catalogs, Quellen, Wissensbasis, Recherchen, Batches, Kosten, Speicher. Nur gemessene Werte; fehlende erscheinen als „nicht verfügbar“.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice H)

Monitoring-Abschnitt „Wissensbasis und KI-Nutzung“ (`KnowledgeRepository::intelligence`): Fakten/Belege/Dokumente, Wissensluecken, Laeufe live/regelbasiert/Wiederverwendung, gemessene Kosten, unbekannte Kosten getrennt, geschaetzte Token getrennt, Batch „nicht verfuegbar“. Nicht umgesetzt: Drill-down-Timeline, Aktionen mit Audit, Agent-Capabilities/Leases, Speicherverbrauch.
