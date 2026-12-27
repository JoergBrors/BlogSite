# ADR-PLATFORM-008 – Provider- und Secret-Verwaltung
Status: vorgeschlagen (2026-12-20), ergänzt ADR-AGENT-003; siehe ADR-PLATFORM-001

## Entscheidung
Zentral liegen **Providerprofile**: Name, Anbieter, Modell, erlaubte Endpunkte, Limits, **Secret-Referenz (nur ein Name)**, zugewiesene Runtimes. Den API-Schlüssel hält ausschließlich die Runtime (Umgebungsvariable `BLOGSITE_SECRET_<REF>`, Docker Secret `/run/secrets/<ref>` oder Cloud Managed Identity). Die Runtime meldet nur boolesch, ob die Referenz verwendbar ist. BlogSite kann Secrets weder lesen noch zurückfordern. Ein Workload darf nur Referenzen seines Providerprofils nutzen.

## Nachtrag 2026-12-27: Datum und Google-Websuche

- **Datum:** Jede Modellanfrage enthält „Heutiges Datum (UTC)“, damit Modelle nicht mit ihrem Trainingsdatum arbeiten.
- **Websuche (Option je Komponente, `webSearch`, nur Provider `google`):** Der Google-Adapter sendet dann `tools: [{ google_search: {} }]` (Grounding mit Google Search, Gemini API). Aus den `groundingChunks` entsteht im Entwurf der Abschnitt „Quellen der Websuche“ (nur https, bereinigte Titel, höchstens 20, ohne Duplikate). Suchergebnisse sind unvertrauenswürdige Daten (Sicherheitsregeln wie bei festen Quellen); es werden keine Werkzeuge ausgeführt. Standard aus.
- **Kosten:** Suchanfragen werden von Google zusätzlich berechnet und sind in der lokalen Kostenanzeige nicht enthalten; die Kostenbegrenzung der Komponente greift nur auf Tokens. Die Option ist deshalb ausdrücklich zu aktivieren.
- **Grenzen:** Google Search lässt sich laut Anbieterdokumentation nicht im selben Request mit Funktionsaufrufen kombinieren; BlogSite nutzt keine Funktionsaufrufe im Google-Adapter. „Denkteile“ (`thought`) der Modellantwort werden verworfen.
- Tests: `runner/test/adapters.test.mjs`, `agent/test/central.test.mjs`, `ConfigServiceTest::testWebSearchOptionOnlyForGoogle`.
