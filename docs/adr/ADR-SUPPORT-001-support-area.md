# ADR-SUPPORT-001 – Öffentlicher Supportbereich
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 7; Details in docs/CONNECT-PLAN.md)

- Öffentlich ohne Anmeldung unter `/support`, im BDS-Design, **de/en** ([ADR-I18N-001](ADR-I18N-001-multilingual.md)), eigene Suche, Service-Worker-Allowlist ([ADR-016](ADR-016-pwa-privacy.md)).
- Inhalte: Erste Schritte, Connect, Docker Desktop, Agenten, MCP, Author App, Zertifikate und Schlüssel (Schlüsselarten unterscheiden), Azure Functions/Static Web Apps, Updates, Backup/Restore, Fehlerbehebung, Sicherheit, FAQ, Downloads, Release Notes, Kompatibilität. Anleitungen und technische Referenz getrennt.
- Quelle: Markdown unter `docs/support/{de,en}/`, beim Build in HTML-Fragmente umgewandelt (kein Laufzeit-Markdown aus Nutzerdaten).
- **Downloads** werden ausschließlich aus dem Release-Manifest der installierten Version erzeugt; fehlt ein Artefakt, erscheint kein Link ([ADR-RELEASE-001](ADR-RELEASE-001-versioning.md)).

## Fortschreibung (autonome Agenten, Dezember 2026)

Support de/en aktualisiert: Anleitung „Agenten“ (Push, lokaler Scheduler, Offline-Verhalten, Befehle, Grant, Azure-Functions-Variante), Docker (Health, `agent.db`), Backup (Agent-Datenvolumen), Connect-API (neue Endpunkte). Veraltete Beschreibungen des zentralen Schedulers und des Runners sind entfernt. Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** Support erklärt Runtime vs. Workload, zentrale Konfiguration, Rollen und lokale Anmeldung. Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
