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
| M11a | Aktivität | erledigt: Block „Aktivität“ auf `/admin/anreicherung` (unter dem Monitoring): Zustand je V2-Catalog (läuft gerade, angefordert, überfällig, Agent offline, Fehler …; gleiche Logik wie die Catalog-Liste über `CatalogRepository::stateOf`), nächster Abruf, offene Lookup-Kennungen und je Regel das Ergebnis des letzten gemeldeten Laufs. **Grenze:** „läuft gerade“ stammt aus der Abrufmeldung des Agents je Quelle; Regeln werden erst nach Abschluss gemeldet. **Live-Status je Regel (Fortschrittsbalken, laufende Regel) ab Agent 0.2.1, ADR-CATALOG-028**, Migration 059; ältere Agents zeigen nur den Abrufstatus. Test: `EnrichmentActivityTest`, e2e `anreicherung-aktivitaet.mjs` |
| M12 | Sicherheits- und Regressionstests | erledigt: Agent-Test „Sicherheit“ (Zugangsdaten/IP-Literale/Fremdhosts in Adressen, Herabstufung auf http, Weiterleitung auf Metadaten-Adresse, Weiterleitungsschleife, Inhalte als Daten), PHP `testHostAndUrlTricksAreRejected`, Browser `tests/e2e/catalog-enrich-security.mjs` (je neue Aktion: ohne Anmeldung, ohne CSRF, Redakteur, Auditor; Löschbestätigung; Escaping; CSP/Inline-Skripte). V1-Regression: Golden-Snapshot und bestehende Catalog-/Lookup-Tests unverändert grün |
| M13 | Betriebsdoku, Nachweis | erledigt: Abschnitte „Betrieb“, „Nachweis und Grenzen“ unten |

Jede Zeile wird mit dem jeweiligen Commit aktualisiert; „erledigt“ heißt automatisiert (synthetisch) getestet, nicht live gegen das Internet.


## Betrieb

**Reihenfolge der Einführung (nichts davon ist ohne ausdrückliche Freigabe geschehen):**
1. Branch prüfen und nach `main` bringen (PR, CI).
2. Migration `055_catalog_enrichment.sql` anwenden (additiv: vier neue Tabellen, keine Änderung bestehender). Der Migrator macht das beim Deploy; ohne Migration blendet das Cockpit den Abschnitt aus und `enrich` meldet einen Fehler, bestehende Funktionen laufen weiter.
3. Neuen **Agent** ausrollen (`agent/`). Erst dann führen V2-Regeln etwas aus. Ein älterer Agent kennt den Block `enrichment` nicht und führt keine Anreicherung aus; ob er V2-Catalogs sonst unverändert wie V1 liest, ist **nicht getestet** – V2-Catalogs deshalb erst nach dem Agent-Update aktivieren.
4. V2-Catalog anlegen (Reiter „Anreicherung“ → „Als V2-Kopie anlegen“ oder Import einer `*.v2.catalog.json`), Regeln anlegen oder aus der Bibliothek übernehmen, mit „Testen“ prüfen, Regel aktivieren, Anreicherung einschalten, Catalog aktivieren.

**Ablauf je Zyklus (Agent):** Listenquellen lesen → Lookups (V1-Verhalten) → `#enrich`: Regeln in Abhängigkeitsreihenfolge, je Eintrag Eingabe prüfen, Zwischenspeicher, Abruf nur über `safeFetch`/`fetchPolicy`, Ergebnisse (ohne Rohinhalte) und Messwerte an `enrich` (nur öffentliche Catalogs). Private Catalogs bleiben vollständig am Agent.

**Grenzen (Standard, Obergrenzen im Schema):** 60 Abrufe/Lauf (max. 200), Tiefe 2 (max. 3), 120 s (max. 600), je Regel 30 Einträge/Lauf, Antwort ≤ 500 kB (max. 1 MB), 20 s Zeitlimit, ≤ 2 Weiterleitungen (max. 3). Bei HTTP 429 hält die Regel an. Negativ-Cache 6 h.

**Störungen:** Regel testen (Reiter „Anreicherung“ → „Testen“). Codes: `host_not_allowed`/`blocked` (Host nicht in `allowedHosts`, private Adresse, Weiterleitung), `type_not_allowed`, `too_large`, `rate_limited`, `http_<n>`, `network`, `format` (Seite ohne verwertbare Metadaten), `no_input`, `condition_false`, `dependency:<regel>`, `target_missing`/`target_disabled` (Lookup-Quelle fehlt/aus). Notbremse: „Ausschalten“ im Reiter (ein Klick, neue Catalog-Version) oder Regel deaktivieren; Wiederherstellen früherer Versionen im Reiter „Versionen“.

