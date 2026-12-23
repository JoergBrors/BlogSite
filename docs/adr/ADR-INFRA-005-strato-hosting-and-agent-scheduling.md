# ADR-005 – STRATO-Hosting, PHP/MariaDB und Agenten-Scheduling

- Status: Akzeptiert (Architekturentscheidung; Tarifabnahme ausstehend)
- Datum: 2026-12-17
- Geltungsbereich: BlogSite, öffentliche PWA, Redaktion, Agentenintegration und Betrieb

## Kontext

BlogSite wird auf STRATO-Webhosting betrieben. Rechercheagenten von OpenAI, Google und Azure AI Foundry sollen regelmäßig öffentliche Quellen auswerten und redaktionell prüfbare Ergebnisse liefern. Zusätzliche MCP-Server müssen integrierbar sein. Die Verfügbarkeit und Zuverlässigkeit nativer Cronjobs darf nicht vorausgesetzt werden.

## Entscheidung

Die folgenden Anforderungen sind verbindlich (MUSS), sofern nicht ausdrücklich als optional gekennzeichnet.

### Hosting und Laufzeit

- PHP 8.x in einer zum Deploymentzeitpunkt sicherheitsunterstützten und vom Tarif angebotenen Version; MariaDB in einer unterstützten Tarifversion; PDO mit vorbereiteten Anweisungen und InnoDB-Transaktionen.
- Kein Python, Node.js, Docker, Root-Zugriff, Datenbank-Adminrecht oder dauerhaft laufender Worker als Voraussetzung auf STRATO.
- Öffentliche PWA, REST-API und geschützter Redaktionsbereich werden logisch getrennt. HTTPS ist verpflichtend. Webroot und Dateilayout: siehe [docs/HOSTING-WEBROOT.md](../HOSTING-WEBROOT.md). Konfiguration, Secrets und nicht öffentliche Dateien liegen außerhalb des öffentlichen Webroots; keine Secrets im Git-Repository.
- Vor Deployment sind konkrete PHP- und MariaDB-Versionen, PDO-Treiber, cURL/TLS, ausgehende HTTPS-Verbindungen, Webroot, Speicher- und Laufzeitlimits, SSH/SFTP, Cron-Verfügbarkeit und Backup-/Restore-Verfahren zu dokumentieren.

### Scheduler und Agentenlaufzeit

- Scheduler und Agenten-Executor werden über austauschbare Schnittstellen entkoppelt. MariaDB verwaltet den dauerhaften Jobzustand.
- Externer Scheduler: GitHub Actions ist der bevorzugte MVP-Provider, vorbehaltlich der Prüfung seiner Laufzeit-, Kosten- und Scheduling-Grenzen. Zeitgesteuerte Ausführungen sind nicht als minutengenau garantiert anzusehen.
- STRATO-Cron ist optional und nur bei nachgewiesener Tarifunterstützung zulässig. Er darf kurze Aufgaben wie Statusabgleich, Job-Erzeugung oder Aufräumarbeiten übernehmen. Keine Abhängigkeit von nativen Cronjobs.
- Alternativen: Azure Functions Timer, Azure Logic Apps, Google Cloud Scheduler mit geeigneter Runtime. Manuelle Auslösung durch berechtigte Administratoren ist verpflichtend.
- Die eigentliche Agentenausführung erfolgt außerhalb des Webspaces über dokumentierte Provider-APIs bzw. geeignete externe Runner. Anbieter ohne geeignete programmatische Schnittstelle werden nicht automatisch eingeplant.
- Kein ungeschützter HTTP-Cron; externe Aufrufe erfolgen ausschließlich über authentifizierte HTTPS-APIs. Kein direkter externer MariaDB-Zugriff erforderlich.

### Ablauf

