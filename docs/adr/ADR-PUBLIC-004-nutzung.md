# ADR-PUBLIC-004 – Reichweite und Nutzung (aggregierte Tageszähler)

Status: angenommen (lokal umgesetzt, nicht deployt)

## Entscheidung
- Tabelle `usage_daily(day, metric, area, n)` (Migration 048, additiv). Messgrößen: Artikelaufrufe (je Bereich), Feed-Abrufe, API-Abrufe, MCP-Aufrufe.
- **Keine** IP, kein Referer, kein User-Agent, keine Suchtexte/Prompts, keine Personen, keine Fremd-Tracker, kein Cookie. Aufbewahrung 90 Tage (gelegentliche Bereinigung).
- **Standardmäßig aus**; Einschalten über Einstellung `USAGE_STATS` erst nach Prüfung des Datenschutzhinweises (Entscheidung des Betreibers).
- Lesen nur in `/admin/nutzung` (Recht `audit.read`), nur lesend. Es werden nur gemessene Zahlen gezeigt; Bots/Caches sind nicht herausgerechnet (steht auf der Seite).
- Zählfehler stören nie die Auslieferung.

## Tests
`tests/Unit/UsageTest.php` (aus = keine Zeilen, Aggregation, unbekannte Eingaben ignoriert, nur Spalten day/metric/area/n). Admin-Seite per Render-Check gegen Testserver; nicht im Browser gesehen. Zähler im Betrieb nicht gemessen. Datenschutzerklärung (Hinweis auf anonyme Zähler) ist vor dem Einschalten vom Betreiber zu prüfen.
