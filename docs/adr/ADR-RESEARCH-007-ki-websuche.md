# ADR-RESEARCH-007: OpenAI Responses-Adapter und begrenzte KI-Websuche

Status: angenommen (ausdrücklich vom Betreiber beauftragt); ändert ADR-CATALOG-012 für diesen einen Fall

## Kontext
ADR-CATALOG-012 machte Catalogs zur einzigen externen Quelle der Recherche und entfernte die Websuche. Der Betreiber wünscht zusätzlich eine Websuche durch die KI. Der OpenAI-Adapter nutzte bisher Chat Completions ohne Websuche.

## Entscheidung
- Der OpenAI-Adapter nutzt die **Responses API** (`POST /v1/responses`, nur `fetch`, kein SDK; `store: false`, damit beim Anbieter nichts abgelegt wird). Ein im Providerprofil hinterlegter Endpunkt auf `/chat/completions` (OpenAI-kompatibles Gateway) bleibt im Chat-Format.
- **Websuche ist Opt-in je Komponente** (`research.webSearch`, Standard aus): nur Anbieter `openai`, nur im Responses-Format. Server und Agent lehnen andere Kombinationen ab (Gateway im Chat-Format: Fehler `websuche_nicht_unterstuetzt`, kein Aufruf). Das Werkzeug `web_search` ist das einzige, das die KI nutzen darf; die Zahl der Werkzeugaufrufe ist je Tiefe begrenzt (2/4/6/8, `max_tool_calls`).
- Treffer sind unvertrauenswürdige Daten (Sicherheitsregeln im Systemtext). Der Bericht erhält einen Hinweis „Teile stammen aus einer KI-Websuche, nicht aus den Catalogs“ und eine Quellenliste (nur https, ohne Duplikate, höchstens 20). Veröffentlicht wird weiterhin nur nach manueller Freigabe.
- Catalogs bleiben die Grundlage; die Websuche ergänzt sie nur. Es gibt keine einzelnen Quellen-URLs an der Komponente.
- Kosten: Websuche wird zusätzlich abgerechnet; ohne hinterlegte Preise bleiben Kosten „unbekannt“.
- **Nicht** umgesetzt: Agents SDK/Agents API, Batch (weiterhin „nicht unterstützt“ für echte Anbieter, ADR-AI-003).

## Tests
`runner/test/adapters.test.mjs` (Responses-Form, Websuche an/aus, Quellenliste, Gateway), `tests/Unit/ResearchProfileTest.php`, `tests/Unit/ConfigServiceTest.php`.

## Ergänzung: Websuche wird erzwungen und nachweisbar (2026-12-27)
- Bei aktivierter Websuche setzt der Adapter `tool_choice: "required"` (mindestens ein Suchaufruf) und hängt einen Suchauftrag an die Nutzereingabe an: zuerst Lücken der Catalog-Daten benennen (CVE-Kennung, CVSS, EPSS, bekannte Ausnutzung), gezielt danach suchen, Herkunft (Catalog/Websuche) angeben, Unbelegtes als „nicht belegt“ lassen.
- Der Adapter zählt `web_search_call`-Einträge der Antwort. Wurde trotz Aktivierung nicht gesucht, steht im Bericht ein ausdrücklicher Hinweis statt der Quellenliste.
- Test: `runner/test/adapters.test.mjs` (simulierte Antworten, kein echter Aufruf).

## Folge-ADR
Die Beschränkung auf OpenAI hebt [ADR-RESEARCH-008](ADR-RESEARCH-008-websuche-weitere-anbieter.md) auf (Google und Anthropic).
