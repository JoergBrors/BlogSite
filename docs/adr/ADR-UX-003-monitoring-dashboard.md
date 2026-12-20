# ADR-UX-003 – Monitoring Dashboard
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Eigenständige Ansicht `/admin/monitoring` mit Zeitfilter (Stunde, Tag, Woche, Monat) und Filter nach Runtime/Komponente/Provider. Diagramme haben stets eine zugängliche Tabelle.
2. Daten stammen aus dem Sync der Runtimes (`metrics`: Version, CPU, RAM, Speicher, laufende Jobs, Outbox, Scheduler) und aus gemeldeten Läufen. Kosten werden unterschieden in **gemessen**, **geschätzt**, **unbekannt**.
3. Speicherung: begrenzte Rohwerte (7 Tage) und stündliche Aggregate (90 Tage) in `runtime_metrics`; automatische Bereinigung beim Sync. Keine privaten Inhalte, Secrets, Schlüssel oder Prompts.
4. **Monitormodus** (`?modus=monitor`): ohne Navigation, nur lesend, Aktualisierung 10/30/60 s per authentifiziertem HTTP-Abruf (kein WebSocket, kein Dauerprozess), Datenaktualität sichtbar, bei Sitzungsablauf keine geschützten Daten mehr. Kein öffentlicher Zugang.
