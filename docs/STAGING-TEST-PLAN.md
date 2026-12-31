# Cloud-/Staging-Testplan (Vorbereitung)

**Stand:** vorbereitet, **nicht ausgeführt**. Ein Cloud-/Staging-Lauf ist `BLOCKED`, solange kein isoliertes Staging mit ausdrücklicher Freigabe des Betreibers existiert. Es gibt kein Ergebnis „bestanden“ für Cloud-Tests; lokale Tests (Replay, Unit, Docker-Nachbau) ersetzen sie nicht.

## Grundsätze (verbindlich, AGENTS.md)
- Keine Produktion berühren: keine produktiven Catalogs ändern, keine produktiven Agenten koppeln, keine Massenabrufe, kein automatisches Veröffentlichen, kein Deployment.
- Kein bezahltes Provisionieren (Hosting, Azure, Datenbanken) ohne ausdrückliche Freigabe; keine kostenpflichtigen LLM-Läufe (nur `mock` oder `record`).
- Keine Zugangsdaten im Repository, in Berichten oder Logs. Staging bekommt eigene Zugangsdaten, nie Produktionsschlüssel.
- Keine Behauptung einer erfolgreichen Live-Integration ohne tatsächlichen Lauf.

## Bereitschaftsprüfung (implementiert)
`node tools/capabilities/staging-readiness.mjs` → `artifacts/capability-coverage/staging-readiness.{json,md}` (nur lesend, kein Netz, gibt nie Werte von Zugangsdaten aus). Test der Logik: `agent/test/staging-readiness.test.mjs`.

| ID | Voraussetzung | Konfiguration |
|---|---|---|
| S1 | Staging-Ziel, https, ohne Zugangsdaten in der Adresse | `STAGING_BASE_URL` |
| S2 | Ziel ist nicht die Produktion (Host-Vergleich mit lokaler Konfiguration) | – |
| S3 | Eigene Datenbank, als Staging/Test erkennbar | `STAGING_DB_NAME` (`test_…` oder `…staging…`) |
| S4 | Eigener Agent-Datenordner ≠ Standardordner | `STAGING_AGENT_DATA` |
| S5 | Staging-eigene Agent-Kopplung (nur Vorhandensein geprüft) | `STAGING_AGENT_PAIRING` |
| S6 | LLM nur Mock/Aufzeichnung | `STAGING_LLM_MODE=mock\|record` |
| S7 | Keine Anbieter-Schlüssel in der Testumgebung | `ANTHROPIC_/OPENAI_/GOOGLE_/AZURE_AI_API_KEY` ungesetzt |
| S8 | Kein Veröffentlichen/Deployen freigegeben | `STAGING_ALLOW_PUBLISH/DEPLOY` ungesetzt |
| S9 | Ausdrückliche Betreiberfreigabe | `STAGING_APPROVAL=<Kennung>` |
| S10 | Docker für den lokalen Webspace-Nachbau (nur Hinweis) | `docker\README.md` |

## Geplante Staging-Fälle (nicht implementiert → bleiben BLOCKED)
Jeder Fall wäre ein Lauf gegen das isolierte Staging; hier ist nur festgehalten, **was** geprüft werden soll.

| Fall | Inhalt | Voraussetzung | Status |
|---|---|---|---|
| C1 | Server-Erreichbarkeit, TLS, Sicherheitsheader, `/health` | S1–S3 | BLOCKED |
| C2 | Migrationen auf leerer und auf kopierter Staging-Datenbank (Idempotenz, Rollback additiv) | S3 | BLOCKED |
| C3 | Agent-Kopplung (Staging-Zertifikat), Catalog-Abruf mit lokalem Testserver als Quelle | S4, S5 | BLOCKED |
| C4 | Enrichment-Ende-zu-Ende über echte HTTP-Schnittstelle (statt Brücke) | C3 | BLOCKED |
| C5 | MCP über HTTP + OAuth (initialize, tools/list, tools/call) | S1, S9 | BLOCKED |
| C6 | LLM-Anfragekörper mit Aufzeichnungs-Endpunkt (kein Anbieter) | S6, S7 | BLOCKED |
| C7 | Verhalten hinter dem STRATO-Proxy (Header, Weiterleitungen, Limits, kein Dauerprozess) | echtes Staging beim Hoster | BLOCKED |

Ein Fall wird erst dann umgesetzt, wenn die Bereitschaft `READY` meldet **und** der Betreiber den konkreten Lauf freigibt. Lokal vorhandene Näherung: Docker-Webspace-Nachbau (`docker/README.md`) und `tests/e2e/*` – das sind lokale Läufe, keine Cloud-Tests.
