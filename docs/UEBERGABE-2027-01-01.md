# Übergabe: Stand `main` bd1a81a (2027-01-01)

Nichts ist deployt, getaggt oder aktiviert. Alle Änderungen liegen auf `main`; die CI ist grün. Produktion ist nicht berührt worden.

## Erledigt (auf `main`)
- **OAuth und MCP-Cockpit:** Scope-Aushandlung, Zustimmungsseite, Einrichtungsassistent, Sammelwiderruf und Bereinigung je Client.
- **Admin-Oberfläche:** Toast-Meldungen in allen Admin-Bereichen über das Partial `_flash`.
- **Catalog Engineering (ACE-01..08):** getrennte Telemetrie, atomarer Abschluss, Quality Report mit Findings, Readiness, Migration 069 (`eng_runs.input` MEDIUMTEXT; auf der Dev-DB angewendet).
- **Verlustfreier Artikelabruf (ADR-PUBLIC-013):** `ArticleContentService`, sechs Lese-Werkzeuge im Public MCP und im geschützten MCP, REST-Endpunkte, OpenAPI 1.2.0, Revisionsschutz (`expectedVersion`, `expectedContentHash`, `idempotencyKey`, Prüfung bei der Freigabe). Abnahmebericht: `docs/PUBLIC-CONTENT-ACCEPTANCE.md`.
- **Findings:** F-01, F-13, F-16 behoben, F-12 akzeptiert. Für F-02 gibt es das Quellenfeld `maxRecords` (1–500).
- **Testmatrix:** `docs/CAPABILITY-MATRIX.md` für `main` eeb39c8: 112 Capabilities, 98 PASS, 14 BLOCKED, Gesamturteil BEDINGT.
- **Deploy-Unterlagen:** `docs/DEPLOY-CHECKLISTE-2027-01-01.md`, `docs/DEPLOY-PROTOKOLL-2027-01-01.md` (mit Trockenlauf-Belegen), `docs/DEPLOY-PHASE-A-ABHAKLISTE.md`. Trockenläufe von `deploy-strato` erfolgreich, zuletzt Lauf 53156626220 für `60a60d8`; Agent-Pakete 0.2.7 (Lauf 53153088741) gebaut und per SHA-256 geprüft.

## Offen – braucht deine Entscheidung oder Freigabe
1. **Produktiv-Deploy:** Phase A (Sicherung, Ausgangsstand) auf dem Webspace, dann `deploy-strato` mit `dry_run=false` und Freigabe in `strato-production`. Migrationen laufen danach automatisch beim ersten Seitenaufruf (`App::autoMigrate`), Fehler werden nur geloggt. Vor dem echten Lauf einen frischen Trockenlauf.
2. **Agent-Release:** Tag, `release-docker` (Freigabe `RELEASE`), Pakete über `deploy-strato` mit `agent_packages=true`. Der letzte Tag ist `agent-v0.2.6`. `maxRecords` wirkt erst mit einem neuen Agent; die geprüften Pakete 0.2.7 enthalten es nicht. Server zuerst, Agent danach.
3. **F-02 (Produktiv):** Quelle `nvd-keycloak-discovery` (Catalog `blogsite.security-radar`): `resultsPerPage=500` und `maxRecords: 500` per Engineering-Entwurf im Cockpit. Antwortgröße bei 451 Treffern und NVD-Rate-Limit vorher prüfen (nicht gemessen).
4. **F-14 (Produktiv):** `maxBytes` je betroffener `article_url`-Regel auf höchstens 1 000 000 (Schema-Obergrenze). Betroffene Regeln über die Anreicherungsstatistik im Cockpit ermitteln.
5. **Livetests:** ChatGPT, Claude, Entra und die Dev-Cloud-Abnahme des Artikelabrufs (BLOCKED, kein Zugang); Production Replay (5 Prüfungen) und Cloud/Staging bleiben BLOCKED.
6. **Bewusst nicht umgesetzt:** `article_get_delta` und öffentliche Versionshistorie, abschnittsbezogene Änderungsvorschläge, Vorberechnung von Hashes bei der Veröffentlichung, atomare Versionsprüfung in einer Transaktion.

## Bekannte Grenzen
- Restore ist noch nicht auf einem anderen Host geübt (SEC-T22); er braucht eine leere Datenbank.
- Ob der STRATO-Tarif Shell-Zugang mit PHP-CLI bietet, ist nicht bekannt.
- Ältere Browser-E2E-Tests gegen den Dev-Server (Port 8765) wurden nicht ausgeführt (anreicherung-page, catalog-enrich, cockpit-reset, kostenmatrix, ui-scroll, i18n).
- Die Datei `tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json` ist lokal und bewusst nicht im Repository.

## Betriebshinweise aus der Arbeit
- Eigene E2E-Ports: 8768 (mcp-engineering), 8769 (freigaben-page), 8770 (mcp-scope-ui), 8771 (ace-apple), 8772 (article-content). Der Dev-Server auf 8765 gehört dir; die Testskripte starten eigene PHP-Server und räumen sie auf.
- Die Dev-Runtime „Testdocker“ (Verbindung 3994) nicht mit Testbefehlen belasten.
- Capability-Werkzeuge brauchen `PHP_INI`; Ergebnisse gelten nur für den Commit, an den sie gebunden sind.
