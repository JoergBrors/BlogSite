# Capability-Abdeckung (Stand der Prüfung)

Die maschinenlesbare Registry wird aus dem Repository erzeugt, nicht von Hand gepflegt:

```
PHP_INI=<php.ini mit PDO> node tools/capabilities/build-registry.mjs      # schreibt artifacts/capability-coverage/capability-registry.{json,md}
```

Status wird aus Querprüfungen abgeleitet (Schema ↔ Agent ↔ Vorlagen ↔ Tests). „Im Schema oder in der Oberfläche vorhanden“ gilt nicht als umgesetzt. Die Testabdeckung beruht auf einem Textfund in den Testdateien und ist ein Hinweis, kein Nachweis.

## Festgestellter Stand
- **Quelltypen:** rss, atom, json, csv werden vom Agent verarbeitet. **html** und **opml** waren im Schema erlaubt, wurden aber vom Agent mit `unsupported` abgelehnt (Quelle konnte gespeichert, aber nie abgerufen werden). Korrektur: `CatalogSchema::validate` lehnt sie jetzt mit „noch nicht verfügbar“ ab (`RUNTIME_SOURCE_TYPES`); LlmKit/ComponentTemplate nennen nur die verfügbaren Typen. OPML bleibt Import/Export-Format für Feed-Sammlungen (`CatalogImport`, Export `?format=opml`). HTML als Discovery-Quelle ist **nicht umgesetzt**; HTML als Enrichment-/Deep-Link-Dokument ist umgesetzt (`article_url`, `reference_url`, Deep Link).
- **Enrichment-Provider:** article_url, reference_url, json_api, legacy_lookup sind im Schema und im Agent registriert. Vorlagen `legal-research` und `research-papers` sind `available: false` (geplant, ohne Regel).
- **Test:** `agent/test/capability-coverage.test.mjs` schlägt fehl, wenn Schema und Agent auseinanderlaufen (neuer Quell-/Regeltyp ohne Umsetzung oder ohne Eintrag auf der Liste „nicht verfügbar“).

## Ausführbare Kommandos (heute vorhanden)
| Gruppe | Kommando |
|---|---|
| Agent (Parser, Provider, Fehlerfälle, Last, Capability) | `cd agent && npm test` |
| Runner (LLM-Adapter) | `cd runner && npm test` |
| PHP (Schema, Store, Knowledge, MCP) | `php vendor/bin/phpunit` |
| Release-Parität / Token-Lint | `python tools/check-release-parity.py`, `python tools/lint-tokens.py` |
| Capability Registry | `node tools/capabilities/build-registry.mjs` |
| Production Replay (lokal, Testdatenbank `test_replay`) | siehe `tools/replay/` (Treiber, MCP-, LLM-, Migrations-, Lasttests) |

## HTML-Extraktion (Suite: `agent/test/html-extraction.test.mjs`, Aufzeichnung: `tools/replay/record-html-suite.py`)
- **Synthetisch (immer, im Git):** JSON-LD/Open Graph/Canonical/Autor/Datum, Datumsfelder, relative Verweise, fehlerhaftes HTML, Skripte/Kommentare, Prompt-Injection, Tabellen, JS-Hülle, Anmeldung, Challenge, Einwilligung.
- **Echt (lokal, nicht im Git):** 16 aufgezeichnete öffentliche Seiten (Keycloak, GitHub Release/Advisory/README, Red Hat, NVD, Apple Support/Developer, Microsoft Learn, Commvault, Debian, CERT-FR, CERT-Bund, Ubuntu). Erwartungswerte (Titel, Canonical, ms.date, CVEs) werden mit einem eigenen Verfahren aus dem Originaldokument abgeleitet. Ohne Aufzeichnung wird übersprungen (SKIP, nicht „bestanden“).
- **Seitenklassifikation (neu):** JavaScript-Hülle (`js_required`), Anmeldung (`login_required`), Challenge (`challenge`), Einwilligung (`consent_wall`) werden nicht mehr als Fachartikel gespeichert, sondern als dauerhafter Fehler gemeldet. Es gibt **kein** dynamisches Rendering und **keine** Umgehung von Anmeldung/Bot-Schutz. Echte Beispiele: NVD-Oberfläche, CERT-Bund-Eintrag, Apple-Developer-Dokumentation sind JavaScript-Hüllen.
- **Behobene Lücken:** vorher wurde jede Seite mit nur einem Titel als „ok“ gespeichert (z. B. „NVD - Home“); Datumsfelder `ms.date`, `updated_at`, `og:article:published_time`, `dcterms.*` wurden ignoriert (Microsoft Learn ohne Datum).
- **Offen (F-18):** je Seite werden höchstens 50 Kennungen übernommen; die Kürzung wird nicht gekennzeichnet (Ubuntu-USN nennt mehr als 50 CVEs). Nicht aufgezeichnet: CERT-EU (Abruf schlug fehl), MSRC (Update Guide ist eine JavaScript-Anwendung, Feed 3 MB abgeschnitten).