1. Scheduler erzeugt einen fälligen Auftrag mit eindeutiger Idempotenzkennung (Agent, Konfigurationsversion, geplantes UTC-Zeitfenster).
2. Externer Worker beansprucht den Auftrag atomar und erhält eine zeitlich begrenzte Lease.
3. Der Worker startet den versionierten deklarativen Agenten mit freigegebenen öffentlichen Quellen, erlaubten MCP-Servern und Kosten-/Zeitlimits.
4. Der Worker erfasst Provider-Run-ID und Status, verarbeitet Ergebnisse asynchron per Polling oder authentifiziertem Callback und validiert das Ergebnisformat.
5. Private Ergebnisentwürfe einschließlich Titel, Tags, Text, Quellen und ursprünglicher Dateinamen werden außerhalb von STRATO mit age für den öffentlichen Empfängerschlüssel verschlüsselt. Nur neutrale Kennungen, notwendige Betriebsmetadaten und Ciphertext gelangen auf STRATO.
6. Berechtigte Redakteure laden den Entwurf herunter, entschlüsseln und prüfen ihn mit einem separat bezogenen lokalen Autorenwerkzeug. Erst die ausdrücklich freigegebene öffentliche Fassung wird veröffentlicht. Eine frühere öffentliche Version bleibt wiederherstellbar.

### Agent Registry und Jobverwaltung

Vorgesehene Tabellen (Namen als Implementierungsvorschlag): agents, agent_versions, agent_schedules, agent_jobs, agent_runs, agent_results, mcp_servers, agent_mcp_servers, review_tasks und audit_events.

Agentendefinitionen sind deklarativ und versioniert; sie enthalten Provider, Modell bzw. Agent-ID, Instruktionen, Quellen-Allowlist, erlaubte MCP-Server und Werkzeuge, Zeitplan, Review-Regeln sowie Zeit- und Kostenbudgets. Keine Zugangsdaten in Definitionen. Nicht öffentliche Konfigurationsinhalte dürfen nicht im Klartext auf STRATO gespeichert werden.

Jobzustände: queued, leased, running, retry_wait, succeeded, failed, cancelled. Ein Erfolg bedeutet nur, dass das verschlüsselte Ergebnis sicher abgelegt wurde, nicht dass ein Artikel veröffentlicht wurde.

- Eindeutige Datenbank-Constraints, atomare Claims, Lease-Ablauf und Fencing-Token verhindern konkurrierende Zustandsänderungen. Veraltete Worker dürfen keine Ergebnisse überschreiben.
- At-least-once-Ausführung mit idempotenter Ergebnisspeicherung; keine Exactly-once-Garantie gegenüber fremden APIs. Bei unklarem Provider-Start zunächst Status abgleichen, bevor erneut gestartet wird.
- Begrenzte Wiederholungen mit exponentiellem Backoff und Jitter für vorübergehende Fehler; permanente Fehler und ausgeschöpfte Budgets führen zu einem sichtbaren Fehlerstatus. Rate Limits und Retry-After berücksichtigen.
- Konfigurierbare Parallelitätsgrenzen pro Agent und Provider, globale Budgets, Laufzeitlimits und Abbruchmöglichkeiten. Verpasste Zeitfenster werden nach einer dokumentierten Catch-up-Regel behandelt; keine unbegrenzte Nachholung.
- Zeitstempel in UTC, Anzeige und Zeitplaninterpretation in konfigurierter Zeitzone (Standard Europe/Berlin); Sommerzeitfälle explizit testen.

### Identität, Sicherheit und Datenschutz

- Microsoft Entra ID für menschliche Authentifizierung und serverseitige rollenbasierte Autorisierung gemäß Identity-ADR. Öffentliche Artikel bleiben anonym zugänglich.
- Externe Worker erhalten getrennte Maschinenidentitäten mit kurzlebigen, zielgruppengebundenen Tokens, vorzugsweise Entra Workload Identity Federation, sofern verfügbar. Tokenprüfung umfasst Signatur, Issuer, Audience, Ablauf und zulässige App-Rollen. Scheduler, Ergebnis-Upload und Publikation sind getrennte Berechtigungen.
- Agenten besitzen niemals Publikationsrechte oder private age-Schlüssel. Private Entwürfe werden nicht an Modellanbieter übermittelt. Provider- und MCP-Zugangsdaten verbleiben in der externen Runtime, soweit für STRATO nicht zwingend erforderlich.
- MCP-Server und Werkzeuge werden ausdrücklich freigegeben; minimale Berechtigungen, keine unkontrollierte Tool-Ausführung, keine Vertrauensannahme für Quelltexte oder Tool-Ausgaben. Prompt-Injection, SSRF und unzulässige Datenweitergabe sind zu berücksichtigen.
- Keine privaten Klartexte in Datenbank, Webspace, Logs, Telemetrie, Suchindex, PWA-Cache oder Backups. Keine Entschlüsselung durch PHP oder vom Webspace ausgeliefertes JavaScript. Offline-Schlüsselkopie und getesteter Wiederherstellungsprozess sind verpflichtend.
- Ein kompromittierter Host kann öffentliche Inhalte manipulieren, Ciphertext löschen und Betriebsmetadaten einsehen; ein kompromittierter Autorenrechner kann Klartext preisgeben. Verschlüsselung ersetzt keine Zugriffskontrolle oder Backups.

