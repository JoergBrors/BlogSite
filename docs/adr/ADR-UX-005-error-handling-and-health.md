# ADR-UX-005 – Fehlerbehandlung und Configuration Health
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Ein einheitlicher **Configuration Health Check** (zentral `Connect\Hints::health`, lokal `agent/src/health.mjs`) prüft vor Aktivierung und vor jedem Lauf: Empfängerschlüssel, Provider-Secret, Zeitplan, Limits, Freigaben.
2. Dauerhafte Konfigurationsfehler (`no_recipients`, `secret_missing`) erzeugen **keine** Läufe und keine Kosten; die Komponente erhält den Zustand „Einrichtung erforderlich“. Manueller Start liefert `setup_required`. Nach Korrektur läuft der Zeitplan kontrolliert weiter (ohne Rückwirken auf verpasste Fenster).
3. Fehler werden mit festen deutschen Texten und einer Handlung angezeigt (`Hints::describe`); der technische Code bleibt in der Diagnose sichtbar.
4. Verwaltung öffentlicher age-Empfänger (Name, Schlüssel, Fingerabdruck, Status, Komponenten, Rotation) ist zentral; private Schlüssel bleiben außerhalb von STRATO. Zugriff auf eine Runtime ist keine Entschlüsselungsberechtigung. Ein Austausch von Empfängern ist sicherheitskritisch und unterliegt der lokalen Vertrauensrichtlinie.

## Fortschreibung: Umsetzung der Empfängerverwaltung (2026-12-20)
- Migration 022 `age_recipients`; Seite `/admin/empfaenger` (anlegen, stilllegen, rotieren); private Schlüssel (`AGE-SECRET-KEY-…`) werden abgewiesen. Auswahl per `recipient_ids[]` in Komponentenformularen; der Server löst sie zu öffentlichen Schlüsseln auf.
- **Lokale Freigabe (Vertrauensgrenze):** Neue oder geänderte Empfängerschlüssel in einem zentralen Paket sind für den Agenten eine Lücke der Art `recipient` und wirken erst nach lokaler Freigabe (bis dahin bleibt die letzte gültige Konfiguration aktiv). So kann eine kompromittierte Zentrale keine Ergebnisse stillschweigend an einen fremden Schlüssel umleiten. Agent-Datenbank v5 erweitert `trust_allow` entsprechend.