## HTTP-Fetch-Matrix (`agent/test/http-fetch-matrix.test.mjs`, 34 Tests)
Echter Netzwerkpfad (`pinnedFetch` über TCP) gegen einen lokalen Testserver auf 127.0.0.1 (nur per ausdrücklicher `localAllow`-Freigabe; sonst ist Loopback gesperrt) – kein fremdes System. Geprüft: Status 200/204/301/302/307/308/304/400/401/403/404/429/500/502/503/504, gzip/br/deflate, Chunked, unbekannte und defekte Kompression, Dekompressionsbombe, UTF-8/ISO-8859-1/Windows-1252, ETag/Last-Modified und bedingte Anfragen, Wiederholung mit Backoff, Schleifen/Ketten, Zeitlimit, Verbindungsabbruch und abgebrochener Download, Größenlimit, HTML statt Feed, nur-HTTPS, TLS (selbstsigniert wird abgelehnt; gültige Kette mit eigener Test-CA nur in einem Kindprozess; falscher Hostname wird abgelehnt – benötigt `openssl`, sonst SKIP).
- **F-20 (behoben):** Antworten wurden immer als UTF-8 gelesen; ISO-8859-1/Windows-1252-Seiten ergaben falsche Umlaute. `decodeBody` liest den Zeichensatz aus Content-Type, `<meta charset>` oder XML-Deklaration (unbekannt → UTF-8).
- **F-19 (offen, dokumentiert):** `Retry-After` (429/503) wird nicht ausgewertet; die Wartezeit stammt aus dem Backoff (500 ms · 2^n mit Jitter, 2 Wiederholungen). Der Zwischenspeicher-Header `Cache-Control` steuert den Agent nicht (Zeitplan über cacheDays/Quellenintervall).
- Nicht geprüft: IPv6-Zieladressen im echten Netz, HTTP/2-Besonderheiten, Proxy-Betrieb, Verhalten hinter STRATO/Reverse Proxy (Staging).

## json_api-Provider (Tests: `agent/test/json-api-provider.test.mjs`)

- Echte Antwortstrukturen (NVD, FIRST EPSS, CVE Program, Red Hat, GitHub Advisories) mit den Zuordnungen der produktiven Lookup-Quellen, Erwartungswerte unabhängig aus der Rohantwort; ohne lokale Fixtures SKIP. Es wird kein produktiver Catalog verändert, kein Live-Abruf ausgeführt.
- Synthetisch (gekennzeichnet): verschachtelt, Array-Index, `a|b`-Alternativen, Zahl/Boolean/Datum, null/fehlend, 429/500/404, kaputtes JSON, falscher Inhaltstyp, Parametersicherheit, Host-Erlaubnisliste, Weiterleitung.
- Befund F-21 (dokumentiert, offen): keine Pagination, nur die erste Antwortseite; höchstens 5 Ergebnisse je Abruf; ein Datensatz ohne Titel wird verworfen. Die serverseitige Persistenz/MCP/LLM-Übergabe von json_api-Ergebnissen ist noch nicht getestet.

## legacy_lookup und reference_url (Tests: `agent/test/legacy-lookup-matrix.test.mjs`, `tests/Unit/EnrichmentE2ETest.php`)