### Betrieb und Monitoring

Das Admin-Dashboard zeigt letzte und nächste geplante Ausführung, Jobzustand, Laufzeit, Retry-Anzahl, Provider, neutrale Fehlercodes, Kosten soweit verfügbar und veraltete oder festhängende Jobs. Fehlende Kostendaten dürfen nicht als null Kosten interpretiert werden. Logs enthalten keine Prompts, Antworten, privaten Dateinamen oder Tokens. Warnungen bei wiederholten Fehlern, überfälligen Jobs und Budgetüberschreitungen. Backup und Restore umfassen Jobzustände, öffentliche Versionen und verschlüsselte Entwürfe; nach Restore werden externe Runs abgeglichen, bevor Aufträge erneut gestartet werden.

## Alternativen

- Nur STRATO-Cron: verworfen wegen Tarifabhängigkeit und begrenzter Ausführungsumgebung.
- Permanenter Worker oder eigener VPS: für den MVP verworfen wegen zusätzlicher Betriebs- und Sicherheitslast; spätere Migration möglich.
- Vollständig providergebundene Planung: verworfen als alleinige Lösung wegen Lock-in und uneinheitlicher Statusverwaltung.
- Synchrone Agentenausführung in PHP-Webrequests: verworfen wegen Timeouts, Ressourcenbindung und fehlender Wiederanlaufbarkeit.

## Konsequenzen

STRATO bleibt schlank; externe Agentenlaufzeiten verursachen zusätzliche Kosten und Integrationsaufwand. Es gibt keine Garantie für minutengenaue Ausführung. Die Provider-Adapter müssen getrennt getestet werden. Der MVP benötigt zunächst einen externen Runner, eine authentifizierte Job-API, einen Agentenadapter und den lokalen age-Redaktionsworkflow.

## Abnahmekriterien

- Lokaler MVP mit PHP/MariaDB und synthetischen Daten; Migrationen, .env.example ohne Zugangsdaten sowie STRATO- und Backup-/Restore-Anleitung vorhanden.
- Ein geplanter sowie ein manuell ausgelöster Auftrag funktionieren ohne STRATO-Cron. Ein optionaler nativer Cron wird erst nach Tarifprüfung aktiviert.
- Doppelte Trigger, konkurrierende Claims, Lease-Ablauf, Worker-Absturz, Provider-Timeout, Rate Limit, Budgetgrenze und Sommerzeit werden getestet.
- Unberechtigte Job-Aufrufe, Ergebnis-Uploads und Publikationsversuche werden abgewiesen. Ein Agent kann nicht veröffentlichen.
- Private synthetische Titel, Texte, Tags und Anhänge sind in SQL-Dump, Webspace-Kopie und Logs nicht im Klartext auffindbar. Lokale Entschlüsselung gelingt mit richtigem Schlüssel und Offline-Kopie, scheitert mit falschem Schlüssel und manipuliertem Ciphertext.
- Öffentliche Suche, Review, explizite Publikation, Versionswiederherstellung und PWA-Cache-Trennung funktionieren.
- Kein Live-Deployment und keine Tests mit echten Zugangsdaten ohne ausdrückliche Freigabe.

## Offene Punkte und Referenzen

Konkreter STRATO-Tarif, native Cron-Unterstützung, exakte Runtime-Versionen, API-Verfügbarkeit der Agentenprovider, GitHub-Actions-Limits und endgültige Maschinenidentitätskonfiguration sind vor produktiver Nutzung zu prüfen. Die ADR setzt keine unbestätigten Tariflimits als Fakten voraus.

