# Runbook DEV: Unified Knowledge (ADR-CATALOG-031)

Nur DEV. Kein Deployment, keine Aktivierung in PROD, keine Live-Abrufe ohne ausdrückliche Freigabe, keine bezahlten KI-Aufrufe.

## 1. Automatisiert (lokal, ohne Netz)
| Schritt | Befehl | Erwartung |
|---|---|---|
| Agent-Tests | `cd agent && npm test` | alle grün |
| Runner-Tests | `cd runner && npm test` | alle grün |
| PHPUnit | `php vendor/bin/phpunit --no-progress` | nur die 3 bekannten Umgebungsfehler (`EnrichmentMasterTest::testMigrationSharesIdenticalRulesAndLinksCatalogs`, zwei `CatalogEnrichmentStoreTest`-Tests) |
| Adapter-Suite | `cd agent && node src/adapters/cli.mjs run extraction-gmm` | 10 von 10 |
| Offline-Ende-zu-Ende | `node tools/dev-e2e-knowledge.mjs` | 8 PASS, 0 FAIL, 4 SKIPPED (Server/DB/Browser/Live nicht Teil des Laufs) |
| Parität/Tokens | `python tools/check-release-parity.py`, `python tools/lint-tokens.py` | ok (79 Migrationen) |

Das Skript öffnet keine Ports und berührt den Dev-Server (8765) und die Runtime „Testdocker“ nie.

## 2. Manuell (Nutzer, jeweils nach Freigabe)
1. **Migrationen 076–079 in DEV** prüfen (`tools/migrate.php`); sie sind additiv (`IF NOT EXISTS`). Die Tests wenden sie auf `blogsite_dev` bereits an.
2. **MCP-Werkzeuge**: Tool-Gruppe „Recherche“ freischalten, Client neu verbinden (`listChanged:false`), dann `catalog_get_statistics` und `catalog_get_facts` für einen öffentlichen Catalog aufrufen. Privater Catalog muss abgelehnt werden.
3. **Cockpit**: `/admin/wissen` und `/admin/adapter` mit Rolle `control.view` öffnen; Tastatur (Tab-Reihenfolge, Tabellenregionen), Mobilbreite, Screenreader-Beschriftungen prüfen.
4. **Agent-Version**: Echte Runtimes melden `enrichment.run` erst mit einem neuen Agent. Bis dahin lehnt der Server Läufe ab (`command_unsupported`). Installation pro Runtime durch den Nutzer.
5. **Reenrichment**: `enrichment_plan` (Trockenlauf) → `enrichment_request_run` nur für einen DEV-Catalog.
6. **GMM-Catalog** (`catalogs/examples/gmm-600-facts.v2.catalog.json`, synthetischer Host) importieren, ohne zu aktivieren; Dry-Run nur mit Fixtures.

## 3. Nur mit ausdrücklicher Freigabe (SKIPPED)
Live-Dry-Run gegen die echten GMM-Seiten, produktiver Catalog-Import, Massenabrufe, Aktivierung der Komponente „GMM 600 Saisonradar 2027“, jeder KI-Lauf.

## 4. Rollback
Siehe Abschnitt „Rollback“ in `docs/KNOWLEDGE-STATUS.md`.