- legacy_lookup CVE und GHSA (synthetisch, gekennzeichnet): Einzel- und Batch-Abruf, ungültige Kennungen nie in der Adresse, `maxPerRun`, Fehlschlag-Zwischenspeicher, `keytype_mismatch`, 429 → `rate_limited`, kaputtes JSON.
- **F-22 (offen):** MS-ADV ist als Schlüssel der Catalog-Lookups gültig, aber kein Kennungstyp der Anreicherung V2 (Agent `IDENT_TYPES`, Server `EnrichmentStore::IDENT`). Eine V2-Regel `identifiers.adv` ruft daher nichts ab. Ein Test hält diesen Ist-Zustand fest.
- **F-23 (offen):** „Stop-if-found“ über mehrere Lookup-Quellen existiert nicht; jede Quelle wird befragt.
- reference_url-Format: Der Server akzeptiert Einzelobjekt (alte Agents), Liste je Wert (aktueller Agent) und `items`; leere Liste, Eintrag ohne `url`, Nicht-https und Zugangsdaten in der Adresse werden abgelehnt. Die vermutete Inkompatibilität (Liste vs. Einzelobjekt) besteht in diesem Stand nicht.

## Deep-Link-Fetch (Tests: `agent/test/deeplink-fetch.test.mjs`, `tests/Unit/DeepLinkKnowledgeTest.php`)

- Agent: Typen html/json/text/markdown, Hash = SHA-256 des Rohtexts, Richtlinie (Host, Pfadpräfix, Typ, Größe, ausgeschaltet), Adressprüfung (http, Zugangsdaten, IP-Literale, Metadaten-Adresse), Weiterleitungen (freigegebener Host erlaubt, fremd/intern/Herabstufung blockiert, Schleife endet), Fehlercodes, Skripte entfernt, Anweisungen bleiben Text. Alle Ablehnungen ohne Netzwerkaufruf.
- **F-24 (behoben):** JS-Hüllen, Anmeldeseiten, Challenges und Einwilligungswände wurden als Dokument „ok“ abgelegt. Der Deep-Link-Pfad nutzt jetzt `classifyPage` wie die Anreicherung; die Codes landen als Wissenslücke.
- Server: Ablage nur für freigegebene Host/Pfad öffentlicher, aktiver Catalogs (zweite Prüfung), Austausch der Abschnitte bei neuem Hash, Volltextsuche und `get_document` über die Agent-Schnittstelle, Wissenslücken (werden durch späteren Erfolg abgelöst).
- **F-25 (offen, Integrationslücke):** Dokumente und Abschnitte sind nur über die Agent-Schnittstelle (`search`, `get_document`, `gaps`) lesbar. Kein MCP-Werkzeug liefert sie, und der LLM-Kontext (`research_get_knowledge`, `context.mjs`) enthält keine Dokumentabschnitte. Ein Test hält das fest.

## Mapping, Filter, CSV, OPML (Tests: `agent/test/mapping-formats.test.mjs`, `agent/test/sandbox-parity.test.mjs`)

- Geprüft (synthetisch, gekennzeichnet): Pfade und Alternativen (`a|b`), Zahl/Boolean/0/false/null, Array → Liste, Objekt → leer, Kennzahlen (höchstens 8), Titel-Pflicht, https-Adressen, Verweise, Bereinigung (Skripte, Steuerzeichen, Längen), Schema-Drift (fehlender Listenpfad → `schema`, doppelt kodiertes JSON, neue/umbenannte Felder), Filteroperatoren `contains`/`not_contains`/`equals`/Wort ohne Musterauswertung, CSV (BOM, CRLF/LF/CR, Anführungszeichen, Umbrüche, leere/kurze/lange Zeilen, 5000 Zeilen), OPML (Ordner, text/title, xmlUrl/url, nur https, 500, XXE abgelehnt).
- **OPML-Semantik (festgelegt):** Liste von Feed-Adressen für Catalog-Import/-Export, kein Laufzeit-Quelltyp.
- **F-27 (behoben):** Datumswerte hingen von der Zeitzone der Laufzeit ab, und `01.12.2026` wurde als 12. Januar gelesen. Jetzt gilt: immer UTC, `TT.MM.JJJJ` tagesfolgend, mehrdeutiges `a/b/JJJJ` wird nicht geraten (→ kein Datum), Werte ohne Zone (z. B. NVD) gelten als UTC. Agent und Browser-Vorschau (`rules-sandbox.js`) sind paritätsgetestet, auch unter fremder Zeitzone.
- **F-26 (offen, dokumentiert):** CSV kennt nur das Komma. Semikolon- oder Tab-getrennte Dateien ergeben eine einzige Spalte, ohne Fehlermeldung.
- Offen: ein Eintrag mit Anführungszeichen mitten im Feld (`x"y`) öffnet ein Zitat (Ist-Verhalten, getestet).