- STRATO Cron-Dokumentation: https://www.strato.de/faq/hosting/so-einfach-richten-sie-ihre-cron-jobs-ein/
- GitHub Actions Scheduling: https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#schedule
- age: https://age-encryption.org/
- Ergänzende Design-, Identity-, Security- und MCP/Agenten-ADRs gelten weiterhin; ihre konkreten Dateinamen sind beim Zusammenführen des ADR-Verzeichnisses abzugleichen.

## Umsetzungsstand (P4, lokaler MVP)

**Server (PHP/MariaDB, `src/Agents/`, Migration `005_agents.sql`):**
- Tabellen `agents`, `agent_versions`, `agent_jobs`, `agent_results`. Die Tabellen `agent_schedules`, `mcp_servers`, `agent_mcp_servers`, `review_tasks` und `agent_runs` sind noch nicht umgesetzt: Der Zeitplan steckt in der versionierten Definition, MCP-Server stehen vorerst nur als freigegebene Namen in der Definition.
- **Definition** (`AgentDefinition`): streng validiert, unbekannte Felder werden abgelehnt (so kann kein `api_key` hineingeraten). Sie enthält nur einen neutralen Verweis `instructions_ref` auf die Anweisungsdatei in der externen Runtime, keinen Instruktionstext. Pflicht: mindestens ein öffentlicher age-Empfänger.
- **Zeitplan** (`Schedule`): `daily` (Ortszeit, Wochentage), `interval` (an UTC ausgerichtet), `manual`. Sommerzeit: eine nicht existierende Ortszeit läuft zur nächsten gültigen Zeit; eine doppelte nur beim ersten Auftreten. Getestet für 29.03. und 25.10.2026.
- **Catch-up-Regel:** Pro Agent wird nur das neueste fällige Fenster erzeugt, und nur innerhalb von `catchup_minutes` (Standard 120). Ältere verpasste Fenster verfallen.
- **Jobqueue** (`JobQueue`): Idempotenzschlüssel (Agent, Konfigurationsversion, UTC-Fenster) mit Unique-Constraint; atomarer Claim mit Lease; Fencing-Token steigt bei jedem Claim, veraltete Worker können weder Heartbeat noch Ergebnis noch Fehler schreiben; Abbruch erhöht den Fence ebenfalls. Retry mit exponentiellem Backoff (30 s · 2^(n−1), höchstens 1 h, ±20 % Jitter, `Retry-After` wird beachtet); Lease-Ablauf (Worker-Absturz) → erneut einreihen oder `failed`. Parallelitätsgrenze je Agent, Laufzeitbudget (Heartbeat verweigert danach), Tageskostenbudget: **unbekannte Kosten zählen mit dem Höchstwert je Lauf, nie als 0**.
- **Ergebnisse:** nur age-Chiffrat (Header-Prüfung, ≤ 8 MB), idempotent (gleicher Hash = Duplikat, anderer Hash = Konflikt). „succeeded“ bedeutet nur: Chiffrat abgelegt.
- **Agent-API (ersetzt durch ADR-AGENT-003/ADR-CONNECT-009, Code entfernt)** `/api/agent/jobs/{tick,claim,{id}/heartbeat,{id}/result,{id}/fail}`: nur `POST`, nur Bearer-Access-Token, keine Sitzung. `MachineTokenVerifier` prüft Signatur (nur RS256, JWKS des Tenants), Issuer (v2.0), Tenant, Audience (`AGENT_API_AUDIENCE`), Ablauf und App-Rolle `BlogSite.Agent`; ID-Tokens (`nonce`) und delegierte Tokens (`scp`) werden abgewiesen. Tick, Claim und Ergebnis sind getrennte Berechtigungen (`agent.tick`, `agent.claim`, `agent.result`); es gibt keine Publikationsroute. Rate-Limit und Audit mit neutralen Codes. Ohne `ENTRA_TENANT_ID`/`AGENT_API_AUDIENCE` antwortet die API mit 503.
- **Oberfläche:** `/admin/agenten` (Admin, `agent.manage`): Agenten, letzter/nächster Lauf, Jobliste, Warnungen (3 Fehler in Folge, abgelaufene Lease, überfälliger Job), manuell auslösen, (de)aktivieren, Job abbrechen, Definition als neue Version speichern. `/workspace/agenten` (Editor, `agent.results.read`): Chiffrat laden, lokal importieren. Alle Aktionen mit CSRF, Rate-Limit und Audit.

