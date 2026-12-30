# ADR-UX-014 – Admin: Bestand, Monitoring und Nachlauf der Anreicherung

Status: umgesetzt auf Branch `feature/enrichment-e2e`, nicht deployt · ergänzt ADR-UX-007/012, ADR-CATALOG-029

## Entscheidung
- Die Seite „Anreicherung“ erhält die Karte **Bestand und Nachlauf**: je V2-Catalog Zahl der Datensätze und davon ohne erfolgreiches Ergebnis (Backfill-Kandidaten); je Regel Erfolge, nie erfolgreich, letzter Versuch fehlgeschlagen, veraltet/zurückgezogen, letzter Erfolg („unbekannt“ statt 0). Nur Zähler, keine Inhalte (`EnrichmentMonitor::coverage`).
- **Nachlauf** (Befehl `catalog.backfill`, Rolle `workload.manage`, CSRF, nur öffentliche Catalogs mit aktiver Anreicherung, Obergrenze 1–500 Datensätze je Anforderung): stößt den Agent einmalig an; läuft nie automatisch, auch nicht nach einem Deploy. Fortschritt zeigt die bestehende Aktivitätskarte und der Bestand nach dem nächsten Sync.
- Gestaltung nach Designsystem: vorhandene Karten-/Tabellenklassen, Tabellenüberschriften mit `scope`, Beschriftung per `caption`, kein Inline-Style, vollständig per Tastatur bedienbar; auf schmalen Bildschirmen scrollt die Tabelle im Rahmen (`table-wrap`).

## Grenzen
Nicht im Browser auf Desktop/Mobile geprüft (nur Token-Lint und Server-Tests). Pause/Fortsetzen eines Nachlaufs und die Korrelations-ID der Pipeline (ADR-MONITOR-004) sind nicht umgesetzt.
