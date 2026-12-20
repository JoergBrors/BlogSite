# ADR-UX-005 – Fehlerbehandlung und Configuration Health
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Ein einheitlicher **Configuration Health Check** (zentral `Connect\Hints::health`, lokal `agent/src/health.mjs`) prüft vor Aktivierung und vor jedem Lauf: Empfängerschlüssel, Provider-Secret, Zeitplan, Limits, Freigaben.
2. Dauerhafte Konfigurationsfehler (`no_recipients`, `secret_missing`) erzeugen **keine** Läufe und keine Kosten; die Komponente erhält den Zustand „Einrichtung erforderlich“. Manueller Start liefert `setup_required`. Nach Korrektur läuft der Zeitplan kontrolliert weiter (ohne Rückwirken auf verpasste Fenster).
3. Fehler werden mit festen deutschen Texten und einer Handlung angezeigt (`Hints::describe`); der technische Code bleibt in der Diagnose sichtbar.
4. Verwaltung öffentlicher age-Empfänger (Name, Schlüssel, Fingerabdruck, Status, Komponenten, Rotation) ist zentral; private Schlüssel bleiben außerhalb von STRATO. Zugriff auf eine Runtime ist keine Entschlüsselungsberechtigung. Ein Austausch von Empfängern ist sicherheitskritisch und unterliegt der lokalen Vertrauensrichtlinie.
