# ADR-CATALOG-030 – Autonomous Catalog Engineering über MCP

Status: **Entwurf** (Umsetzung AP1–AP10 lokal fertig, Abnahme synthetisch) (Branch `feature/autonomous-catalog-engineering`), nicht freigegeben, nicht deployt · ergänzt ADR-CATALOG-024/026/027, ADR-CONNECT (Jobs)

## Entscheidung
- Externe MCP-Agenten erstellen, testen und reichen Vorschläge ein; **nur ein Administrator aktiviert** (Hash-gebunden, atomar, mit Rollback).
- Reuse First: Orchestrierung über vorhandene Tools, `mcp_jobs`, Proposal-Mechanismus, Agent (alle Abrufe nur dort), Replay-/Capability-Tests. Details und Arbeitspakete: [AUTONOMOUS-CATALOG-ENGINEERING.md](../AUTONOMOUS-CATALOG-ENGINEERING.md).
- **Capability-Verzeichnis** (`catalog_capabilities`, Scope `articles:read`) wird aus den Schema-Konstanten abgeleitet; was dort nicht als „supported“ steht, darf nicht erzeugt werden.
- Entscheidungen (Empfehlungen angenommen): Phase 1 begrenzt Requests/Zeit/Iterationen, Kosten werden nur erfasst (unbekannt bleibt unbekannt); neuer Scope `engineering:propose`; neue Freigabeseite ergänzt die bestehende Vorschlagsliste; Live-GET-Probes je Auftrag einzeln freigegeben, Standard sind Fixtures/Replay.

## Folgen
Neue Tabellen `eng_*` (Migration 064, additiv), Agent-Befehl `catalog.probe`, Quality Gate, Zustandsautomat, Cockpit-Bereich „Freigaben“. Keine Änderung aktiver Konfigurationen ohne Administrator.

## Regressionskorrektur: Security-Radar-Pilot 2.0.4 (2027-01-02)
- Agent-Dry-Run und isolierter Server-Replay verarbeiten dieselbe Stichprobe bis 200 Datensätze; eine Überschreitung wird ausdrücklich abgelehnt. Anreicherungen werden im Replay innerhalb derselben Rollback-Transaktion in begrenzten Store-Batches ausgewertet und alle Quittungen gezählt. Produktionsseitige Request-Limits und Knowledge-Auswahl bleiben unverändert.
- Eine vollständige Knowledge-Projektion ist nur für den isolierten Replay-Catalog in einer Transaktion möglich. Persistenz- und Knowledge-Stufe werden bei fehlender Übernahme nicht als bestanden gezählt.
- `deferred` (Budget/Cache) und `skipped` (z. B. kein Eingang) sind keine fehlgeschlagenen Abrufe. `unavailable` bleibt ein erfolgloser tatsächlicher Versuch. Ergebnis und Evidence unterscheiden die Status; ohne tatsächlichen Versuch bleibt die Fehlerrate UNKNOWN. Keine Änderung der Quality-Profile.
- Eindeutige CET/CEST-Endungen in RFC822-RSS-Datumswerten werden explizit in UTC-Offsets überführt.
- Engine-Revision `2027-01-02-quality-1` trennt frühere Cache-Ergebnisse. Regressionen: `agent/test/quality.test.mjs`, `agent/test/context-enrichment.test.mjs`, `tests/Unit/EngineeringReplayTest.php`. Keine produktive Aktivierung durch die Änderung.