**Externer Runner (`runner/`, `.github/workflows/agent-runner.yml`):** Der Runner beansprucht Jobs, ruft einen Provider-Adapter, verschlüsselt mit age für die Empfänger der Definition und lädt nur das Chiffrat hoch. Zeitüberschreitung, Rate-Limit, ungültige Ausgabe, Budgetüberschreitung und verlorene Lease werden unterschieden; Fehlertexte gehen nie an den Server. Quellen nur über Allowlist (https, keine IPs/Userinfo/fremde Ports, Weiterleitungen einzeln geprüft). Vorhanden ist nur der **Testadapter `mock`**; echte Provider-Adapter sind noch offen. Der Workflow ist eine Vorlage und nicht aktiviert (`vars.BLOGSITE_API_URL` leer); er nutzt Workload Identity Federation und enthält keine Secrets.

**Tests:** `tests/Unit/AgentsTest.php` (14 Tests: Definition, DST, Catch-up, Idempotenz, exklusiver Claim, Lease-Ablauf, Fencing, Retry/Backoff, Klartext-Ablehnung, Budget, Token-Prüfung, Agent kann nicht veröffentlichen), `runner/test/runner.test.mjs` (9), `tests/e2e/agent-contract.mjs` (echter Runner gegen die echte PHP-API und MariaDB, lokale Entschlüsselung, falscher Schlüssel, manipuliertes Chiffrat, kein Klartext in der DB).

**Offen:** echte Provider-Adapter (Anthropic/OpenAI/Azure) mit Anbieter-API-Prüfung; MCP-Server-Registry mit Freigabe; `review_tasks` und automatisches Anlegen eines Entwurfs aus dem Ergebnis; separate Maschinenrollen (Scheduler/Worker) statt einer App-Rolle (bräuchte eine Ergänzung der IAM-ADR); Restore-Abgleich externer Runs; STRATO-Cron nur nach Tarifprüfung; Test mit echter Entra-Maschinenidentität (nur mit Freigabe).

### Provider-Adapter (Runner, Umsetzungsstand)

- **Vorhanden:** `anthropic` (Messages API) und `openai` (Chat Completions), beide über einen gemeinsamen Ablauf (`runner/src/adapters/llm.mjs`). Weitere Anbieter (z. B. Azure) lassen sich als neue Spezifikation (Endpunkt, Header, Body, Antwort-Parser) ergänzen. Modell-ID und Anweisungsdatei kommen aus der Agentendefinition, Zugangsdaten nur aus der Runner-Umgebung (`ANTHROPIC_API_KEY`, `OPENAI_API_KEY`), nie vom Server und nie in Logs oder Bodys.
- **Datenschutz:** Zum Anbieter gehen nur die Anweisungsdatei aus dem Runner-Repository (`runner/agents/<instructions_ref>`, flacher Dateiname, Pfadtricks abgelehnt) und öffentlich abgerufene Quellen (`@source https://…`, höchstens 10, nur Hosts der Allowlist, Weiterleitungen einzeln geprüft). Private Entwürfe und Serverdaten werden nie übermittelt.
- **Prompt-Injection:** Quellen stehen in abgegrenzten Datenblöcken, Begrenzer in Quelltexten werden neutralisiert, die Systemanweisung verbietet das Befolgen von Quellenanweisungen und Werkzeugaufrufe; es gibt keine Werkzeuge oder MCP-Anbindung. Die Ausgabe wird geprüft (Frontmatter mit Titel, kein `<script`/`javascript:`), `area: recherche` und `ai_generated: true` werden erzwungen.
- **Fehlerabbildung:** 429 → `provider_rate_limited` (mit `Retry-After`), 5xx → `provider_error` (wiederholbar), 408/504 und Netzwerkfehler → `provider_timeout`, 400/401/403/404 → `provider_error` (nicht wiederholbar), ungültige Ausgabe → `invalid_output` (nicht wiederholbar). Laufzeit- und Lease-Abbruch kommen über das Abbruchsignal des Runners.
- **Kosten:** nur aus Token-Zahlen und Preisen aus der Runner-Umgebung (`PRICE_<ANBIETER>_IN_CENTS_PER_MTOK`/`_OUT_…`), aufgerundet; ohne Angaben bleiben sie unbekannt (nie 0).
- **Tests:** `runner/test/adapters.test.mjs` (9 Tests, ausschließlich mit gefälschtem `fetch`). **Nicht getestet:** echte Anbieteraufrufe – dafür sind Zugangsdaten und eine ausdrückliche Freigabe nötig; die Anfrageformate folgen der öffentlichen Anbieterdokumentation und sind vor dem ersten Einsatz gegen die aktuelle API zu prüfen (Modellnamen, Parameter wie `max_completion_tokens`).

