# ADR-CONNECT-004 – Docker-Integration (BlogSite Agent)
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

## Entscheidung
1. **Ein Image** `ghcr.io/joergbrors/blogsite-agent` (linux/amd64, linux/arm64), Basis `node:*-slim` mit festem Digest, Benutzer ohne Root, schreibgeschütztes Wurzeldateisystem, `cap_drop: [ALL]`, `no-new-privileges`, kein Docker-Socket, keine eingehenden Ports außer der lokalen Oberfläche (nur `127.0.0.1`).
2. **Konsolidierung**: `runner/` (Jobs, Provider-Adapter) und `agent-pool/` (MCP-Server, age-Konfiguration) werden zu einem Paket `agent/` mit Profilen: `connect`, `research`, `mcp`, `crawler`, `worker`, `all-in-one`. Pro Profil nur die nötigen Funktionen und Scopes.
3. **Persistenz**: benanntes Volume `/data` (Schlüssel 0600, Konfiguration, Zertifikat, Zustand). Das Image enthält **keine** Zugangsdaten; Provider-Schlüssel kommen zur Laufzeit per Docker-Secret oder Umgebungsvariable und stehen nie in Konfiguration, Image oder Logs.
4. **Lokale Einrichtungsoberfläche**: Bindung nur Loopback, Start-Token beim ersten Aufruf, CSRF-Token, `Host`-/`Origin`-Prüfung gegen DNS-Rebinding; zeigt Adresse, Pairing, Status, Zertifikat, Agenten, Provider, MCP und Diagnose. Der Kopplungscode wird nach Erfolg gelöscht.
5. **Betrieb**: HEALTHCHECK, `restart: unless-stopped`, SIGTERM beendet laufende Jobs geordnet (Lease wird freigegeben), Verbindungsstatus über die Oberfläche.
6. **Ausgehend only**: kein Port-Forwarding nötig.

Verwandt: [ADR-CONNECT-005](ADR-CONNECT-005-mcp-gateway.md), [ADR-RELEASE-002](ADR-RELEASE-002-container-registry.md), [ADR-INFRA-006](ADR-INFRA-006-agent-pool.md).

## Fortschreibung (autonome Agenten, Dezember 2026)

Der Container ist ein eigenständiger Scheduler mit lokaler Datenbank, Health-Endpunkt `/healthz` (503, wenn die Schleife hängt), Schleife für Synchronisation (20 s) und Scheduler (2 s) und kontrolliertem Beenden bei SIGTERM. Das Datenvolumen enthält `agent.db` (0600) und ist mit Sicherung vor Migrationen zu sichern. Oberfläche: zwölf Bereiche (Slice 6). Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** Der Container nimmt mehrere zentral verwaltete Workloads auf; lokale Oberfläche mit persönlicher Anmeldung und gemeinsamem Design (ADR-PLATFORM-006/-010). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
