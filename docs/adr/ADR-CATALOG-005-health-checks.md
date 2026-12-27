# ADR-CATALOG-005 – Validation und Health Checks
Status: vorgeschlagen (2026-12-27)

## Entscheidung
- Neue Prüfart `catalog` im gemeinsamen Prüfsystem (ADR-PLATFORM-011): Der Administrator wählt Runtime und optional eine Quelle; die Runtime ruft die Quellen **lesend** ab (auch deaktivierte – Prüfung vor der Aktivierung; Definition über `op: get` der Connect-API), ohne etwas zu speichern oder hochzuladen.
- Je Quelle gemeldet (kompakt, ≤ 2 KB je Quittung, höchstens 14 Quellen): Statuscode (`ok`, `blocked`, `network`, `rate_limited`, `too_large`, `http_<n>`, `format`, `xml_invalid`, `xml_unsafe`, `schema`), Einträge gesamt/nutzbar, neuester Eintrag (Aktualität; Anzeige „veraltet“ ab 30 Tagen), Einträge ohne Datum/Adresse, Duplikate, durch Filter ausgeblendete, **Schemaänderung** (Vergleich der Feldnamen-Prüfsumme mit dem letzten Betriebslauf), Antwortzeit. Gesamtstatus `ok` oder `partial`.
- Abgedeckt sind damit die Ebenen *Quelle* (Erreichbarkeit/Format/Zuordnung) und *Catalog* (alle Quellen, Duplikate, Filter); *Komponente* und *Laufzeit* ergeben sich aus dem Abrufprotokoll (`catalog_runs`, Tab „Prüfung“) und den Komponentenläufen.
- Darstellung im Catalog-Center (Tab „Prüfung“): Ergebnis je Quelle mit Klartext-Hinweis zur Behebung (`Probes::sourceHint`); keine Zugangsdaten, keine Inhalte außer Zählern und Datum.
- Die Tabelle `catalog_checks` (Migration 036) bleibt für spätere persistente Prüfhistorie reserviert; aktuell werden Ergebnisse aus den Prüfaufträgen (`connect_commands`) gelesen.

Tests: `agent/test/catalog.test.mjs` (Health-Check), `CatalogTest::testCatalogHealthCheckRequestAndResults`.

## Nachtrag: Agent-Status
- Catalog-Übersicht und Agenten-Seite zeigen je Runtime den letzten Abruf (aus `catalog_runs`), Zahl fehlerhafter Quellen, Schemaänderung und den voraussichtlich nächsten Abruf (letzter Abruf + 1 Stunde, `CatalogRepository::FETCH_INTERVAL_SECONDS` = `sourceEveryMs` des Workers; bei deaktiviertem Catalog keiner). Die Agenten-Seite listet je Agent die in der Komponente zugewiesenen Catalogs. Der Zeitpunkt ist eine Schätzung, der Agent meldet ihn nicht selbst; Test: `CatalogTest::testAgentStatusAndNextFetchPerRuntime`.
- Der Agent meldet den nächsten Abruf selbst (`next` im `ingest`, Migration 037 `catalog_runs.next_at`; nur plausible Zeiten bis +7 Tage werden übernommen); die Anzeige kennzeichnet „frühestens … (vom Agent gemeldet)“ bzw. „ca. … (geschätzt)“ bei älteren Agenten. Tab „Quellen“ zeigt je Quelle das Ergebnis des letzten Health-Checks statt „ungeprüft“.

## Ergaenzung: Sofortabruf und JSON-Ansicht

Befehl `catalog.fetch` (POST `/admin/catalogs/ausfuehren`, Rolle workload.manage, Audit) geht an alle gekoppelten Runtimes; der Agent ruft die Quellen beim naechsten tick() ausserhalb des Stundentakts ab (`CatalogWorker.requestFetch`). Das Ergebnis erscheint nach der Synchronisation. Ergebnisse: je Datensatz „JSON“ zeigt den Datensatz mit entpackten Attributen (nur oeffentliche Catalogs). Wirkt erst mit neuem Agent-Paket.
