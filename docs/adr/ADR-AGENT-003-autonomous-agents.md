# ADR-AGENT-003 – Autonome Agenten und lokale Zeitplanung
Status: vorgeschlagen (2026-12-20), löst die zentrale Zeitplanung aus ADR-INFRA-005 / ADR-AGENT-002 ab

## Kontext
Geplante Jobs entstanden nur durch `Scheduler::tick()` über `/api/agent/jobs/tick`. Diesen Aufruf machte der Entra-GitHub-Runner; er ist entfernt, Connect-Verbindungen besitzen bewusst kein `agent.tick`. Seitdem wird nichts mehr geplant (Befund im Live-Test vom 2026-12-19: Zeitplan „alle 15 min“, aber nur manuelle Jobs). Ein neuer globaler Scope `agent.tick` ist **abgelehnt**: STRATO hätte wieder einen Taktgeber nötig, und ein Agent könnte Läufe fremder Agenten anstoßen.

## Entscheidung
1. **Der Agent ist führend** für Definitionen, Prompts/Instructions-Verweise, Provider- und MCP-Konfiguration, Zeitpläne, Job-Erzeugung, Ausführung, Historie, Wiederholungen sowie Kosten- und Laufzeitlimits. **BlogSite ist führend** für Verbindung, Zertifikate, Berechtigungen, Übersicht, Monitoring, Empfang der Ergebnisse, Steuerbefehle, Review und Veröffentlichung.
2. STRATO braucht keinen Scheduler, keinen Cron, keinen Runner und keinen Dauerprozess.
3. **Zeitplanarten:** `manual`, `interval` (Minuten, ≥ 5), `daily` (Uhrzeit, Wochentage), `weekly` (Wochentag + Uhrzeit), `cron` (5 Felder, ohne Sekunden), `event` (nur Profile, die Ereignisse liefern; derzeit nur der manuelle Befehl von BlogSite). Jede Definition hat eine IANA-Zeitzone (Standard `Europe/Berlin`). Gespeichert wird UTC; die Oberfläche zeigt die konfigurierte Zeitzone.
4. **Sommerzeit:** Eine nicht existierende Ortszeit läuft zur nächsten gültigen Zeit; eine doppelte Ortszeit läuft **einmal** (erstes Auftreten). Die Lauf-Identität (ADR-AGENT-005) verhindert Doppeljobs auch bei Uhrsprüngen.
5. **Nachholen:** Je Definition wird höchstens **ein** verpasstes Fenster nachgeholt, und nur wenn es nicht älter als `catchup_minutes` ist (Standard 120). Ältere Fenster werden als „übersprungen“ vermerkt, nicht ausgeführt.
6. **Parallelität:** Standard 1 Lauf je Definition (`concurrency`, max. 5). Ein fälliges Fenster, während ein Lauf läuft, wird nach Ablauf des Laufs gemäß Nachholregel behandelt.
7. **Pausieren/Fortsetzen** wirkt lokal und per Steuerbefehl (ADR-AGENT-007). Pausierte Agenten erzeugen keine Läufe.
8. **Unabhängig vom Server:** Der Scheduler läuft ohne Erreichbarkeit von BlogSite, solange eine gültige Ausführungsfreigabe vorliegt (ADR-AGENT-006).
9. **Testbarkeit:** Zeit kommt aus einer injizierbaren Uhr (`now()`), der Scheduler hat einen Einzelschritt `step()`; die Schleife ist nur ein dünner Taktgeber.
10. **Serverlose Laufzeiten** (Azure Functions) nutzen ihren nativen Timer-Trigger und rufen dieselbe Push-Schnittstelle (ADR-CONNECT-009); sie verwenden dieselbe Lauf-Identität und Idempotenz.

## Folgen
Die serverseitige Zeitplanung (`Scheduler`, `tick`, `agent.tick`) und der Job-Claim werden nach Ablösung entfernt (Plan: docs/AUTONOMOUS-AGENTS-PLAN.md, Slice 5). Server-Zeitpläne alter Agenten werden nicht mehr ausgeführt; Historie bleibt lesbar.

Verwandt: [ADR-AGENT-001](ADR-AGENT-001-declarative-agents.md), [ADR-AGENT-005](ADR-AGENT-005-local-job-store.md), [ADR-AGENT-006](ADR-AGENT-006-offline-and-recovery.md), [ADR-INFRA-005](ADR-INFRA-005-strato-hosting-and-agent-scheduling.md).

**Fortschreibung (Control Plane):** Punkt 1 („Der Agent ist führend für Definitionen“) wird abgelöst: Die *gewünschte* Workload-Konfiguration führt BlogSite, die Runtime führt Ausführung und tatsächlichen Zustand (ADR-PLATFORM-003). Die lokale Job-Ausführung bleibt autonom. Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
