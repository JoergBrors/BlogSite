# ADR-AI-002 – Modell-Routing und Context Builder
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Routing aus einer konfigurierbaren Provider-Capability-Registry (keine festen Preise/Fähigkeiten im Code). Context Builder wählt Fakten mit Belegen, entfernt Redundanz, schätzt Tokens, beachtet Kontextlimit und Budget; strukturierte Daten werden nicht zu Fließtext aufgebläht.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice F)

Context Builder `agent/src/research/context.mjs` (Zeichenbudget, Tokenzahl nur Schaetzung). Nicht umgesetzt: modellbezogenes Routing (keine Preise/Modellstufen im Code; folgt mit der Capability-Registry in Slice G) und serverseitige Budget-Reservierung; es gelten weiter `maxCostEur`/`maxCostEurPerDay` am Agent.
