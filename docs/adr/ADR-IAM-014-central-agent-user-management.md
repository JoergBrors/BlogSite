# ADR-IAM-014 – Zentrale Agent-Benutzerverwaltung
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Tabellen `agent_users`, `agent_user_runtimes`, `agent_login_attempts`, `agent_auth_codes`, `agent_invites`. Administrative Oberfläche „Agent-Benutzer“ (Einladen, Rolle, Runtimes, Sperren, Passwort zurücksetzen, Sitzungen widerrufen).
2. Rollen je Runtime (und optional Workload): Runtime Administrator, Workload Administrator, Operator, Provider Administrator, MCP Administrator, Security Administrator, Auditor, Viewer. Deny by default; lokale Rollen erweitern zentrale Rechte nicht, zentrale Rechte heben lokale Sicherheitsgrenzen nicht auf. Die Matrix ist durch Tests abgesichert.
3. Lebenszyklus: Einladung (Einmal-Link per E-Mail, 72 h) → Benutzer vergibt Passwort → Admin weist Runtimes/Rollen zu → Anmeldung (ADR-IAM-012/013). Passwortänderung widerruft Sitzungen. Der Sync liefert den Runtimes nur ID, Anzeigename, Rolle und Sperrstatus.