## Regelketten A–E (Tests: `agent/test/rule-chains.test.mjs`, Läufer: `tools/capabilities/run-chains.mjs`)

Lokal, Replay-Modus A, isolierte Datenbank `test_replay`, keine Netzwerkzugriffe, keine Kosten. Ergebnis: `artifacts/capability-coverage/chain-results.{json,md}`. Aufruf: `PHP_INI=<php.ini mit PDO> node tools/capabilities/run-chains.mjs [A|D|E]` (Dauer einige Minuten).

| Kette | Umsetzung | Stand |
|---|---|---|
| A Security Intelligence | Szenarien multi, keycloak, community: Replay-Treiber → MCP → LLM-Anfrage | PASS: 390 Prüfungen bestanden, 0 fehlgeschlagen, **5 BLOCKED** (zählen nicht als bestanden; z. B. CVE-2026-162663 liegt in keinem aufgezeichneten Backfill-Fenster) |
| B Technische Dokumentation | echte Seiten MS Learn, Commvault-Doku: Anreicherung, Deep-Link-Dokument, Fehlschlag als Lücke | PASS |
| C Release Intelligence | echte Seiten GitHub-Release, Keycloak-Release-Notes: Version, CVE nur aus dem Original, Größenlimit (F-14), stabiler Hash | PASS |
| D Commvault | Szenario commvault | PASS |
| E Apple | Szenario apple | PASS |

- Die Zuordnung der Ketten zu Szenarien ist eine Festlegung dieser Etappe (Katalog-Vorlagen und aufgezeichnete Quellen), keine Aussage über Produktivdefinitionen.
- **F-28 (behoben):** Das Szenario multi schlug nach der Datumskorrektur F-27 fehl, weil sich die Reihenfolge der Kennungen und damit die Sammelabrufe (50 Kennungen je Adresse) änderten; die Adressen fehlten in den Fixtures. Die zwei fehlenden Sammelabrufe (NVD, EPSS) wurden einmalig aus öffentlichen Quellen nachaufgezeichnet (nur GET, generischer User-Agent, nur unter `artifacts/`, nicht im Git). Der Läufer setzt für multi 40 Ticks. Lehre: Das Replay ist an die Reihenfolge der Kennungen gebunden; Änderungen an Sortierung oder Datumsnormalisierung erfordern Nachaufzeichnung der Sammelabrufe.

## Master-Profil-Workflows per MCP (Test: `tests/Unit/MasterProfileWorkflowTest.php`)

Über den echten `McpServer` (tools/call), lokal in der Testdatenbank, `tst-`-Daten:
- Auflisten/Lesen mit Lese-Scope; Vorschlag nur mit `drafts:write`; Admin-Werkzeug ohne Admin-Scope verweigert; Lesewege schreiben nie.
- Vorschlag ändert nichts (Liste/Lesen unverändert, Profil unbekannt), erst die Entscheidung eines Menschen (`EnrichmentMaster::decide`, Admin-Oberfläche) erzeugt Version 1, 2, …; Ablehnung lässt Version und Inhalt unverändert und hält Entscheider und Status fest; jede Entscheidung ist einmalig.
- Abgelehnt beim Vorschlag: leerer Titel, Tags, interner/IP-Host, Rohtext-Speicherung, ungültige ID, Tag im Hinweis, kein JSON, eingebautes Profil, zu großer Vorschlag, mehr als 20 offene Vorschläge je Antragsteller.
- Alle acht eingebauten Profile sind gelistet (auch die geplanten `legal-research`, `research-papers`); eingebaute Profile bleiben unveränderlich; `usedBy` nennt nur öffentliche Catalogs.
- **F-29 (behoben):** Freigabe, Ablehnung und Master-Migration schrieben keinen Audit-Eintrag (nur die Vorschlagstabelle hielt Entscheider und Zeit). Neu: `enrichment.proposal_apply`, `enrichment.proposal_reject`, `enrichment.master_migrate` im Audit. Der Test dafür ist statisch (Quelltextprüfung), kein HTTP-Test der Admin-Route.
- Nicht abgedeckt: HTTP-Transport/OAuth, Admin-Oberfläche im Browser, `enrichment_update_profile`-Schreibpfad über echten Admin-Token (dazu `CatalogAdminToolsTest`).

