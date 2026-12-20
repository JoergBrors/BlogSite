# ADR-UX-004 – Konfigurationsassistenten
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Komponenten, Provider, MCP-Server, Empfänger, Benutzer und Runtimes werden über geführte Schritte angelegt; JSON, Cron und technische IDs sind nie Pflicht. Erweiterte Einstellungen bleiben verfügbar.
2. Nur Felder des gewählten Typs sind sichtbar. Eine Komponente wird erst nach erfolgreicher Vorabprüfung (ADR-UX-005) aktiviert.
3. Der **Zeitplaneditor** bietet Manuell, alle X Minuten, stündlich, täglich, Wochentage, wöchentlich und erweitertes Cron, mit verständlicher Zusammenfassung. Vorschauzeitpunkte sind als Vorschau gekennzeichnet; tatsächliche nächste Läufe stammen von der Runtime.
4. Komponenten-Detail mit Tabs (Übersicht, Konfiguration, Zeitplan, Quellen, MCP-Tools, Sicherheit, Laufhistorie, Kosten, Versionen); Speichern/Abbrechen bleiben sichtbar, ungespeicherte Änderungen werden gewarnt.

## Fortschreibung: Umsetzung (2026-12-20)
- Zeitplaneditor (`sday[]`, `sminutes`, `stime`, `scron`): mehrere Wochentage werden als Cron `M H * * d1,d2` gespeichert (Sonntag = 0, numerisch sortiert); `ConfigService::scheduleText` liefert die Klartext-Anzeige. Die Browser-Zusammenfassung ist eine Vorschau (`admin-forms.js`); maßgeblich ist die serverseitige Validierung.
- Komponenten-Detail: Reiter Übersicht, Konfiguration, Zeitplan, Quellen, MCP-Tools, Sicherheit, Versionen (Deep-Link per `#hash`, Pfeiltasten); sticky Speichern/Abbrechen, Warnung bei ungespeicherten Änderungen. Neu: „Jetzt ausführen“ (Befehl `run_now`, nur an eine aktive Zuweisung) und Assistent unter `/admin/komponenten/neu`.
- Nachträglich umgesetzt: Reiter Laufhistorie und Kosten (`ConfigService::history`/`costSummary`), Duplizieren (Kopie ohne Zuweisung) und Archivieren (Migration 024 `archived_at`; deaktiviert, von der Runtime abgezogen, Historie bleibt, Wiederherstellen möglich). Runtime-Detail mit Reitern Übersicht, Komponenten, Benutzer, Konfiguration, Monitoring, Diagnose, Zertifikate, Historie.
