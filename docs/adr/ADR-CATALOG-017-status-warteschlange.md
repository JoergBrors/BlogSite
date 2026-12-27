# ADR-CATALOG-017: Status und Warteschlange der Catalog-Verarbeitung

Status: angenommen (2026-12-27) · ergänzt ADR-CATALOG-005/011/016 · Stufe: implementiert; Server-Logik und Seite per PHPUnit/Render-Prüfung gegen die Dev-Datenbank, Agent-Meldung per simuliertem Abruf getestet

- **Übersicht** (`/admin/catalogs`): Spalte „Verarbeitungen“ mit Läufen gesamt und in 24 Stunden, letztem und nächstem Abruf und der Zahl fehlerhafter Quellen.
- **Reiter „Status & Warteschlange“** je Catalog: „Als Nächstes dran“ (Quellen nach Fälligkeit, mit relativer Zeit und bei Lookup-Quellen die Zahl offener Kennungen), je Quelle Läufe gesamt/7 Tage, letzter Lauf mit Ergebnis (neu/geändert/gleich/verworfen) und Statushinweis, nächster Abruf, dazu die letzten 20 Läufe.
- **Datenquelle:** `catalog_runs` (ein Eintrag je Übertragung eines Agents). Neu: Spalte `info` (Migration 045) mit der Lookup-Statistik des Agents `{k: Kennungen, t: abgerufen, ok, f: ohne Ergebnis, p: offen}`; der Server übernimmt nur diese fünf Zähler als Zahlen.
- **Grenzen, ehrlich benannt:** Gezählt werden nur vom Agent gemeldete Läufe (Aufbewahrung wie die Historie). Ein Abruf, den der Agent noch nicht übertragen hat, erscheint erst nach der nächsten Synchronisation. „Nächster Abruf“ ist die Meldung des Agents bzw. letzter Lauf + Abrufintervall, kein Versprechen. Private Catalogs melden den Lauf, aber keine Ergebnisse.
- Tests: `tests/Unit/CatalogTest.php` (Status, Warteschlange, Anzeige), `agent/test/lookup.test.mjs` (Meldung der Warteschlange).
