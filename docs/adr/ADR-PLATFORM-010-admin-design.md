# ADR-PLATFORM-010 – Einheitliches Administrationsdesign
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
1. Die BlogSite-Administration gliedert sich in: Übersicht, Einstellungen, Runtimes, Komponenten, Zeitpläne und Jobs, KI-Provider, MCP, Benutzer und Rollen, Sicherheit, Deployments. Technische Verbindungen (Runtimes) sind klar von fachlichen Workloads getrennt.
2. Die lokale Agentenoberfläche verwendet dieselben Design-Tokens (`tokens.css`), Hell/Dunkel/System, eine Sidebar statt Button-Reihen, responsive Bedienung, Tastaturbedienung und WCAG 2.2 AA als Ziel (ADR-DESIGN).
3. Die Stile werden beim Build in das Agent-Image kopiert und vom Agenten selbst ausgeliefert; es werden keine Skripte oder UI-Komponenten vom STRATO-Webspace nachgeladen (CSP `default-src 'none'`, `style-src 'self'`).
4. Zentral verwaltete Einstellungen sind in der lokalen Oberfläche gekennzeichnet und schreibgeschützt.

## Fortschreibung (2026-12-20)
Die Navigation ist die einklappbare Sidebar „Management Center“ mit Gruppen (ADR-UX-001); Cockpit, Monitoring und Agent Cockpit siehe ADR-UX-002/-003; Assistenten und Health Check siehe ADR-UX-004/-005.
