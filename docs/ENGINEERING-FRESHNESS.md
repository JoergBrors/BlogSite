# Quellenspezifische Aktualität, Qualitätswarnungen und Freigabe

Ergänzt ADR-CATALOG-030. Getestet synthetisch (keine Live-Abrufe).

## Konfiguration je Quelle (`source.freshness`, Catalog-Schema)
| Feld | Werte | Bedeutung |
|---|---|---|
| `kind` | `news`, `historical`, `events`, `reglements` | Standardgrenzen: 30 / ohne / 365 / 730 Tage |
| `maxAgeDays` | 1–3650 | eigene Grenze |
| `basis` | `published` (Standard), `updated`, `verified`, `season`, `validity`, `none` | Bezugsdatum |
| `severity` | `error` (Standard, wie bisher), `warning`, `critical` | Schweregrad bei Überschreitung |
| `season.from` | `MM-TT` | Saisonbeginn (`basis=season`) |
| `validityDays` | 1–36500 | Gültigkeitsdauer ab `effective_at` (`basis=validity`) |

`published_at`, `updated_at`, `effective_at` kommen aus dem Mapping der Quelle; `fetched_at`/`verified_at` sind Abruf-Zeitpunkte je Quelle im Dry-Run. Eine erfolgreiche Abfrage gilt **nie** automatisch als inhaltliche Aktualisierung: nur `basis=verified` nutzt `verified_at`, ausdrücklich und im Befund gekennzeichnet. Ohne Konfiguration ändert sich nichts (30 Tage, `error`); die Prüfung wird nirgends global abgeschaltet.

## Urteile
`pass`, `fail`, `warn` (nichtkritische Warnung), `unknown`, `not_applicable`. `warn` blockiert weder Einreichen noch den Agentenlauf (`done`), macht die Aktivierungsbereitschaft aber `conditional`, bis ein Administrator die Warnung begründet akzeptiert. `critical` und Sicherheits-/Laufzeitbefunde bleiben blockierend und sind nie akzeptierbar.

## Administrative Entscheidung
Migration 074 `eng_waivers`: je Entwurf, Konfigurationshash und Befund eine Entscheidung mit Begründung (mind. 10 Zeichen), Administrator und Zeit; Audit `engineering.waive`. Änderte sich die Konfiguration, gilt die Entscheidung nicht mehr (Hash-Bindung). Nur Befunde mit Urteil `warn` sind akzeptierbar.

## Freigabe-UI
Abschnitt „Status auf einen Blick“ (technischer Status, Datenqualität, Aktualität, Anreicherung, Freigabebereitschaft), Liste der Warnungen mit Begründungsformular, Verweis auf Berichte und `quality_report_get`.

## Regressionstest GMM-600
`agent/test/freshness.test.mjs`: News 241,2 Tage als Warnung, Ergebnisse 941,3 Tage ohne Altersgrenze → keine Blocker. PHP: `EngineeringJobsTest`, `CatalogImportTest`.

## Nicht umgesetzt / offen
- Die Konfiguration ist im Catalog-Schema validiert; eine eigene Eingabemaske im Catalog-Editor und Discovery-Einträge für Freshness-Felder in der MCP-Capability-Liste sind nicht gebaut. MCP-Berichte enthalten `severity` und das Urteil `warn` über die gespeicherten Befunde.
- Datentyp-spezifische Grenzen (neben der Quelle) sind nicht umgesetzt.
- Lokal schlägt `EnrichmentMasterTest::testMigrationSharesIdenticalRulesAndLinksCatalogs` fehl (Umgebung, unabhängig).

## Capability Discovery (Nachtrag)
`catalog_capabilities` liefert den Block `freshness` (JSON-Schema-artig): zulässige `kind`, `basis`, `severity`, Grenzen (`maxAgeDays` 1–3650, `validityDays` 1–36500), Standardwerte (news/published/30 Tage/error), Bedeutung je Bezug und Urteile. Die Werte stammen aus denselben Konstanten wie die Validierung (`CatalogSchema::FRESHNESS_*`), es gibt keine zweite Wahrheit. `basis=season` verlangt `season.from`. Die Freshness-Konfiguration wird über `draft_save`/`draft_validate` verlustfrei gespeichert und im Seed an die Agent-Runtime übergeben; der Quality Report nennt je Quelle die tatsächlich angewendete Strategie (`appliedFreshness`: kind, basis, thresholdDays, severity, configured – `configured=false` zeigt Standardwerte).
Nicht ausgeführt: echter Live-Dry-Run der GMM-Quellen (braucht Freigabe und eine Runtime mit dem neuen Code).
