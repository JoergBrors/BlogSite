# Engineering-Transport und Qualität (P0 Transport & Quality Fix)

Ergänzt ADR-CATALOG-030 und `docs/ENGINEERING-QUALITY-CAUSES.md`. Getestet synthetisch, **keine Live-Abrufe**.

## Root Cause (Lauf Z2GBR7MF…, Draft 3428)
Der Live-Dry-Run benutzte eine Wrapper-Funktion, die nur zählte und an `o.fetchImpl` delegierte. Im Produktivpfad (`engineering-job`) ist `fetchImpl` nicht gesetzt: jeder Abruf scheiterte mit einem TypeError, klassifiziert als `network`, 0 Byte, Request gezählt (2 Requests, 292 ms). Die Probe lief dagegen über den echten Transport (`governedFetch` → `safeFetch`, DNS-Pinning) und war erfolgreich. Zusätzlich setzte der Dry-Run einen festen Fake-Resolver (`93.184.216.34`), sodass die SSRF-Prüfung nie gegen echte Adressen lief. Reproduziert ohne Netz: Live-Dry-Run ohne `fetchImpl` → `network`.

## Änderungen
- Gemeinsamer Transport: Dry-Run, Probe, Catalog-Abruf (`runSource`) und Enrichment (`fetchPolicy`) gehen über `governedFetch` → `safeFetch`. Der Dry-Run beobachtet (`observe`) und begrenzt (`gate`) nur noch, ersetzt den Transport nie. Request-Budget gilt je Hop/Versuch.
- `safeFetch`: Adressen IPv4 vor IPv6, Fallback nur bei Verbindungsfehlern (jede Adresse vorher gegen SSRF geprüft); Fehler tragen `tcode`.
- `src/gateway/transport.mjs`: Codes `dns_failure, tcp_refused, tcp_unreachable, tcp_reset, tls_failure, timeout, ssrf_blocked, host_not_allowed, invalid_url, robots_disallowed, too_many_redirects, too_large, decode_failed, type_not_allowed, empty_response, rate_limited, http_5xx, http_4xx, budget_exhausted, transport_unavailable`; je Code Stufe, Wiederholbarkeit, Handlungsempfehlung, bereinigte Ursachenkette (ohne Query, Tokens, Stacktrace), Status, Bytes, Zeit, Versuche. Keine KI.
- Retries mit Backoff (Jitter) nur für transiente Fehler, Budget-/Deadline-begrenzt; nie bei SSRF, Host, TLS, Weiterleitungen, Größe. 5xx-Wiederholung nur auf Anforderung (`retryStatus`).
- Qualität: Transportfehler = Ursache `transport` (Laufzeit, Stufe `fetch`), nie `source_data`; abhängige Prüfungen bleiben `unknown`. Leere Antwort = `empty_response`.
- Anreicherung: jede nicht ausgeführte Stufe nennt den Grund (global aus, einzeln deaktiviert, keine Datensätze, fehlende Quellbindung).
- Quellenspezifische Aktualität: `source.freshness = {kind: news|historical|events|reglements, maxAgeDays?}` (Schema, 1–3650 Tage); `historical` = nicht anwendbar, `events` 365, `reglements` 730 Tage Standard.
- Quality-Report enthält `runtimeVersion`.

## Tests
`agent/test/transport.test.mjs` (Klassifikation, Bereinigung, SSRF, Redirects, identische WordPress-URL mit mehreren Query-Parametern auf allen Pfaden, Root-Cause-Regression, Retries, Budget, Freshness), `tests/Unit/CatalogImportTest.php` (Freshness-Schema).

## Nicht geprüft / offen
- Isolierter GMM-Live-Dry-Run, article_url-Anreicherung/Persistierung/Knowledge/MCP gegen echte Quellen: **nicht ausgeführt** (braucht Freigabe für Live-Abrufe).
- Cockpit-Darstellung der Transportdiagnose: Belege erscheinen in den Quality-Befunden (Code, Stufe, Wiederholbarkeit, Bytes, Zeit, Versuche, Empfehlung); eine eigene Cockpit-Ansicht ist nicht gebaut.
- Lokal schlägt `EnrichmentMasterTest::testMigrationSharesIdenticalRulesAndLinksCatalogs` fehl (Umgebung, unabhängig von dieser Änderung; CI war grün).

## Nachtrag: verbleibender Fehler im DEV-Retest (Execution a791a40a8ee61e16)
**Root Cause:** Der Engineering-Lauf speichert seinen Zustand je Lauf-ID und Eingabe (`.dev/agent-data/eng-<runId>-<hash>.json`) und nimmt Schritte mit gleicher Eingabe aus dem Zwischenspeicher („cached“). Der fehlgeschlagene Live-Dry-Run aus dem Lauf vor dem Transport-Fix (292 ms, 0 Byte, `network`) wurde beim Retest unverändert wiederverwendet: der neue Transport wurde nie ausgeführt. Belegt durch den lokalen Zustand: Schritte `dryrun`/`score`/`diagnose` = `cached`, identische 292 ms und Ursache `source_data` (Stand vor dem Fix). Report-Zeitstempel und executionId stimmten, weil der Upload neu lief, nicht die Abrufe.
**Fix:** Live-Schritte werden nur innerhalb derselben Ausführung (`executionId`) wiederverwendet; `ENGINE_REV` entwertet Zwischenspeicher älterer Programmstände. Berichte nennen `build` (Agent-Commit nur aus `AGENT_BUILD_COMMIT` bzw. `build-info.json`, sonst `null`, `engineRev`, `transportRev`). Transportfehler erscheinen auch in der Parsing-Stufe als `fetch:<quelle>:<code>`.
**Tests:** GMM-Parität (beide Original-URLs über Probe, Catalog-Fetch, Dry-Run mit identischem Aufruf), Regression „alter Fehlschlag wird nicht wiederverwendet“.
**Nicht nachgewiesen:** Live-Dry-Run der GMM-Quellen, Anreicherung, Knowledge-Persistierung, MCP-Übergabe (nicht ausgeführt).