**Löschen:** Catalog löschen entfernt Versionen, Ergebnisse, Kennungen, Referenzen und Messwerte (Kaskade). Belege im Wissensspeicher bleiben und verlieren nur den Catalog-Bezug. Nicht umkehrbar.

**Datenschutz:** Ergebnisse enthalten Titel, Beschreibung, Autor, Datum, Textauszug (≤ 2000 Zeichen), Kennungen, Links und die Herkunft je Feld; nie den vollständigen Seiteninhalt, nie Zugangsdaten.

## Nachweis und Grenzen

| Bereich | Nachweis | Grenze |
|---|---|---|
| V1-Kompatibilität | Golden-Snapshot aller 13 Vorlagen, bestehende Catalog-/Lookup-Tests, Agent-Tests (191+) | – |
| Schema, Validierung | `CatalogV2Test`, `EnrichmentEditorTest` | – |
| Engine, Provider, SSRF | `agent/test/enrich.test.mjs` mit eingespielten fetch-/DNS-Funktionen | **Kein Live-Abruf** gegen echte Seiten oder APIs; Verhalten gegen reale Heise-/NVD-/Apple-Seiten ist nicht belegt |
| Serverablage | `CatalogEnrichmentStoreTest` gegen die lokale Datenbank | Migration nur lokal angewandt |
| Oberfläche | Browser-Skripte (Edge, 1280/390, Tastatur) | Keine förmliche Abnahme nach `DESIGN-ACCEPTANCE.md`; nur Edge; keine Messung der Mauswege |
| Testlabor | Agent-/PHP-Tests der Teile | **Kein Durchlauf Server → echte Runtime → Antwort** |
| Monitoring | Browser mit synthetischen Messwerten | Keine echten Läufe gesehen |
| Sicherheit | siehe M12 | Kein externer Penetrationstest |

**Bewusst nicht umgesetzt (offen):** CSS-Selektor-/XPath-/Wörterbuch-Extraktion, Provider für DOI und Rechtsquellen (Kacheln als „geplant“), KI-Extraktion, Ereignis-Deduplizierung, PDF/JS-Rendering, robots.txt-Auswertung, zentraler serverseitiger HTTP-Cache (`enrich_cached` existiert serverseitig, der Agent ruft ihn noch nicht auf), Auswahlfeld in der Komponenten-UI, Quellenübergreifende Lookup-Ziele in anderen Catalogs im Testlabor (nur der eigene Catalog).

## Zentrale Seite „Anreicherung“

Menüpunkt unter „Agentenplattform“ (`/admin/anreicherung`, Recht `control.view`): Übersicht der V2-Catalogs (Status, aktive Regeln, Läufe der letzten 7 Tage), Monitoring über alle Catalogs, Lookup-Bibliothek mit Zielauswahl und V2-Kopie für V1-Catalogs. Im Reiter „Anreicherung“ eines Catalogs gibt es zusätzlich das Monitoring nur für diesen Catalog. Eine Vorlage wird beim Verwenden kopiert; Anpassungen gelten nur für den Ziel-Catalog und stehen in dessen JSON-Definition (versioniert). Test: `tests/e2e/anreicherung-page.mjs`.

### Globale Profile (ADR-CATALOG-025)
Auf der Seite „Anreicherung“ werden globale Profile verwaltet (anlegen, neue Version, Kopie eines eingebauten Profils, löschen). Catalogs verweisen mit `profile: {id, version}` und behalten ihre eigene Regel. Export legt die Profile unter `profiles` bei; Import legt fehlende an und importiert abweichende als Kopie (`<id>-k2`), auf die der Catalog verweist. Migration 056 (`enrichment_profiles`) ist bisher nur lokal angewendet. Tests: `ProfileRepositoryTest`, `tests/e2e/anreicherung-page.mjs`.

### Master, MCP und Hilfe-Paket (ADR-CATALOG-026)
Seite „Anreicherung“: Migration der Catalog-Regeln zu Master-Profilen (mit Plan vorab), offene MCP-Vorschläge (übernehmen/ablehnen). MCP: lesend Profile und öffentliche Catalogs, schreibend nur als Vorschlag mit menschlicher Freigabe. Das Hilfe-Paket `/vorlagen/hilfe-paket.zip` wird dynamisch erzeugt und enthält den aktuellen Stand der Anreicherung. Migration 057 ist nur lokal angewendet. Tests: `EnrichmentMasterTest`.

### Admin-MCP (ADR-CATALOG-027)
Zehn Werkzeuge unter dem Scope `catalog:admin` (nur persönliche Tokens von Administratoren, standardmäßig aus). Zentrale Profile sind per MCP unveränderlich: neue Profile ja, bestehende nie; Regeländerungen laufen über `catalog_update` mit `baseVersion`, Audit je Schreibaktion. Test: `CatalogAdminToolsTest`.
