# ADR-CATALOG-018 – Laufstatus „läuft gerade“ und nicht blockierende Catalog-Abrufe

Status: angenommen · Ergänzt ADR-CATALOG-017

## Kontext
Die Catalog-Liste kannte nur fertige Läufe. Ein „läuft gerade“ ließ sich nur raten. Außerdem lief `catalogs.tick()` im Hauptzyklus des Agents (`await`): ein langer Abruf (Lookups mit Drosselung, langsame Hosts) hielt Synchronisation und Heartbeat an, die Runtime erschien als „Agent offline“, obwohl der Prozess arbeitete.

## Entscheidung
1. Der Agent meldet je Quellenabruf `run_start` und `run_end` (`/api/connect/agent/catalogs`, nur Catalog-Schlüssel und Quellen-ID, kein Inhalt). Fehler der Meldung stören den Abruf nie; bei Abbruch wird `run_end` gesendet.
2. Server: Tabelle `catalog_activity` (Migration 046), eine Zeile je Catalog/Quelle; Meldungen verfallen nach 300 s (abgestürzter Agent). Anzeige: Liste („läuft gerade“ mit Quelle/Runtime/Beginn im Tooltip) und Reiter Status (je Quelle und in der Warteschlange).
3. `catalogs.tick()` läuft im Hintergrund, höchstens ein Lauf gleichzeitig; Synchronisation und Heartbeat bleiben unabhängig.

## Prüfung / Grenzen
Tests: `CatalogTest::testRunningStatusFromStartAndEndReports` (Start, Ende, Verfall, unbekannter Catalog), Agent-Test zur Reihenfolge `run_start → ingest → run_end` auch bei ausfallender Statusmeldung. Der nicht blockierende Zyklus ist nur indirekt getestet (kein Test der Laufzeitschleife). Wirkt erst mit neuem Agent-Code (Neustart des Dev-Agents; Agent-Paket wird nicht veröffentlicht).
