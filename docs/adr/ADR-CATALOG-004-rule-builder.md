# ADR-CATALOG-004 – Rule Builder
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Regeln einer Quelle (`rules`: `items`, `map`, `filter`) werden im Catalog-Center im Tab „Regeln“ gepflegt: Feldzuordnung (Ziel → Feldpfad), bis zu drei Filterzeilen (`contains`, `not_contains`, `equals`, `word`) und – bei JSON – der Pfad zur Eintragsliste. Eingabefelder bieten die erkannten Pfade als Vorschlagsliste; Einfach- und Expertenmodus sind dasselbe Formular (Pfad frei eintragbar).
- **Feld-Discovery am Agent:** Probe `catalog` mit `mode: fields` (Quelle Pflicht) ruft die Quelle lesend ab und meldet Anzahl, erkannte Listenpfade und bis zu 30 Feldpfade mit gekürztem Beispielwert (≤ 2 KB Quittung). `mode: preview` wendet die im Auftrag mitgegebenen Regeln an und meldet Zähler (übernommen, gefiltert, Duplikate, ungültig) und bis zu wenige Beispieleinträge. Eine Zuordnung, die nichts liefert, ergibt `schema` statt stiller Leere.
- **Sicherheit:** Regeln sind reine Daten; Validierung zentral in `CatalogSchema::rules()` (Feldpfad-Zeichensatz, feste Ziele und Operatoren, Grenzen), kein JS/PHP/Shell, keine Ausdrücke. Vorschau-Regeln werden auf 1000 Zeichen im Auftrag begrenzt. Es wird nichts gespeichert oder veröffentlicht; Beispielwerte erscheinen nur in der Quittung des Prüfauftrags.
- **Speichern** erzeugt eine neue Catalog-Version (Rollback möglich); Quellen bleiben deaktiviert, bis sie bewusst aktiviert werden (nach Health-Check, ADR-CATALOG-005).
- Nicht Teil: Scoring, Anreicherung, KI-Schritte, grafischer Drag-and-drop.

Tests: `agent/test/catalog.test.mjs` (Discovery, Vorschau), `CatalogTest::testRuleBuilderProbeModesAndSaveRules`.
