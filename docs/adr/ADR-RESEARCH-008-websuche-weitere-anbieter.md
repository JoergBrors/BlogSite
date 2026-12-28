# ADR-RESEARCH-008: KI-Websuche auch mit Google und Anthropic

Status: angenommen (ausdrücklich vom Betreiber beauftragt); erweitert ADR-RESEARCH-007

## Kontext
`research.webSearch` war auf den Anbieter `openai` beschränkt (Server, Agent, Runner, UI-Text).

## Entscheidung
- Die Einstellung bleibt Opt-in je Komponente (Standard aus). Erlaubte Anbieter: `openai`, `google`, `anthropic` (Liste `ResearchProfile::WEBSEARCH_PROVIDERS` und `WEBSEARCH_PROVIDERS` in `agent/src/definition.mjs`, bewusst gespiegelt).
- Der Runner entscheidet über die Adapter-Fähigkeit `supportsWebSearch(url)`, nicht mehr über den Namen `openai`. OpenAI im Chat-Gateway-Format bleibt `websuche_nicht_unterstuetzt`; Adapter ohne Fähigkeit (azure, direct, mock) ignorieren die Option.
- Google: Grounding mit `google_search`; Quellen aus `groundingChunks`, Suchzahl aus `webSearchQueries`. Keine Obergrenze der Aufrufe möglich.
- Anthropic: serverseitiges Werkzeug `web_search_20250305`, Aufrufe über `max_uses` je Tiefe (2/4/6/8) begrenzt; Quellen aus `web_search_tool_result` und Zitaten, Suchzahl aus `server_tool_use`.
- Unverändert: Treffer sind unvertrauenswürdige Daten, nur https-Quellen (höchstens 20), Hinweis im Bericht, Hinweis bei nicht ausgeführter Suche, kein Batch, Veröffentlichung nur nach manueller Freigabe. Kosten der Suche bleiben „unbekannt“, solange keine Preise hinterlegt sind.

## Tests
`runner/test/adapters.test.mjs`, `agent/test/research.test.mjs`, `tests/Unit/ConfigServiceTest.php`.
