# ADR-CATALOG-030 – Autonomous Catalog Engineering über MCP

Status: **Entwurf** (Umsetzung AP1–AP10 lokal fertig, Abnahme synthetisch) (Branch `feature/autonomous-catalog-engineering`), nicht freigegeben, nicht deployt · ergänzt ADR-CATALOG-024/026/027, ADR-CONNECT (Jobs)

## Entscheidung
- Externe MCP-Agenten erstellen, testen und reichen Vorschläge ein; **nur ein Administrator aktiviert** (Hash-gebunden, atomar, mit Rollback).
- Reuse First: Orchestrierung über vorhandene Tools, `mcp_jobs`, Proposal-Mechanismus, Agent (alle Abrufe nur dort), Replay-/Capability-Tests. Details und Arbeitspakete: [AUTONOMOUS-CATALOG-ENGINEERING.md](../AUTONOMOUS-CATALOG-ENGINEERING.md).
- **Capability-Verzeichnis** (`catalog_capabilities`, Scope `articles:read`) wird aus den Schema-Konstanten abgeleitet; was dort nicht als „supported“ steht, darf nicht erzeugt werden.
- Entscheidungen (Empfehlungen angenommen): Phase 1 begrenzt Requests/Zeit/Iterationen, Kosten werden nur erfasst (unbekannt bleibt unbekannt); neuer Scope `engineering:propose`; neue Freigabeseite ergänzt die bestehende Vorschlagsliste; Live-GET-Probes je Auftrag einzeln freigegeben, Standard sind Fixtures/Replay.

## Folgen
Neue Tabellen `eng_*` (Migration 064, additiv), Agent-Befehl `catalog.probe`, Quality Gate, Zustandsautomat, Cockpit-Bereich „Freigaben“. Keine Änderung aktiver Konfigurationen ohne Administrator.