### MCP-Server-Registry (Umsetzungsstand)

- **Registry** (`mcp_servers`, Migration `006_mcp.sql`, `src/Agents/McpServers.php`): Name, URL, Beschreibung und eine **nicht leere** Werkzeug-Allowlist; keine Zugangsdaten (die bleiben in der externen Runtime). Verwaltung nur durch Admins (`agent.manage`) unter `/admin/agenten` mit CSRF, Rate-Limit und Audit (`mcp.save|toggle|delete`).
- **URL-Regeln (SSRF):** nur `https`, Port 443, öffentlicher Hostname (keine IP-Literale, kein `localhost`/`.local`/`.internal`/`.corp` usw.), kein Benutzerinfo, keine Query/Fragment, keine `..`-Pfade.
- **Deny by Default:** Eine Agentendefinition darf nur registrierte und aktive MCP-Server nennen; sonst wird sie beim Speichern abgelehnt. Ein Server, den ein Agent verwendet, lässt sich nicht löschen. Wird ein Server später deaktiviert, liefert der Claim ihn nicht mehr aus und der Runner bricht den Job nicht wiederholbar ab, statt ohne Freigabe weiterzulaufen.
- **Claim:** liefert zusätzlich `mcp_servers` (Name, URL, erlaubte Werkzeuge) nur für aktive, vom Agenten genannte Server. Der Runner (`runner/src/mcp.mjs`) lässt Werkzeugaufrufe nur laut Liste zu (`guardedCall`) und reicht die Liste an den Adapter weiter.
- **Grenze:** Die Provider-Adapter nutzen MCP noch **nicht** (Anfragen ohne Werkzeuge). Die Registry und die Durchsetzung stehen bereit; ein MCP-Client im Runner ist ein eigener Schritt und muss Ausgaben der Server als unvertrauenswürdige Daten behandeln und Quellen-/SSRF-Regeln der Allowlist einhalten.
- **Tests:** `tests/Unit/McpTest.php` (URL-/Namen-/Tool-Validierung, Freigabepflicht, Deaktivierung, Löschschutz), `runner/test/runner.test.mjs` (Freigabeprüfung, Werkzeug-Allowlist).

## Prüfaufgaben (review_tasks)

- Beim Speichern eines Agenten-Ergebnisses entsteht in derselben Transaktion genau eine Prüfaufgabe (`review_tasks`, `result_id` eindeutig, Zustand `open`).
- Redakteure (`agent.results.read` plus `draft.create`) können eine offene Aufgabe **übernehmen**: Das Chiffrat wird unverändert als eigener DRAFT des Redakteurs kopiert. Der Redakteur ist damit Autor, das 4-Augen-Prinzip bleibt erhalten. Die Übernahme ist ein atomarer Zustandswechsel (`open` → `adopted`); schlägt das Speichern fehl, wird die Aufgabe wieder geöffnet.
- **Verwerfen** nur mit festen Codes `unbrauchbar`, `duplikat`, `ungenau`, `sonstiges` (kein Freitext, damit keine Inhalte im Klartext landen).
- Der Server entschlüsselt nie; Autor, Reviewer, Publisher, Admin und Agent erhalten 403.
- Tests: `tests/Unit/ReviewTasksTest.php`, `tests/e2e/agent-contract.mjs`.
- Admin-Dashboard (`/admin/agenten`) zeigt Anzahl offener Aufgaben und warnt, wenn die älteste länger als 3 Tage offen ist (nur Zahlen, keine Inhalte).
- Benachrichtigung: Redakteure sehen im Arbeitsbereich einen Hinweis (`role=status`) mit Anzahl und Alterswarnung; bewusst keine E-Mail (keine Adressen und keine Inhalte bei Dritten, kein Dauerprozess).
- Zuweisung (Migration 008): Redakteure weisen sich Aufgaben selbst zu (atomar, nur eine Person gewinnt) und können sie zurückgeben. Eine Zuweisung gilt 48 Stunden exklusiv (nur der Zugewiesene darf übernehmen/verwerfen), danach darf jeder Redakteur. Gespeichert wird nur die oid, kein Name. Es gibt bewusst keine Zuweisung an Dritte, weil es kein Benutzerverzeichnis auf dem Host gibt.
- Offen: E-Mail/Push nur nach eigener Entscheidung.

