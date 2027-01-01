# Deploy-Protokoll Produktion: Stand `main` 20d4094

Die Phasen unten sind der ursprüngliche Plan; die tatsächliche Ausführung steht im Abschnitt „Durchgeführt“. Ergänzt `docs/DEPLOY-CHECKLISTE-2027-01-01.md` und `docs/DEPLOY-PHASE-A-ABHAKLISTE.md`. Jede Phase wird einzeln freigegeben. Belege aus den Trockenläufen (`deploy-strato`, `dry_run=true`): Lauf 53152866585 (ohne Agent-Pakete) und 53153088741 (mit Agent-Paketen), beide Stand `20d4094`, Paket-Prüfsumme OK, keine `.env`/Schlüssel/`router.php` im Paket.

**Neuester Beleg (2027-01-01):** Trockenlauf Lauf 53156626220 für `main` 60a60d8 (Commit 60a60d8aee45f123b99531036ee64195947c1882): `build` erfolgreich, `deploy` und `agent-msi` übersprungen; Paket trägt genau diesen Commit, Prüfsumme OK, keine `.env`/Schlüssel/`router.php`/`installed.lock`/`deploy.lock` in der Dateiliste. Enthält zusätzlich das Quellenfeld `maxRecords` (wirksam erst mit einem neuen Agent).

**Früherer Beleg (2027-01-01):** Trockenlauf Lauf 53154346067 für `main` 8327410 (Commit 8327410457cc3afcb9f78db24569d18084854003): `build` erfolgreich, `deploy` und `agent-msi` übersprungen; Paket trägt genau diesen Commit, Prüfsumme OK, keine `.env`/Schlüssel/`router.php`/`installed.lock`/`deploy.lock` in der Dateiliste. Vor dem echten Lauf für den dann aktuellen Stand erneut trocken laufen lassen; die Agent-Pakete stammen aus Lauf 53153088741 und werden bei einem Agent-Release neu gebaut und verglichen.

## Durchgeführt (2027-01-01)
Phase A meldete der Betreiber als erledigt (Sicherung, Ausgangsstand; nicht von uns geprüft). Beide Läufe wurden vom Betreiber in `strato-production` freigegeben.

| Lauf | Stand | Ergebnis |
|---|---|---|
| `deploy-strato` 53157607970 (`dry_run=false`, `agent_packages=false`) | `main` 27e858d | `build` und `deploy` erfolgreich. Direkt danach einmal HTTP 503 (Deploy-Sperre bzw. Migration), wenige Sekunden später dauerhaft 200. |
| `deploy-strato` 53159559977 (`dry_run=false`, `agent_packages=false`) | `main` 589db73 | `build` und `deploy` erfolgreich, Seite durchgehend 200. Enthält die Korrektur für Umlaut-Abschnittskennungen (PR 86), keine neue Migration. |

