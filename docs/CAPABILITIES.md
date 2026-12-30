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