## MCP-Client im Runner

- `runner/src/mcp-client.mjs`: minimaler MCP-Client (Streamable HTTP, JSON-RPC: `initialize`, `notifications/initialized`, `tools/call`; Antwort als JSON oder SSE). Ohne Zugangsdaten, nur https/443/öffentlicher Hostname, keine Weiterleitungen, Antwort ≤ 1 MB, nur Inhaltstyp `text`.
- Werkzeuge legt der Betreiber in der Anweisungsdatei fest (`@tool <server> <werkzeug> {json-args}`, höchstens 5). Das Modell wählt und ruft **nie** selbst Werkzeuge; es erhält keine Tool-Definitionen.
- Ein Aufruf erfolgt nur, wenn der Server in der Agentendefinition genannt ist **und** das Werkzeug in der vom Server gelieferten Freigabeliste steht (Deny by Default, Abbruch ohne Provider-Aufruf, nicht wiederholbar).
- Ergebnisse gehen wie Quellen als abgegrenzte, unvertrauenswürdige Daten (`<<<QUELLE n: mcp:server/werkzeug>>>`) an das Modell.
- Offen: Authentifizierung gegenüber MCP-Servern (Registry kennt bewusst keine Zugangsdaten), DNS-Rebinding-Schutz durch Pinning der aufgelösten IP, modellgesteuerte Tool-Schleifen (würden eine eigene ADR brauchen).
- Tests: `runner/test/mcp-client.test.mjs` (gegen simulierte Server; kein echter MCP-Server getestet).

### E-Mail-Benachrichtigung für Prüfaufgaben

- Optional und standardmäßig aus. Aktiv nur, wenn `NOTIFY_MAIL_TO` (Teampostfach, bis zu 5 Adressen), `NOTIFY_MAIL_FROM` und eine `https`-`APP_URL` in der Serverkonfiguration stehen. Es werden **keine Personenadressen in der Datenbank** gespeichert; die Empfänger sind Konfiguration außerhalb des Webroots.
- Inhalt: nur Anzahl und Link zu `/workspace/agenten`, nie Titel, Agentennamen, Kennungen oder Inhalte. Das E-Mail-System sieht damit keine privaten Daten.
- Auslöser: nach gespeichertem Agenten-Ergebnis (best effort, Fehler beeinflussen die API-Antwort nie) und per `tools/notify-tasks.php` (Cron oder von Hand) für nachzuholende neue und überfällige Aufgaben (ab 3 Tagen). Jede Aufgabe löst je Art höchstens eine Nachricht aus (`notification_log`, Migration 010); bei Versandfehler wird später erneut versucht.
- Versand über PHP `mail()` mit Schutz gegen Header-Injektion (Adressen, Absender und Betreff werden strikt geprüft). Das Mail-Transportverfahren ist austauschbar (`Mailer`); SMTP mit Zugangsdaten ist nicht umgesetzt.
- Nicht getestet: echter Versand über STRATO (Zustellbarkeit, SPF/DKIM, Spam-Verhalten). In Tests wird nur ein Fake-Versand verwendet; es wurde keine echte E-Mail gesendet. Die Einrichtung des Absenders und der Teamadresse und der erste echte Test brauchen deine ausdrückliche Freigabe.

### Versandwege: SMTP und Office 365 (Graph)

`NOTIFY_MAIL_TRANSPORT` wählt den Weg; es gibt keinen stillen Rückfall (fehlt etwas, ist der Versand aus).

