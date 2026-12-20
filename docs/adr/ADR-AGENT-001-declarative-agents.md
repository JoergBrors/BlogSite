# ADR-AGENT-001 – Declarative Agents
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 5, Agent-Seite; Details in docs/CONNECT-PLAN.md)

- Eine **Agentendefinition** ist Daten, kein Code: Name, Beschreibung, Aufgabe, Instructions, Anbieter, Modell, zulässige Quellen, zulässige MCP-Tools, Intervall/Zeitplan, maximale Kosten, maximale Laufzeit, Review-Anforderung. Gespeichert wird sie im Agent (Docker) oder verschlüsselt über den Pool-Tresor ([ADR-INFRA-006](ADR-INFRA-006-agent-pool.md)).
- **Provider-Adapter** (OpenAI, Google, Azure AI Foundry, Anthropic; Copilot optional) setzen die Definition in anbieterspezifische Aufrufe um und laufen **nur in der externen Laufzeit**. Provider-Schlüssel verbleiben dort.
- **Grafischer Editor** in der lokalen Agent-Oberfläche und (nur Metadaten) im Admin; keine JSON-Pflicht.
- **Grenzen**: Agenten haben nur Scopes `job.claim`, `job.result`, `config.read`; **niemals** Veröffentlichung. Ergebnisse landen als verschlüsselte Entwürfe/Rohdaten zur menschlichen Prüfung ([ADR-IAM-001-010](ADR-IAM-001-010-identity-and-access-management.md), 4-Augen). Kosten- und Laufzeitlimits werden vom Agenten erzwungen und von BlogSite am Job gegengeprüft.
- Keine privaten Inhalte an Provider ohne ausdrückliche Freigabe je Definition.

## Fortschreibung (autonome Agenten, Dezember 2026)

Die Agentendefinition ist jetzt **lokal führend** (SQLite `agent.db`, versioniert; Migration aus `definitions.json`). Neu in der Definition: Zeitplan (Intervall, täglich, wöchentlich, Cron mit Mindestabstand 5 Minuten, manuell, Ereignis), Zeitzone, Nachholfenster, Empfänger, Versuche, Parallelität, Tageskostenlimit. BlogSite führt keine zentrale Definition mehr; es spiegelt nur gemeldete Agenten (ADR-AGENT-003, -005). Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).