## Security-Regression (Tests: `agent/test/security-regression.test.mjs`, `tests/Unit/DeepLinkKnowledgeTest.php`)

Nur Mocks und lokale Testserver, keine echten externen Ziele. Geprüft:
- **SSRF:** IP-Matrix (IPv4, IPv6 in allen Schreibweisen, IPv4-mapped/-kompatibel/-translated, 6to4, Teredo, NAT64, Dokumentation, Site-Local, Metadaten), Adress-Tricks (Dezimal/Hex/Oktal, Kurzformen, Zugangsdaten, Backslash, Fragment, Scheinhost, Schemata `file`/`gopher`/`data`/`javascript`), Wildcard-Grenzen, gemischte DNS-Antworten, DNS-Rebinding (jede Prüfung neu), Weiterleitungen (Zugangsdaten, http, private Literale, fremder Host, Schleife), lokale Freigabe nur exakt `host:port`.
- **Anreicherung:** Eingabe-Adressen aus Datensätzen lösen nie einen Abruf aus; Skripte, Ereignisattribute, `javascript:`-Verweise und Kommentare werden nie Daten mit Wirkung; Zwischenspeicher-Trennung (privat/öffentlich/Catalog/Regelkonfiguration).
- **Parser:** XXE/Billion Laughs abgelehnt, tiefe Verschachtelung begrenzt, Prototype-Pollution über JSON-Schlüssel wirkungslos.
- **Kontext:** Prompt-Injection (Anweisungen, Zeilenumbrüche, Rollenmarker) bleibt in einer Datenzeile (legacy und compact).
- **Mandanten:** privater Catalog speichert zentral keine Dokumente; die Suche bleibt an den Catalog gebunden. Ergänzend bestehen Tests zu `enrichment_not_allowed` für private Catalogs und zu MCP „nur öffentlich“.
- **F-30 (behoben, Härtung):** `isBlockedIp` erkannte etliche IPv6-Formen nicht (`::127.0.0.1`, `::7f00:1`, `0:0:0:0:0:ffff:127.0.0.1`, `::ffff:0:7f00:1`, 6to4 mit privater IPv4, Teredo, `fec0::/10`) sowie die Dokumentationsnetze 198.51.100/24, 203.0.113/24, 192.88.99/24. Erreichbar wäre das nur über eine manipulierte DNS-Antwort für einen freigegebenen Host; die Prüfung parst IPv6 jetzt in Gruppen. Keine Hinweise auf eine tatsächliche Ausnutzung.
- Nicht abgedeckt: echte DNS-Rebinding-Zeitfenster zwischen Prüfung und Verbindung auf Netzwerkebene (die Verbindung ist an die geprüfte Adresse gepinnt, `gateway.test.mjs`), Metadaten-Dienste echter Cloud-Hosts, Mandantengrenzen über echte Sitzungen/OAuth.

## MCP-Vollabdeckung (Test: `tests/Unit/McpFullCoverageTest.php`)

