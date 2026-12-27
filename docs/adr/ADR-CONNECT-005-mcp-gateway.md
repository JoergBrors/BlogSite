# ADR-CONNECT-005 – MCP Gateway
Status: angenommen (Freigabe durch den Auftraggeber 2026-12-19) · Datum: 2026-12-19 · Umsetzung: teilweise (Phase 5, Agent-Seite; Details in docs/CONNECT-PLAN.md)

## Entscheidung
1. Der Agent ist **Gateway**: lokale MCP-Server (stdio oder Streamable HTTP) werden nur vom Agenten erreicht und müssen nicht öffentlich sein; BlogSite erreicht sie nie direkt, sondern über Aufträge, die der Agent abholt.
2. **Freigabe pro Tool**: Erkennung (`tools/list`) legt Tools als „entdeckt, gesperrt“ an. Aktiv wird ein Tool nur durch ausdrückliche Admin-Freigabe mit Scope, Quellenfreigabe, Zeitlimit, Größenlimit und Aufrufbudget. Die Registrierung schaltet **nichts** automatisch frei.
3. **Schutz**: Tool-Ergebnisse sind untrusted Daten, nie Anweisungen (Prompt-Injection: kein Weiterreichen von Tool-Text als System-Prompt, Ausgaben begrenzt und markiert); SSRF-Schutz durch Erlaubnisliste von Hosts, Blockieren privater/Link-Local-/Metadaten-Adressen nach DNS-Auflösung und bei Umleitungen; Audit aller Aufrufe (Tool, Argument-Hash, Dauer, Größe, Ergebnis), keine privaten Inhalte im Log.
4. Ergebnisse sind **Entwürfe/Rohdaten**, nie Veröffentlichungen ([ADR-AGENT-001](ADR-AGENT-001-declarative-agents.md)).

Verwandt: [ADR-INFRA-006](ADR-INFRA-006-agent-pool.md), [ADR-CONNECT-004](ADR-CONNECT-004-docker-integration.md).

## Fortschreibung (Konsolidierung §5)

- **Job-Anbindung:** `runOnce` reicht dem Adapter optional `tools` (die Brücke zum lokalen Gateway). `@tool`-Zeilen der Anweisungsdatei werden nur ausgeführt, wenn (1) die Agentendefinition den MCP-Server nennt, (2) der Server das Werkzeug in seiner Freigabeliste führt und (3) das Werkzeug lokal im Gateway freigegeben ist (Limits, Budget, Audit ohne Inhalte). Ergebnisse gehen als abgegrenzte, ausdrücklich unvertrauenswürdige Quelle ans Modell; das Modell wählt nie selbst Werkzeuge.
- **DNS-Rebinding:** Ohne eingespeiste fetch-Funktion verbindet `safeFetch` an genau die zuvor geprüfte IP (`pinnedFetch`, Lookup-Pinning); jeder Umleitungsschritt wird neu geprüft.
- **Lokal freigegebene Dienste:** Nur über `localAllow` in der lokalen `mcp.json` (exakt `host:port`, z. B. `host.docker.internal:8080`). Nur diese Einträge dürfen private/Loopback-Ziele und `http` nutzen; die Liste kommt nie vom Server. Alle anderen Ziele bleiben HTTPS, Allowlist und öffentliche Adressen.
- **Tests:** `agent/test/gateway.test.mjs` (Pinning gegen echten lokalen Server, Port-Exaktheit, Filter), `runner/test/adapters.test.mjs` (Brücke, Server-Freigabe).
- **Nicht getestet:** Lauf gegen einen echten externen MCP-Server und im Container (`host.docker.internal`).

## Fortschreibung (Konsolidierung §6): Agenten-Editor und Crawler

- Die lokale Agent-Oberfläche hat den Abschnitt „Agenten“: Formular für Name, Aufgabe, Anweisungen, Anbieter (OpenAI, Anthropic, Google, Azure AI Foundry), Quellen, **nur lokal freigegebene Tools**, Intervall, Kosten- und Laufzeitlimit. Prüfung durch `validateDefinition` (Review ist Pflicht, kein Veröffentlichen, keine privaten Inhalte an Anbieter), Speicherung in `definitions.json` (0600), alle Aktionen mit Sitzung und CSRF.
- Profil `crawler`: ruft nur die in der Definition genannten https-Hosts ab (keine Wildcards, öffentliche Adressen, DNS-Pinning, Größen- und Anzahlgrenze); Ergebnisse sind untrusted. Die Oberfläche bietet „Quellen prüfen“ ohne Inhalte anzuzeigen.
- Nicht umgesetzt: automatische Ausführung der lokalen Definitionen nach Zeitplan (Aufträge kommen weiter vom Server über die Job-Warteschlange).

## Fortschreibung (autonome Agenten, Dezember 2026)

Die MCP-Freigabe liegt unverändert lokal im Agenten. Die zentrale MCP-Registry in BlogSite prüft keine Agentendefinitionen mehr, weil es keine zentralen Definitionen gibt; sie bleibt eine Verwaltungsliste. In der Oberfläche getrennt in „MCP-Server“ und „MCP-Tools“. Siehe [ADR-AGENT-003](ADR-AGENT-003-autonomous-agents.md).

**Fortschreibung (Control Plane):** MCP-Server und Tool-Zuweisungen können zentral gewünscht werden; die Freigabe und Durchsetzung bleibt lokal (ADR-PLATFORM-009). Siehe [ADR-PLATFORM-001](ADR-PLATFORM-001-control-plane.md).

## Ergänzung: MCP-Quellen-Seite (Status und Freigabe)
Die Seite „MCP-Quellen“ führt in einem Ablauf: Name und Adresse eintragen → Agent prüft → je Server ein Status (wartet auf Agent · erreichbar mit Werkzeugen · wartet auf Anmeldung am Agent · angemeldet · Fehler · freigegeben/deaktiviert). Werkzeuge werden direkt aus der Prüfung angekreuzt und freigegeben (Standard: nichts ausgewählt). Verlangt der Server eine Anmeldung, bleibt sie ausschließlich beim Agent (OAuth/Schlüssel lokal); die Seite stößt dann alle 30 Sekunden (höchstens 10 Minuten) eine schreibgeschützte Abfrage der lokalen Server an und listet die Werkzeuge, sobald der Agent sie meldet. Es werden weiterhin keine Zugangsdaten gespeichert. Test: `tests/Unit/McpSourcesPageTest.php`.
