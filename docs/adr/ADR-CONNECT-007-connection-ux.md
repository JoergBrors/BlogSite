# ADR-CONNECT-007 – Verbindungsverwaltung und UX
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: nicht implementiert, sofern nicht anders vermerkt

- Menüpunkt „Verbindungen“. Liste mit Name, Typ, Status, Version, letztem Kontakt, Zertifikatsgültigkeit, Berechtigungen, verfügbarer Aktualisierung, letztem Fehler, Funktionen.
- Aktionen: hinzufügen, testen, bearbeiten, Zertifikat erneuern, deaktivieren, widerrufen, entfernen, Diagnose.
- Normaler Ablauf ohne JSON, GUIDs oder App-ID-URIs; „Erweitert“ ist separat und eingeklappt.
- Verhalten nach [ADR-003](ADR-003-desktop-layout.md)–[ADR-014](ADR-014-accessibility.md): Tastaturbedienung, Zielgröße ≥ 44 px, Status nicht nur über Farbe, destruktive Aktionen mit Bestätigung, Hilfe in Klartext (de/en, [ADR-I18N-001](ADR-I18N-001-multilingual.md) für den Admin-Bereich als Folgearbeit).
- Berechtigungsvorlagen je Typ; einzelne Scopes sind sichtbar und änderbar.

Verwandt: [ADR-CONNECT-001](ADR-CONNECT-001-integration-platform.md), [ADR-CONNECT-003](ADR-CONNECT-003-pairing.md).

## Fortschreibung (autonome Agenten, Dezember 2026)

Zeitpläne und Jobs im Admin zeigen **nur Gemeldetes** (Heartbeat, Scheduler-Zustand, letzter Lauf, nächster Lauf nur bei bestätigt laufendem Scheduler) und bieten Steuerbefehle (ADR-AGENT-007). Zentrales Anlegen und Auslösen entfällt. Status: online, offline (>180 s), pausiert, Fehler, nicht synchronisiert, Zertifikat abgelaufen. Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** Die Administration trennt Runtimes und Komponenten (ADR-PLATFORM-010). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).
