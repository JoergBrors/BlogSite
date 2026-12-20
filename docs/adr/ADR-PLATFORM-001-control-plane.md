# ADR-PLATFORM-001 – Zentrale Control Plane
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Kontext
Die autonome Ausführung (ADR-AGENT-003) ist richtig, hat aber Verwaltung und Ausführung gekoppelt: Konfiguration ist nur lokal führend, eine zentral angelegte Komponente erzeugt nur eine neue wartende Verbindung, und es gibt keine zentrale Benutzer- und Rollenverwaltung für Agent-Laufzeiten.

## Entscheidung
1. BlogSite (brors.org) ist die **Control Plane**: Verwaltung von Runtimes, Workloads, Zeitplänen, Providerprofilen, MCP-Zuweisungen, Benutzern und Rollen, Monitoring, Review und Veröffentlichung.
2. Die **Agent Runtime** bleibt der Ort der Ausführung: Scheduler, SQLite, Outbox, Provider-Aufrufe, lokale Secrets und Schlüssel.
3. Kein zentraler Scheduler, kein STRATO-Cron, kein GitHub-Runner, kein Scope `agent.tick`. BlogSite baut nie Verbindungen zu Runtimes auf; Runtimes holen Konfiguration über die bestehende, zertifikatsgebundene Synchronisation.
4. Schlüssel, Passwörter und Provider-Zugangsdaten werden nie auf STRATO gespeichert und sind dort nicht lesbar.

## Folgen
Löst die Aussage „Agentendefinitionen sind ausschließlich lokal führend“ (ADR-AGENT-003 Punkt 1, ADR-AGENT-005) ab: Die **gewünschte** Konfiguration führt BlogSite, den **tatsächlichen** Zustand die Runtime (ADR-PLATFORM-003). Siehe ADR-PLATFORM-002…010.
