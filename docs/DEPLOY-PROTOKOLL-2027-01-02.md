# Deploy-Protokoll Produktion: Stand `main` 0444dec (2027-01-02)

Ergänzt `docs/DEPLOY-PROTOKOLL-2027-01-01.md`. Enthalten gegenüber dem Stand vom 2027-01-01: Reenrichment nach Aktivierung (ADR-CATALOG-033, Migration 081), PDF-Textqualität (ADR-CATALOG-034, Migration 082), Agent-Version 0.2.10 (nur Quellstand, siehe unten), Korrekturen „Warnung akzeptieren“ (PR 108) und Strukturdaten-Discovery (PR 106/107).

## Durchgeführt
| Lauf | Stand | Ergebnis |
|---|---|---|
| `deploy-strato` 53226704289 (`dry_run=true`, `agent_packages=false`) | `main` 0444dec | `build` erfolgreich (1105 Tests ohne Datenbank, 508 übersprungen; 931 Dateien, Geheimnis-Scan ohne Funde), `deploy` und `agent-msi` übersprungen. |
| `deploy-strato` 53227007960 (`dry_run=false`, `agent_packages=false`) | `main` 0444dec | `build` und `deploy` erfolgreich; Übertragung ohne `config/` und ohne Löschen auf dem Server. |

Ausgelöst auf ausdrückliche Anweisung des Betreibers. Die Freigabe in der GitHub-Umgebung `strato-production` und die Datenbanksicherung (Phase A) wurden vom Betreiber verantwortet und **von uns nicht geprüft**.

## Von außen geprüft (nur lesende Abrufe auf https://brors.org)
- Startseite dreimal hintereinander HTTP 200, kein 503.
- `tools/check-webroot.sh`: bestanden (interne Pfade 403, kein `X-Powered-By`).
- `/tools/migrate.php` und `/config/.env` 403, `/VERSION.txt` 404; Admin-Bereiche ohne Anmeldung 302.
- OpenAPI `/api/public/openapi.json`: Version 1.2.0, 12 Pfade. `/mcp/public` antwortet auf GET mit 405 (erwartbar).

## Nicht geprüft
- Migrationen 081 und 082 (laufen beim ersten Seitenaufruf): Einträge in `schema_migrations` und Server-Log ohne `BlogSite migrate:` brauchen Anmeldung bzw. Serverzugang.
- Admin-Oberfläche: Spalte „Textqualität“ (Wissensbestand), Block „Reenrichment-Stand“ (Catalog, Reiter Anreicherung), neue MCP-Werkzeuge `enrichment_plan_read` und `enrichment_run_propose`.
- Reenrichment-Lauf und PDF-Extraktion gegen das echte GMM-Reglement 2027: auch in DEV nicht belegt (Lauf-Werte standen bei Erstellung dieses Protokolls aus).

## Agent
Der Produktiv-Agent wurde **nicht** ausgeliefert. Quellstand 0.2.10 liegt in `main` (PR 110); ein lokales Image `blogsite-agent:dev-0444dec` wurde gebaut und auf sauberen Start geprüft (nicht veröffentlicht, kein Tag, kein `release-docker`). Ohne Agent 0.2.10 arbeitet der alte PDF-Adapter weiter; der Server ist abwärtskompatibel (neue Spalten bleiben leer = unbekannt).

## Rückweg
Fehler nach dem Deploy: vorherigen Stand über denselben Workflow erneut deployen (Migrationen 081/082 sind additiv, die Spalten bleiben ungenutzt). Migration fehlgeschlagen oder unklar: nicht wiederholen, aus der Sicherung (Phase A) zurückspielen.

## Nachtrag: Agent-Pakete 0.2.11 ausgeliefert (2027-01-02)
Der Abschnitt „Agent“ oben beschreibt den Stand beim ersten Deploy und ist für die Download-Pakete überholt. Ausgelöst auf ausdrückliche Anweisung des Betreibers.

| Lauf | Stand | Ergebnis |
|---|---|---|
| `deploy-strato` 53232509364 (`dry_run=true`, `agent_packages=true`) | `main` 45634c8 | `agent-msi` und `build` erfolgreich, `deploy` übersprungen. Pakete 0.2.11 gebaut, Prüfsummen im Lauf „OK“, Inhalt des Artefakts lesend geprüft (Version 0.2.11, keine `.pem`/`.key`/`.env`). |
| `deploy-strato` 53232898117 (`dry_run=false`, `agent_packages=true`) | `main` 45634c8 | `agent-msi`, `build` und `deploy` erfolgreich. Freigabe in `strato-production` vom Betreiber erteilt, von uns nicht geprüft. |

Online unter `https://brors.org/downloads/agent/` (nur lesend geprüft, beide Dateien heruntergeladen und gegen die veröffentlichten `.sha256` geprüft, „OK“):

| Paket | Größe (Byte) | SHA-256 |
|---|---|---|
| `blogsite-agent-0.2.11-x64.msi` | 29803476 | `f55cc3aa2fe8e156b8224384963ce2d3754bed4f23792fb156df96f31ebed3a3` |
| `blogsite-agent_0.2.11_amd64.deb` | 30632232 | `1559c2e4c39dcaf0688cd7b1d8ab410d383e0640a52edf56b2ab93b46a95ab07` |

Antworten: beide 200, `Content-Disposition: attachment`, `nosniff`; Verzeichnis `/downloads/agent/` 404. Seite: Startseite 200, Admin 302, `/tools/migrate.php` und `/config/.env` 403, `tools/check-webroot.sh` bestanden. Maßgeblich sind die Prüfsummen der online liegenden Dateien; Trockenlauf und lokale Builds (msi `19956a31…`, deb `2711a363…`) haben wegen neuer Builds andere Werte.

Das Docker-Image ist getrennt veröffentlicht: `ghcr.io/joergbrors/blogsite-agent:0.2.11@sha256:3b6f1371e9163bf770407ef40e39cea0ad820d7660e5a0d96e30d49d8128fe67` (Digest, Provenance, cosign und Start geprüft).

**Nicht geprüft:** Installation und Start der Pakete (Windows und Debian), Update über eine bestehende Installation, Migrationen 081/082 und neue Admin-Funktionen auf Produktion, ob die Support-Seite „Agent installieren“ auf 0.2.11 verweist, Umstellung des Produktiv-Agents und der Runtime „Testdocker“. Die Pakete sind nicht signiert (SmartScreen warnt).

**Rückweg:** Vorherigen Stand über denselben Workflow erneut deployen; die Pakete in `public/downloads/agent/` werden dabei nicht gelöscht (nie remote löschen), ältere Versionen bleiben erreichbar.
