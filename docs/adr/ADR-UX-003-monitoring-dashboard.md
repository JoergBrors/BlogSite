# ADR-UX-003 – Monitoring Dashboard
Status: vorgeschlagen (2026-12-20), Auftrag UX-Redesign; siehe ADR-PLATFORM-001/-010

## Entscheidung
1. Eigenständige Ansicht `/admin/monitoring` mit Zeitfilter (Stunde, Tag, Woche, Monat) und Filter nach Runtime/Komponente/Provider. Diagramme haben stets eine zugängliche Tabelle.
2. Daten stammen aus dem Sync der Runtimes (`metrics`: Version, CPU, RAM, Speicher, laufende Jobs, Outbox, Scheduler) und aus gemeldeten Läufen. Kosten werden unterschieden in **gemessen**, **geschätzt**, **unbekannt**.
3. Speicherung: begrenzte Rohwerte (7 Tage) und stündliche Aggregate (90 Tage) in `runtime_metrics`; automatische Bereinigung beim Sync. Keine privaten Inhalte, Secrets, Schlüssel oder Prompts.
4. **Monitormodus** (`?modus=monitor`): ohne Navigation, nur lesend, Aktualisierung 10/30/60 s per authentifiziertem HTTP-Abruf (kein WebSocket, kein Dauerprozess), Datenaktualität sichtbar, bei Sitzungsablauf keine geschützten Daten mehr. Kein öffentlicher Zugang.

## Fortschreibung: Umsetzung (2026-12-20)
- Migration 023: `runtime_metrics` (je Runtime höchstens ein Wert pro Minute: CPU %, RAM %, Speicher %, laufende Jobs, Outbox wartend/fehlgeschlagen, Laufzeit) und `runtime_metrics_hourly` (Summe/Maximum je Stunde). `Connect\Metrics` prüft jeden Wert (0–100 bzw. Zahlenbereiche); ungültige oder fehlende Werte bleiben `NULL` und werden als „nicht verfügbar“ angezeigt, nie als 0. Bereinigung (7 Tage / 90 Tage) läuft stichprobenartig beim Sync – kein Cron.
- Der Agent (`agent/src/metrics.mjs`) sendet nur diese Zahlen; Container-Speichergrenzen (cgroup) werden bevorzugt. Messwerte stören die Synchronisation nie (Fehler werden verworfen).
- Monitormodus: `templates/monitoring.php` mit `V::$bare` (ohne Sidebar), `public/assets/js/monitor.js` ruft dieselbe Seite authentifiziert ab (`cache: no-store`), bei 401/403/Umleitung wird neu geladen statt Daten zu zeigen; ein fehlgeschlagener Abruf macht die Datenaktualität sichtbar rot.
- Nachträglich umgesetzt: Filter nach Komponente und Provider (Tabelle „Läufe und Kosten nach Komponente“), Kostenaufschlüsselung gemessen / ohne Angabe / geschätzt (Schätzung = unbekannte Läufe × Durchschnitt der gemessenen Läufe derselben Auswahl, nie Teil der gemessenen Summe, ohne Messwerte „nicht verfügbar“) und der optionale Ansichtswechsel im Monitormodus (reihum je Runtime, 15 s, nur Anzeige).
- Tests: `MetricsTest`, `agent/test/metrics.test.mjs`, `tests/e2e/monitoring.mjs`.