| Wert | Weg | Anmeldung |
|---|---|---|
| `php` | PHP `mail()` (Standard) | keine |
| `graph` | Microsoft Graph `POST /users/{Absender}/sendMail` | App-Token (Client Credentials), Zertifikat, Berechtigung `Mail.Send` (Application) |
| `smtp` + `SMTP_AUTH=xoauth2` | SMTP an `smtp.office365.com:587`, STARTTLS, `AUTH XOAUTH2` | App-Token für `https://outlook.office365.com/.default`, Zertifikat |
| `smtp` + `SMTP_AUTH=plain` | beliebiger SMTP-Server, STARTTLS, `AUTH PLAIN` | Benutzer/Passwort nur in `config/.env.local` |

Sicherheitsentscheidungen:
- **Zertifikat statt Secret**, eigene Entra-App-Registrierung nur für den Versand (`MAIL_CLIENT_ID`, `MAIL_CERT_PATH`, `MAIL_KEY_PATH`), getrennt von der Anmelde-App. Token nur im Prozessspeicher.
- SMTP: **STARTTLS ist Pflicht**; Geheimnisse (Token/Passwort) werden erst nach erfolgreichem TLS abgefragt und gesendet. Zertifikat und Hostname werden immer geprüft (kein `allow_self_signed`), nur Hostnamen (keine IPs/localhost), feste Zeitlimits. Fehlermeldungen und Logs enthalten nie Token oder Passwort.
- „Impersonation“ heißt hier: die App sendet **im Namen eines Postfachs** (typisch ein freigegebenes Postfach) mit Anwendungsberechtigung, nicht im Namen von Personen. Die Exchange-Web-Services-Impersonation wird nicht verwendet (EWS in Exchange Online ist abgekündigt).
- **Pflicht für `graph`:** `Mail.Send` (Application) gilt tenantweit. Sie MUSS per Exchange Application Access Policy (`New-ApplicationAccessPolicy -AccessRight RestrictAccess`) auf genau das Absenderpostfach beschränkt werden und mit `Test-ApplicationAccessPolicy` geprüft werden. Sonst könnte die App als beliebiges Postfach senden.
- Für `smtp` + `xoauth2` (nach Microsoft-Dokumentation, nicht gegen einen echten Tenant geprüft): Berechtigung `SMTP.SendAsApp` (Office 365 Exchange Online, Application) mit Admin-Zustimmung, Dienstprinzipal in Exchange registrieren (`New-ServicePrincipal`), `Add-MailboxPermission` (FullAccess) auf das Absenderpostfach, SMTP-AUTH für dieses Postfach erlauben. Die Basisauthentifizierung (Passwort) für SMTP AUTH wird von Microsoft abgeschafft; `plain` ist für Office 365 nicht zu empfehlen.
- Nachrichten bleiben ohne Inhalte (siehe oben); Graph speichert nichts im Ordner „Gesendet“.
- Tests: `tests/Unit/MailTransportTest.php` mit skriptgesteuertem SMTP-Server und Fake-HTTP (Zertifikats-Assertion, STARTTLS vor Anmeldung, kein Geheimnis ohne TLS, Header-Injektion, Graph-Aufruf). **Nicht getestet:** echte Verbindung zu Office 365 oder Graph, Zustellbarkeit, die Exchange-Einrichtung. Dafür sind ein Tenant, Berechtigungen und deine ausdrückliche Freigabe nötig.

## Fortschreibung: Entra-GitHub-Runner entfernt

Der zeitgesteuerte GitHub-Runner (`.github/workflows/agent-runner.yml`) samt `tools/pool-env*.ps1`, `tools/setup-github-identity.ps1` und `config/pool.env.example` ist entfallen (Entscheidung des Auftraggebers). Aufträge verarbeitet der Docker-Agent (`agent/`) über BlogSite Connect; das Paket `runner/` bleibt als Bibliothek für Adapter und Job-Ablauf. Die dafür eingerichtete Entra-Anwendung, das Federated Credential und die GitHub-Variablen (`AZURE_*`, `BLOGSITE_API_*`) können vom Betreiber entfernt werden; das ist eine Aktion außerhalb des Repositorys.

## Fortschreibung (autonome Agenten, Dezember 2026)

Kein Scheduler, kein Cron und keine Maschinenidentität (Entra, GitHub-Runner) mehr für Agenten. STRATO nimmt nur signierte Push-Anfragen entgegen (ADR-CONNECT-009); kein Dauerprozess nötig. Die Einstellung `AGENT_API_AUDIENCE` und die Berechtigungen `agent.tick|claim|result` sind entfernt. Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).
