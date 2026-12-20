# Control Plane und Multi-Workload-Runtimes

BlogSite verwaltet Komponenten zentral (Desired State); Runtimes führen sie dezentral aus (Reported State). Schlüssel und Passwörter liegen nie auf STRATO.

## Inhalt
S0 ADRs · S1 Datenmodell/ConfigService · S2 Agent-Konfiguration mit lokaler Vertrauensrichtlinie · S3 Admin-Oberfläche · S4 Umwandlung/Übernahme · S5 Rollen · S6 OIDC-Anmeldung am Agenten · S7 Design System · S8 Provider/MCP · S9 Support, Tests.

## Migrationen
- Server: 019 (control plane), 020 (workload_proposals), additiv.
- Agent-SQLite: v2 (central), v3 (audit), v4 (central_state.mcp), automatisch beim Start.

## Tests
PHPUnit 435 grün, Agent 74, Runner 20, E2E (components-admin, connect-admin, agents-admin, security, admin-audit, admin-settings, author-interop), Docker-Integrationstest mit zwei Containern (18 Prüfungen).

## Nutzeraktionen
- Entra: App-Registrierung als öffentlicher Client (Redirect `http://localhost:<Port>/auth/callback`) und App Roles anlegen.
- Sichtbar gewordenen Kopplungscode ungültig machen; alte Runner-Identität entfernen.
- Vor Deploy: Backup, Dry-Run, ausdrückliche Freigabe; danach Admin-Oberfläche prüfen.

## Grenzen
Echte Entra-Anmeldung, brors.org, ARM64, Screenreader nicht geprüft; Audit nur lokal; Rollen global; keine grafische Secret-Eingabe (bewusst).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
