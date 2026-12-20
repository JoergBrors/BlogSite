# ADR-AGENT-007 – Zentrale Steuerung autonomer Agenten
Status: vorgeschlagen (2026-12-20)

## Entscheidung
1. Administratoren steuern über **Steuerbefehle**, die BlogSite speichert und der Agent beim nächsten `sync` abholt: `run_now`, `pause`, `resume`, `cancel_run`, `refresh_status`, `request_diagnostics`. „Verbindung widerrufen“ ist kein Befehl, sondern der Verbindungsstatus; der Agent erkennt ihn an der abgelehnten Anfrage.
2. **Befehl:** 26-stellige Kennung (Zeitpräfix + Zufall, Hex), Verbindung, Agent-Schlüssel (leer = verbindungsweit), Art, Parameter (≤ 1 KiB, nur neutrale Felder), `expires_at` (Standard 24 h), Status `pending → delivered → acknowledged | expired`, Ausführender (Admin-OID), Zeitstempel, Ergebniscode.
3. **Genau einmal wirksam:** Der Agent speichert angewendete Befehls-IDs. Ein erneut gelieferter Befehl wird nicht noch einmal ausgeführt, aber erneut bestätigt. `run_now` erzeugt eine manuelle Lauf-Identität aus der Befehls-ID.
4. **Ablauf:** Abgelaufene Befehle liefert der Server nicht mehr aus und markiert sie `expired`; der Agent verwirft abgelaufene Befehle.
5. **Anzeige:** Nicht bestätigte Befehle erscheinen in der Administration als „ausstehend“ (mit Alter); bestätigte mit Ergebniscode.
6. **Grenzen der Steuerung:** Befehle ändern keine Definitionen, Prompts, Provider-, MCP- oder Berechtigungseinstellungen. Ein Agent bestätigt nur eigene Befehle (Objektzugehörigkeit über die authentifizierte Verbindung). `request_diagnostics` liefert höchstens 2 KiB neutrale Kennzahlen, keine Inhalte.
7. Alle Befehle und Bestätigungen werden im Audit protokolliert.

Verwandt: [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md), [ADR-CONNECT-009](ADR-CONNECT-009-agent-registration-push.md).

**Fortschreibung (Control Plane):** Zusätzlich zu Steuerbefehlen verteilt BlogSite die gewünschte Konfiguration; neuer Befehl `publish_definition` für die Migration lokaler Definitionen (ADR-PLATFORM-005). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