Alle 43 Werkzeuge aus `tools/list`, lokal gegen die Testdatenbank, ohne Netz und ohne produktive Änderungen. Ergebnis zusätzlich in `artifacts/capability-coverage/mcp-full-coverage.json`.
- **Alle 43:** Aufbau der Definition (Name, Beschreibung, `inputSchema` mit `additionalProperties:false`, Pflichtfelder beschrieben, Annotationen); Sichtbarkeit je Scope und Freigabe; Ablehnung ohne/mit fremdem Scope und bei Nichtfreigabe; Schemaprüfung vor jeder Ausführung (Zusatzfeld, jedes Pflichtfeld, falscher Typ, Länge, Enum, Muster, Min/Max) – über 300 generierte Prüfungen.
- **Ausgeführt (26 Werkzeuge):** alle lesenden Werkzeuge, die Admin-Lesewerkzeuge und vier schreibende mit unbekanntem Ziel bzw. ohne gültige Datei (erreichen den Werkzeugcode, kein Nebeneffekt): `media_probe_file`, `article_set_cover_image`, `article_attach_media`, `research_request_run`. Bei unbekanntem Ziel ist ein fachlicher Fehler (`isError`) das erwartete Ergebnis, nie ein Absturz.
- **Mit Nebenwirkung, in benannten Tests ausgeführt (17):** Entwurfs-Workflow (`article_create_draft`, `article_request_revision`, `article_request_review`, `job_cancel`), Medien-Upload/-Auswahl, Vorschläge, Catalog-/Profil-Schreiben, `enrichment_test`, `research_admin_update_component`. Ein Test prüft, dass jeder genannte Test das Werkzeug tatsächlich enthält.
- Protokoll: ungültiges JSON, Batch, falsche Version/ID, Benachrichtigung (202), Übergröße (413), unbekannte Methode, Initialisierung mit unbekannter Version, `ping`.
- Nicht abgedeckt: HTTP-Transport, OAuth/Token-Ausstellung, echte MCP-Clients (ChatGPT, Claude), Widget-Oberfläche, gültige Schreibausführung von `article_create_draft` mit echtem Auftragsagenten.
- Die schlanke Schema-Prüfung validiert nur string/integer/object; Felder anderer Typen (boolean/array) gibt es derzeit in keinem Werkzeug (Test hält die Liste fest, damit neue Typen auffallen).

## LLM-Provider-Abdeckung (Test: `runner/test/provider-matrix.test.mjs`)

Jeder Adapter gegen Mock-Endpunkte (kein Netz, kein Schlüssel, keine Kosten): anthropic, openai (Responses), openai (Chat-Gateway), azure, google – je 10 gleiche Prüfungen – sowie direct und mock.
- **Anfrage (tatsächlich gesendeter Körper):** Endpunkt, Methode, Schlüssel nur im Header (nie in URL oder Körper), Modell, Anweisung im System-Teil, Kontextdokumente nur im Nutzer-Teil, aktuelles Datum, Ausgabelimit; OpenAI: `store:false`.
- **Antwort:** Normalisierung (Frontmatter, KI-Kennzeichnung), gemessene Tokens, Kosten nur aus bekannten Preisen, Lauf-ID; leere/Frontmatter-lose/Skript-Antworten → `invalid_output` mit festem Kürzel, nie Inhalt.
- **Fehler:** HTTP 400–404 endgültig, 408/504 Zeitüberschreitung, 429 mit Retry-After, 5xx wiederholbar; Netzfehler wiederholbar; Abbruch gibt den Abbruchgrund zurück; kein JSON → `invalid_output`; kein stiller Wiederholversuch im Adapter.
- **Budget:** Ausgabelimit 512…32000, zu großer Kontext scheitert vor dem Netzaufruf; Token-Limit-Abbruch → eine Wiederholung mit höherem Limit (Verbrauch beider Versuche), danach Fehler, nie Teiltext – je Anbieterformat.
- **Websuche/Batch:** nur wo vorgesehen (anthropic, openai-Responses, google; Batch nur openai-Responses), sonst Ablehnung ohne Netzaufruf; Azure: Option wirkungslos.
- **Azure/Google:** Endpunkt- und Modellvalidierung; **direct:** kein Netz, keine Kosten, Größengrenzen; **mock:** deterministisch.
- **F-32 (behoben):** Eine *leere* Preisvariable (`PRICE_<ANBIETER>_IN/OUT_CENTS_PER_MTOK=`) wurde als Preis 0 gelesen und lieferte Kosten 0 statt „unbekannt“ (ADR-AI-004). Jetzt: leer = unbekannt.
- **Abgrenzung:** Die Adapter bilden den *internen* Rechercheweg (Agent/Runner ruft den Anbieter selbst). Der *externe* Weg (MCP-Client liefert Daten bzw. fertigen Text) läuft über `direct` und die MCP-Werkzeuge; die Anfragekörper mit echtem Kontext der Wissensbasis prüfen die Replay-Skripte `tools/replay/llm-*.mjs`.
- **Nicht abgedeckt:** echte Provider-Antworten (keine Live-Integration getestet), Preise/Abrechnung realer Rechnungen, Batch-Austausch mit echten Anbieter-Batch-APIs (nur der Hook), Streaming.

