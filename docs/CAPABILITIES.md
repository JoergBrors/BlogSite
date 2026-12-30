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
