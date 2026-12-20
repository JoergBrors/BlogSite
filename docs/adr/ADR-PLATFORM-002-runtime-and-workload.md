# ADR-PLATFORM-002 – Runtime- und Workload-Modell
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
1. **Runtime:** zertifikatsbasierte technische Identität und Ausführungsumgebung (`connect_connections`): Docker, lokale Installation, Azure Function/Container Apps/Web App, externe Plattform, individuelle Connect-Runtime. Author App und eigenständige MCP-Dienste bleiben eigene technische Verbindungen.
2. **Workload:** fachliche Komponente (openai, anthropic, google, foundry, research, crawler, mcp_gateway, source_watch, custom), einer Runtime zugewiesen. Ein Workload braucht **kein eigenes Zertifikat**.
3. Die Typen openai/anthropic/google/foundry/research/crawler werden nicht mehr als Verbindung angelegt, sondern als Workload. Bestehende Verbindungen dieser Typen bleiben gültig („eigenständige Verbindung“) und lassen sich ausdrücklich in Workloads umwandeln; nie stillschweigend.
4. Workload-Konfiguration ist reine Daten (kein Code). Isolation je Workload: eigene Secret-Referenzen, Tool-/Quellen-Freigaben, Kosten-, Laufzeit- und Parallelitätslimits plus ein globales Limit je Runtime. Das ist Konfigurations- und Secret-Isolation, keine Betriebssystem-Sandbox.
5. Der Scope `author.submit` gehört ausschließlich zu Verbindungen vom Typ `author_app`.
