# Catalog-Anreicherung (SchemaVersion 2) – Schema, Stand, Betrieb

Architektur: [ADR-CATALOG-024](adr/ADR-CATALOG-024-universal-enrichment.md). Altbestand: [CATALOG-LOOKUPS.md](CATALOG-LOOKUPS.md).

## Stand je Meilenstein
| Meilenstein | Inhalt | Stand |
|---|---|---|
| M0 | Bestandsanalyse, ADR, V1-Golden-Snapshot | erledigt |
| M1 | V2-Schema (`CatalogSchemaV2`), Validator, Zyklen/Referenzen, Import/Export, V2→V1-Export | erledigt (PHPUnit `CatalogV2Test`, 29 Fälle + Roundtrip) |
| M2–M5 | Agent-Engine, Provider, Extraktion, Ketten | erledigt (synthetische Fixtures `agent/test/enrich.test.mjs`, keine Live-Abrufe) |
| M6 | Migration 055, Ablage, Cache | erledigt: Migration 055 (additiv), `EnrichmentStore`, Ops `enrich`/`enrich_cached`, Agent überträgt nur öffentliche Ergebnisse. Offen: der Agent nutzt `enrich_cached` noch nicht (eigener Agent-Cache reicht für den Betrieb); Migration lokal angewandt, nicht produktiv |
| M7 | Beispiel-Catalogs, Schemadatei | erledigt: 4 V2-Beispiele (Heise, Security Community+CVE, Apple, Hersteller-Advisories), alle deaktiviert; `docs/schema/catalog-v2.schema.json`; Security Radar bleibt unverändert V1 (Vorlage) |
| M8 (UI-Stil) | Regelliste, 5-Schritt-Assistent (Typ, Quelle, Extraktion, Limits, JSON) und Kacheln nach den vom Betreiber gelieferten Vorlagen; Assistent mit `catalog-enrich.js` schrittweise, ohne Skript alles untereinander | erledigt |
| M8 | Oberfläche (Reiter „Anreicherung“, Assistent mit JSON-Prüfung) | erledigt: serverseitig gerendert ohne Inline-Skript, jede Änderung = neue Catalog-Version, neue/kopierte Regeln starten aus. Geprüft per PHP-Tests (`EnrichmentEditorTest`, Render-Test); Browser-Durchlauf `tests/e2e/catalog-enrich.mjs` (Edge, Desktop 1280 und Mobil 390, Tastatur, V2-Kopie, Assistent, Regelaktionen, Löschen) bestanden; dabei behoben: 405 durch fehlende POST-Freigaben, ungültiges Pattern, mobiler Seitenüberlauf, fehlende Labels. Keine förmliche Abnahme gegen `DESIGN-ACCEPTANCE.md`; die Formularspalte ist schmal |
| M9 | Testlabor | erledigt: Probe-Modus `enrich_test` (`lab.mjs`, gleiche Engine und URL-Richtlinie, leerer Cache, keine Übertragung, Antwort ≤ 2 KB), Bedienung je Regel („Testen“) mit Schritten, Vorher/Nachher und Herkunft. Getestet mit synthetischen Fixtures; **kein Durchlauf mit echtem Agent/Runtime** (Befehlsweg Server→Agent nur per Unit-Test der Teile) |
| M10 (Teil) | Bibliothek | Kachelraster mit 8 Vorlagen aus `catalogs/enrichment-templates/*.json` (6 nutzbar, DOI/Rechtsquellen als „geplant“, weil die Provider fehlen); Vorlage öffnet den Assistenten vorbelegt. V2→V1-Export (`?format=v1`, nur verlustfrei, sonst Meldung mit den nicht abbildbaren Funktionen); Komponenten-Kontext (`KnowledgeQuery::select` und Recherche-Werkzeug liefern erkannte Kennungen und Referenzen zusätzlich, additiv). **Nicht umgesetzt:** optionales Auswahlfeld in der Komponenten-UI (der Zusatz ist immer an) |
| M11 | Monitoring | erledigt: Abschnitt „Enrichment Operations“ im Cockpit aus `catalog_enrichment_runs` (nur gemessene Werte, Leerzustand ohne Läufe, Legacy und Universal getrennt, Tabellenalternative). KI-Kosten stehen fest auf 0,00 € (deterministisch). Browser: `tests/e2e/cockpit-enrich.mjs` mit synthetischen Messwerten, nicht mit echten Läufen |
| M11–M13 | Monitoring, Sicherheits-/Regressionstests, Doku | offen |

Jede Zeile wird mit dem jeweiligen Commit aktualisiert; „erledigt“ heißt automatisiert (synthetisch) getestet, nicht live gegen das Internet.