## Cloud-/Staging-Vorbereitung (Skript: `tools/capabilities/staging-readiness.mjs`, Plan: `docs/STAGING-TEST-PLAN.md`, Test: `agent/test/staging-readiness.test.mjs`)

Nur Bereitschaftsprüfung (lesend, kein Netz, keine Provisionierung, keine Zugangsdaten im Bericht). **Ein Cloud-Lauf ist BLOCKED**, solange kein isoliertes Staging mit Betreiberfreigabe existiert; „bestanden“ gibt es für Cloud-Tests nicht. Die sieben geplanten Staging-Fälle (C1–C7) sind nicht implementiert und stehen als BLOCKED im Plan.

## Dauerkommandos und Gesamtmatrix

Alle Gruppen laufen über `tools/capabilities/run-groups.mjs` (Definition: `tools/capabilities/groups.mjs`). Ein Aufruf ersetzt keine Freigaben: keine Live-Abrufe, kein Deploy.
- `node tools/capabilities/run-groups.mjs --list` – Gruppen anzeigen.
- `node tools/capabilities/run-groups.mjs <gruppe>...` – einzelne Gruppen (discovery, html, http, parser, mapping, provider, deeplink, master, knowledge, mcp, llm, security, migration, faults, replay, cloud, full).
- `node tools/capabilities/run-groups.mjs --all` – alle Gruppen außer `e2e`. Ergebnis: `artifacts/capability-coverage/test-results.json`.
- `node tools/capabilities/build-matrix.mjs --docs` – Gesamtmatrix aus Registry, Testergebnissen und Regelketten: `artifacts/capability-coverage/capability-matrix.{json,md}` und `docs/CAPABILITY-MATRIX.md`.
- Status: PASS, PASS (mit SKIP), FAIL, BLOCKED, MANUAL. BLOCKED (Cloud/Staging) und MANUAL (`e2e`, Playwright gegen den Entwicklungsserver) zählen nicht als bestanden.
- Voraussetzung für PHP-Gruppen: Umgebungsvariable `PHP_INI` (ini mit PDO), PHP im Pfad, lokale Test-Datenbank (`tools/replay`).
- Die Gruppe `full` führt die expliziten Testlisten aus `agent/package.json` und `runner/package.json` sowie PHPUnit, Token-Lint und Release-Parität aus.

## Korrekturstand (F-18, F-19, F-21, F-22, F-23, F-25, F-26 behoben)

- **F-18** Gekürzte Kennungslisten werden als unvollständig gekennzeichnet (Gesamtzahl, übernommene Anzahl, Provenienz).
- **F-19** `Retry-After` (429/503) wird begrenzt (inline ≤ 30 s, persistent ≤ 24 h) mit Jitter beachtet, persistent für Quellen, Lookups und Queue.
- **F-21** json_api-Pagination (`page|offset|cursor`) mit Limits für Seiten (≤ 10), Ergebnisse (≤ 200), Bytes (≤ 2 MB); Ergebnis nennt Vollständigkeit und Abbruchgrund bis MCP und LLM-Kontext.
- **F-22** `adv` ist Kennungstyp der Anreicherung V2.
- **F-23** `lookupStrategy` je Regel: `all` (Standard, komplementäre Quellen wie NVD+EPSS zusammen), `first_found`, `source_flags`.
- **F-25** MCP-Tools `knowledge_search_documents` und `knowledge_get_document` (Scope `articles:read`); nur Dokumente öffentlicher, aktiver Catalogs; Pagination, Zeichenbudget, Provenienz; Dokumentzeile im LLM-Kontext.
- **F-26** CSV-Trennzeichen `,` `;` Tab oder `auto`; Mehrdeutiges und Ungültiges wird gemeldet.

Testinfrastruktur (F-33..F-40): `tools/capabilities/` – getrennte Status PASS/FAIL/SKIP/BLOCKED/MANUAL/READY/STALE, Provenance (voller Commit, Arbeitsbaum, Lauf-ID, Fixture-Version), kuratierte `coverage-map.json`, maschinenlesbares `findings.json`; Bericht über `build-report.mjs` (JSON + Markdown).
