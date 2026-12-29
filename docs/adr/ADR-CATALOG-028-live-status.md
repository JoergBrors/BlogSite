# ADR-CATALOG-028 – Live-Status der Anreicherung (Agent 0.2.1)

Status: angenommen (Entscheidung des Betreibers, „Weg 2“), ergänzt ADR-CATALOG-018 (Laufstatus) und ADR-CATALOG-024.

## Entscheidung
Der Agent meldet während eines Anreicherungslaufs, **welche Regel gerade läuft und wie weit sie ist**. Der Monitor (`/admin/anreicherung`, Block „Aktivität“) zeigt das als Fortschrittsbalken mit Zählern.

## Festlegungen
1. **Nur Zähler und Regelkennung** (Regel-ID, Regeltyp, Regel x von y, bearbeitet/gesamt, ok, Fehler, Abrufe, Cache-Treffer). Keine Titel, Adressen, Kennungen oder Inhalte – auch nicht für öffentliche Catalogs. Private Catalogs melden dieselben Zähler; es verlässt kein Inhalt den Agent.
2. **Operation `enrich_progress`** am bestehenden Endpunkt `/api/connect/agent/catalogs` (Reuse First, keine neue Route). `state: "end"` löscht die Meldung. Der Server begrenzt alle Werte und übernimmt Zeichenketten nur nach Muster.
3. **Kurzlebig:** Tabelle `catalog_enrich_progress` (Migration 059), eine Zeile je Catalog, Verfall nach 180 s ohne Meldung (Agent abgestürzt); am Laufende gelöscht, beim Löschen des Catalogs entfernt. Kein Verlauf, keine Aufbewahrung.
4. **Gedrosselt:** höchstens eine Meldung alle 2 s je Catalog, Beginn und Ende einer Regel immer; Meldungen laufen nacheinander im Hintergrund, schlagen sie fehl, läuft die Anreicherung unverändert weiter. Kein Dauerprozess auf STRATO, kein Push zum Browser: die Seite zeigt den Stand beim Laden.
5. **Rückwärtskompatibel:** ältere Agents (≤ 0.2.0) melden die Operation nicht; der Monitor zeigt dann wie bisher nur den Abrufstatus. Ein älterer Server lehnt die Operation mit `op` ab; der Agent ignoriert das.
6. Die Live-Meldung hat Vorrang vor dem Abrufstatus (der Agent läuft nachweislich, auch wenn der Catalog gerade ausgeschaltet wurde).

## Betrieb
Server zuerst deployen (Migration läuft automatisch), dann Agent 0.2.1 ausrollen ([Agent-Rollout](../AGENT-ROLLOUT.md)). Vorher ist der Block leer bzw. zeigt den Abrufstatus.

## Tests
`agent/test/enrich.test.mjs` (Fortschrittsereignisse, keine Inhalte, Worker-Meldung inkl. Ende bei Fehler), `tests/Unit/EnrichmentProgressTest.php`, e2e `tests/e2e/anreicherung-aktivitaet.mjs`.
