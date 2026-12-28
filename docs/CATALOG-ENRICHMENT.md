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
| M8–M10 | Oberfläche, Testlabor, Bibliothek | offen |
| M11–M13 | Monitoring, Sicherheits-/Regressionstests, Doku | offen |

Jede Zeile wird mit dem jeweiligen Commit aktualisiert; „erledigt“ heißt automatisiert (synthetisch) getestet, nicht live gegen das Internet.
