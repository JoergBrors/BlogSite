# ADR-RESEARCH-002 – Research Orchestrator
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Phasen: Catalogs laden → Bestand/Aktualität → Zeitraum → SQL-Selektion → Änderungen → Duplikate → vorhandene Analysen → Wissenslücken → Deep-Link-Nachladen → Speichern → begrenzter Kontext → KI nötig? → Live/Batch → Validierung → Evidenzverknüpfung → Ergebnis → Entwurf → Prüfung.
- Keine erneute Übertragung des gesamten Catalog-Bestands an ein Modell; Schritte, Kosten und Laufzeit sind begrenzt; iterative Nachforderung nur über erlaubte Catalog-Tools.

Umsetzung: siehe [Plan Intelligence Platform](../INTELLIGENCE-PLATFORM-PLAN.md) (Slice-Zuordnung dort).

## Umsetzung (Slice E)

Wizard/Expertenform mit Auswahlwerten (`ResearchProfile`), Agent-Orchestrator `agent/src/research/orchestrator.mjs`: Auswahl über API-Op `select`, Änderungserkennung per Inhalts-Hash, Wiederverwendung des letzten Berichts, `no_ai` als regelbasierter Bericht (ai_generated: false); KI nur bei Neuem. Batch/Kostenschätzung folgen (Slices F/G). Tests: `agent/test/research.test.mjs`, `ResearchProfileTest`.
