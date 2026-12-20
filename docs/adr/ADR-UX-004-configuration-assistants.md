# ADR-UX-004 – Konfigurationsassistenten
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Komponenten, Provider, MCP-Server, Empfänger, Benutzer und Runtimes werden über geführte Schritte angelegt; JSON, Cron und technische IDs sind nie Pflicht. Erweiterte Einstellungen bleiben verfügbar.
2. Nur Felder des gewählten Typs sind sichtbar. Eine Komponente wird erst nach erfolgreicher Vorabprüfung (ADR-UX-005) aktiviert.
3. Der **Zeitplaneditor** bietet Manuell, alle X Minuten, stündlich, täglich, Wochentage, wöchentlich und erweitertes Cron, mit verständlicher Zusammenfassung. Vorschauzeitpunkte sind als Vorschau gekennzeichnet; tatsächliche nächste Läufe stammen von der Runtime.
4. Komponenten-Detail mit Tabs (Übersicht, Konfiguration, Zeitplan, Quellen, MCP-Tools, Sicherheit, Laufhistorie, Kosten, Versionen); Speichern/Abbrechen bleiben sichtbar, ungespeicherte Änderungen werden gewarnt.