**Von außen geprüft (nur lesende GET-Anfragen auf https://brors.org):**
- `tools/check-webroot.sh`: bestanden (interne Pfade 403, `www` leitet dauerhaft um, kein `X-Powered-By`).
- OpenAPI `/api/public/openapi.json`: Version 1.2.0 mit den sechs neuen Pfaden.
- Artikelabruf am Beispiel `recherche/security-check` (Version 6): `version` mit Hashes und ETag, bedingter Abruf → 304, `content` in 7 Seiten rekonstruiert exakt 33 316 Zeichen / 34 095 Bytes und der SHA-256 entspricht `markdownHash` und `contentHash`, `outline` mit 16 Abschnitten.
- Fehlerfälle: unbekannter Artikel 404, manipulierter Cursor 400, unbekannter oder ungültiger Abschnitt 404.
- Public MCP (`PUBLIC_MCP=1` ist aktiv): enthält die sechs `article_get_*`-Werkzeuge, keine Schreib-, Revisions- oder Veröffentlichungswerkzeuge; Version und Hash stimmen mit REST überein.
- **Gefundener Fehler und Korrektur:** Nach dem ersten Lauf waren 3 von 16 Abschnitten per REST nicht abrufbar (Kennungen mit Umlauten, 404; der Public MCP war nicht betroffen). Behoben in PR 86, ausgeliefert mit dem zweiten Lauf. Danach liefern alle 16 Abschnitte HTTP 200 und jeder `sectionHash` stimmt mit der Outline und dem SHA-256 des Inhalts überein.

**Nicht geprüft (braucht Anmeldung oder Serverzugang):** alle 69 Einträge in `schema_migrations` und das Server-Log ohne `BlogSite migrate:`, `VERSION.txt` auf dem Server, Admin-Oberfläche (MCP-Plattform, Einrichtungsassistent, Toast-Meldungen, Abhängigkeitshinweis), Revisionsschutz (`version_conflict`) am geschützten MCP, Engineering-Cockpit. Agent-Release (Phase D) und F-02/F-14 in Produktion sind nicht ausgeführt.

## Phase A: Vor dem Start (Betreiber, auf dem Webspace)
1. Datenbank sichern (`tools/backup.php`) und Lesbarkeit der Sicherung prüfen – Pflicht, weil Migrationen beim ersten Seitenaufruf automatisch laufen.
2. Ausgangsstand notieren: Anzahl `schema_migrations`, angewendete Agent-Version je Runtime (Cockpit), aktuelle `VERSION.txt`.
3. `config/.env`: `APP_SECRET` gesetzt (≥ 32 Zeichen). Bewusst entscheiden, ob `PUBLIC_MCP=1` und `PUBLIC_MCP_TOOLS` die öffentlichen Lesewerkzeuge freischalten.
4. Ruhiges Zeitfenster wählen (während der Übertragung antwortet die App mit 503).

## Phase B: Deploy
1. Workflow `deploy-strato`: `confirm=DEPLOY`, `dry_run=false`, `agent_packages=false` (Agent-Release ist Phase D).
2. Freigabe in der Umgebung `strato-production`; erst danach wird übertragen.
3. Ablauf des Workflows: Prüfsumme prüfen, `config/deploy.lock` setzen (503), ohne `config/` und ohne Löschen übertragen, Sperre entfernen. Bei Abbruch bleibt die Sperre (gemischter Stand) und verfällt nach 45 Minuten – erst das Log lesen, nicht blind neu starten.

## Phase C: Direkt danach prüfen
1. Eine normale Seite aufrufen (löst die Migrationen aus); `schema_migrations` hat 69 Einträge (064–069 eingeschlossen); Server-Log enthält kein `BlogSite migrate:`.
2. `VERSION.txt` nennt `20d4094`.
3. `bash tools/check-webroot.sh` (nur lesend).
4. Admin: MCP-Plattform (Tabs, Einrichtungsassistent, Zustimmungsseite), Toast-Meldungen (Desktop/Mobil), Abhängigkeitshinweis beim Aktivieren eines Catalogs.
5. Artikelabruf: `…/version`, `…/content` (Seiten und Gesamt-Hash), bedingter Abruf mit ETag (304), Entwurf → 404; bei `PUBLIC_MCP=1` zeigt `/mcp/public` nur die sechs Lesewerkzeuge.
6. Revisionsschutz: falscher `expectedContentHash` → `version_conflict`.
7. Engineering: nichts aktivieren (nur im Cockpit durch den Betreiber).

## Phase D: Agent 0.2.7 (später, getrennt, erst nach sauberer Phase C)
1. Runtimes im Cockpit prüfen.
2. Tag `agent-v0.2.7`, `release-docker` (Freigabe `RELEASE`), `deploy-strato` mit `agent_packages=true`; jeder Schritt einzeln freigegeben.
3. Gebaute Pakete (Trockenlauf 53153088741), SHA-256 geprüft: `blogsite-agent-0.2.7-x64.msi` `29d0e874ad84bf6a3a091eb7cc599a634a2d27f935407daac4afd449b59cb39b`, `blogsite-agent_0.2.7_amd64.deb` `e0d0c79863e599970fda02f885d19f8bbce60b645ba8b7b14b1963073865b8fb`. Nach dem echten Bau die Werte erneut vergleichen.
4. Nicht getestet: Windows-Update und `.deb`-Installation auf echten Systemen. Die Dev-Runtime „Testdocker“ nicht mit Testbefehlen belasten.

## Abbruch und Rückweg
- Workflow bricht ab: Log lesen; die Sperre verfällt nach 45 Minuten.
- Fehler nach dem Deploy: vorherigen Stand über denselben Workflow erneut deployen (Migrationen sind additiv, alte Spalten bleiben ungenutzt).
- Migration fehlgeschlagen oder unklar: nicht wiederholen, aus der Sicherung (Phase A) zurückspielen – besonders bei Abbruch mitten in einer DDL-Anweisung.

## Offen
Echte MCP-Clients (ChatGPT, Claude, Entra) und Dev-Cloud-Abnahme des Artikelabrufs nicht getestet; Last und HTTP-Kompression auf STRATO; F-02 und F-14 (Produktiv-Catalogs) gehören nicht zu diesem Deploy.
