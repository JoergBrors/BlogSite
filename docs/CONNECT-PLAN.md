# BlogSite Connect – Plan und Stand

Branch: `feature/blogsite-connect`. Auftrag: siehe ADR-CONNECT-001 ff. Alles hier ist **Entwurf**, bis die ADRs freigegeben sind.

## Bestandsanalyse (2026-12-19)
| Bereich | Bestand | Konsequenz |
|---|---|---|
| Maschinenzugang | Entra-JWT auf `/api/agent/*`, Job-API mit Lease/Fencing (Migration 005) | Connect-Signatur wird **zusätzliche** Authentifizierung am selben Endpunkt |
| Agent-Pool | `src/Pool`, Migration 011, `/admin/pool`, `agent-pool/` (Node) | Ablösung nach ADR-CONNECT-008, nicht löschen |
| Runner | `runner/` (Provider-Adapter, 23 Tests) | geht im Paket `agent/` auf |
| Author App | lokal, age, Passphrase-Vault, Paketübertragung | Connect-Pairing, getrennte Schlüssel |
| Release | `build-release.sh/.ps1`, `deploy-strato.yml` | Prüfsummen-Defekt behoben (siehe unten), Manifest folgt |
| Support/Legal | nicht vorhanden | neu |
| i18n | de/en öffentlich (ADR-I18N-001) | Support und Legal nutzen es |

## Sofort behoben
`deploy-strato.yml` ignorierte Prüfsummenfehler (`|| true`, `--ignore-missing`; die Prüfsummendatei enthielt zudem einen absoluten Pfad). Jetzt relativer Dateiname und `sha256sum --check --strict`; Manipulation bricht den Lauf ab (lokal nachgestellt).

## Phasen und Stand
| Phase | Inhalt | Stand |
|---|---|---|
| 1 | Analyse, ADRs, Migrationskonzept | **ADRs als Entwurf, Prüfsummen-Fix** |
| 2 | Connect-API, Pairing, RFC-9421-Prüfung, Widerruf, Rotation (Migration 013) | **umgesetzt** (siehe unten); nicht umgesetzt: Ablaufwarnungen 60/30/7 Tage, Verbindungstest-Knopf, Diagnoseansicht, Bearbeiten von Funktionen |
| 3 | Docker-Agent, lokale Oberfläche, Compose | **umgesetzt** (siehe unten) |
| 4 | GHCR-Release, Manifest, Signatur, SBOM | **umgesetzt, nicht auf GitHub gelaufen** (siehe unten) |
| 5 | MCP-Gateway, Declarative Agents, Job-Anbindung | teilweise (Agent-Seite umgesetzt, siehe unten) |
| 6 | Author-App-Integration, Static-Web-App, Bicep | teilweise (siehe unten) |
| 7 | Support, Downloads, Footer, Legal, Setup-Wizard | teilweise (siehe unten) |
| 8 | Sicherheitsprüfung, Integrations-/Migrationstests | teilweise (siehe unten) |

## Abnahmeszenarien (26)
Keines ist bisher erfüllt; Szenario 20 („bestehende Funktionen bleiben“) gilt für diesen Stand (PHPUnit 279 grün).

## Annahmen und offene Risiken
- STRATO: ECDSA/OpenSSL in PHP ist vorhanden (PHP 8.5 live); mTLS und Long-Polling-Dauer **nicht geprüft**.
- RFC 9421 hat in PHP keine verbreitete Bibliothek; geplant ist eine **kleine Prüfroutine über OpenSSL** (keine eigene Kryptografie, aber eigener Parser) mit Testvektoren aus dem RFC. Alternative: JWS/DPoP-ähnliches Verfahren. Das ist die wichtigste Entscheidung vor Phase 2.
- GHCR, Cosign, Azure, Docker-Builds: weder prüfbar noch freigegeben; es erfolgt nichts davon ohne ausdrückliche Freigabe.
- Rechtstexte werden nie erfunden (ADR-LEGAL-001).

## Phase 2 – Stand (2026-12-19)
Umgesetzt und getestet:
- Migration 013 (`connect_connections`, `connect_pairing`, `connect_certs`, `connect_nonces`), wird beim ersten Aufruf automatisch angewendet.
- `src/Connect/`: `HttpSignature` (RFC 9421 `ecdsa-p256-sha256` + Content-Digest RFC 9530), `Certificates` (nur EC P-256, ≤ 400 Tage), `ConnectService` (Pairing, Bestätigung, Deaktivieren, Widerruf, Erneuerung, Neukopplung), `ConnectVerifier` (Zeitfenster ±120 s, Nonce-Replay-Schutz, Status/Ablauf pro Anfrage, Rate Limit, Audit ohne Grund nach außen), `ConnectApi` (`/api/connect/pair|status|renew`).
- Dieselben `/api/agent/*`-Endpunkte akzeptieren jetzt auch Connect-Signaturen (Berechtigung nur über Scopes; keine Tick-/Veröffentlichungsrechte).
- Admin `/admin/verbindungen` (Rolle `agent.manage`, CSRF, Audit, Code nur einmal sichtbar); Pool im Menü als „veraltet“.
- Tests: `ConnectTest` (10), `tests/e2e/connect-http.php` (HTTP gegen Dev-Server), `tests/e2e/connect-admin.mjs`; PHPUnit gesamt 289 grün.

Nicht geprüft / offen: Verhalten auf STRATO (Header `Signature*` werden vom Hoster möglicherweise gefiltert – vor Phase 3 live testen), Long-Poll, mTLS. Die Pool-Konfigurationsabfrage (`agent.pool`) kennt Connect-Identitäten noch nicht (Phase 5).

## Phase 3 – Stand (2026-12-19)
Umgesetzt und getestet:
- `agent/`: Identität (P-256-Schlüssel und selbstsigniertes Zertifikat lokal, `@peculiar/x509`), RFC-9421-Signierung, Pairing, Statusprüfung, Zertifikatserneuerung mit Rückfall auf den alten Schlüssel, Speicher im Volume (Schlüssel 0600, Code nie gespeichert), lokale Oberfläche (Loopback, Host-Prüfung, Start-Token, CSRF, Origin, CSP), Profile `connect | worker | research | all-in-one`, geordnetes Beenden, Health-Check.
- Der Job-Client (`runner/createApi`) akzeptiert jetzt `sign` statt Bearer-Token: eine gemeinsame Implementierung für GitHub-Actions-Runner (Entra) und Docker-Agent (Connect). Runner-Tests weiter grün (23).
- `agent/Dockerfile` (Node 22 slim, Benutzer `node`, Multi-Stage, nur Produktionsabhängigkeiten), `.dockerignore`, `agent/docker-compose.yml` (127.0.0.1-Port, read-only, cap_drop ALL, no-new-privileges, Volume), Beispiele `agent/compose/`.
- Tests: `agent` 6 Node-Tests; `tests/e2e/agent-interop.mjs` (Node-Agent gegen den PHP-Dev-Server: Pairing, Status, Job abholen, Erneuerung, Widerruf – alle grün); Container lokal gebaut, gestartet, healthy, Benutzer `node`, Wurzel read-only, Volume überlebt `down`/`up`, Oberfläche ohne Token 401, falscher Host 421.

Nicht umgesetzt oder nicht geprüft:
- Profile `mcp` und `crawler` (Phase 5), MCP-Konfiguration in der Oberfläche, grafischer Agenten-Editor (Phase 5).
- **Pairing aus dem Container gegen einen Server**: nicht getestet (Dev-Server ist `http://127.0.0.1`, aus dem Container nicht erreichbar; die Signatur-URL muss der öffentlichen Adresse entsprechen). Nach einem Deploy mit HTTPS-Adresse testen.
- linux/arm64-Build, Veröffentlichung in GHCR, Image-Digest-Pinning (Phase 4); Windows- und macOS-Docker-Desktop außer dem lokalen Windows-Lauf.
- Verbindungsstatus bei abweichender Systemzeit: der Server toleriert ±120 s; der Agent zeigt „Abgelehnt …Uhrzeit abweichend“, prüft die Uhr aber nicht selbst.

## Phase 4 – Stand (2026-12-19)
Umgesetzt:
- Sieben neue Workflows (siehe ADR-RELEASE-003, „Umsetzung“) und SHA-Pinning der bestehenden; `actionlint` ohne Befund.
- `tools/release/manifest.mjs` (+4 Tests): Release-Manifest (Komponenten, Migrationen, Connect-API-Kompatibilität 1..1, Image nur mit Digest), `SHA256SUMS`, strenge Prüfung.
- `tools/check-release-parity.py`: .ps1/.sh-Konsistenz und Migrationsnummern (fand `pool-key.php` im PowerShell-Skript fehlend; behoben).
- `deploy-strato.yml`: relative Prüfsumme, `--check --strict`.
- Image: `npm`/`corepack` aus der Laufzeit entfernt, weil der lokale Trivy-Scan (HIGH/CRITICAL, mit Fix) sonst mehrere `node-tar`-Funde meldete; danach 0 Funde. Basisimage per Digest gepinnt.

Nicht geprüft / offen (bewusst, braucht Freigabe oder GitHub):
- Kein Workflow ist auf GitHub gelaufen; arm64-Build, Cosign, Attestation und GHCR-Push sind ungetestet. Die Umgebung `release` mit Prüfern muss im Repository angelegt werden.
- Offline-Image-Archiv (`docker save`) ist nicht Teil des Release-Workflows (Anforderung 16, optional) – offen.
- Support-Seite mit Downloads aus dem Manifest: Phase 7.
- `deploy-author-app-static.yml` (Azure Static Web Apps) und Bicep: Phase 6 (Teilumsetzung, siehe unten), ohne automatisches Deployment.


## Phase 5 – Stand (Teilumsetzung, Branch `feature/blogsite-connect`)
Umgesetzt im Agent (`agent/src/gateway/*`, `agent/src/definition.mjs`, 8 neue Tests, insgesamt 14 grün):
- **MCP-Gateway** (ADR-CONNECT-005): minimaler MCP-Client für stdio und Streamable HTTP (`initialize`, `tools/list`, `tools/call`); Server nur aus der lokalen Datei `mcp.json` im Datenvolumen (nie vom Server). stdio-Prozesse erhalten eine minimale Umgebung – Provider-Schlüssel werden nicht durchgereicht (getestet).
- **Freigabe je Tool**: entdeckte Tools sind „gesperrt“; Freigabe nur mit Scope sowie Zeit-, Größen- und Aufrufbudget (Werte werden auf Obergrenzen begrenzt). Ändern sich Beschreibung oder Schema eines freigegebenen Tools, wird es automatisch wieder gesperrt.
- **Schutz**: SSRF (Host-Erlaubnisliste, nur HTTPS, Sperre privater/Loopback/Link-Local/Metadaten-Adressen nach DNS-Auflösung und bei jeder Umleitung, max. 3); Ergebnisse als `untrusted` markiert, auf Größe begrenzt, Nicht-Text-Inhalte ausgelassen; Audit (`mcp-audit.jsonl`) mit Tool, Argument-Hash, Dauer, Größe, Ergebnis – ohne Inhalte.
- **Oberfläche**: Abschnitt „MCP-Tools“ (Erkennen, Freigeben mit Limits, Sperren) mit CSRF und Sitzungspflicht; Profile `mcp` und `all-in-one` aktivieren das Gateway. Profil `crawler` bleibt abgelehnt.
- **Deklarative Agentendefinition** (ADR-AGENT-001): Validierung als reine Daten (Whitelist der Felder, `review` zwingend `true`, kein `publish`, keine Schlüssel, Obergrenzen); Tools einer Definition müssen freigegeben sein (`unapprovedTools`).

**Nicht umgesetzt / ungeprüft:** Anbindung der Gateway-Aufrufe an die Job-Ausführung (Adapter rufen Tools noch nicht); grafischer Agenten-Editor und Speichern/Laden von Definitionen; Metadaten-Freigabe im BlogSite-Admin (Freigabe erfolgt derzeit lokal im Agent); Crawler; Pool-Konfigurationsabruf für Connect-Identitäten (ADR-CONNECT-008); DNS-Pinning (Prüfung und Verbindung lösen getrennt auf – TOCTOU-Restrisiko, durch Egress-Regeln im Container zu ergänzen); Test gegen echte MCP-Server Dritter; Image nicht neu gebaut.


## Phase 6 – Stand (Teilumsetzung)
Umgesetzt:
- **Connect-Client der Author App** (`author-app/src/connect.js`, ADR-AUTHOR-APP-002/004): ECDSA-P-256-Verbindungsschlüssel per WebCrypto als **nicht exportierbarer** CryptoKey in einer eigenen IndexedDB (getrennt von Entwurfsspeicher und age-Tresor), selbstsigniertes Zertifikat (`@peculiar/x509` 1.14.0), Pairing mit Besitznachweis, RFC-9421-Signaturen, **mehrere Instanzen**, Verbindungsprüfung, lokales Entfernen. Der Kopplungscode wird nicht gespeichert; Fehlermeldungen enthalten keine Details.
- **Tests:** 8 neue Einheitstests (Gesamt 34 grün) und `tests/e2e/author-interop.mjs` gegen den PHP-Dev-Server: Pairing, einmaliger Code, pending→aktiv, **Scheduler-Route 403** (keine Veröffentlichungs-/Scheduler-Rechte), Widerruf sofort – alle bestanden.
- **Eigenständiges Deployment** (ADR-AUTHOR-APP-003): Build erzeugt SRI (sha384) für alle Skripte/Stylesheets und `staticwebapp.config.json` mit strenger CSP; `connect-src` ist standardmäßig `'none'` und nur über `AUTHOR_APP_CONNECT_ORIGINS` (https-/Loopback-Origins) erweiterbar, auch im lokalen `serve.mjs`. Hinweis zur eingeschränkten Gleichwertigkeit erscheint in der App nur in der gehosteten Variante (nicht auf localhost).
- **Bicep-Vorlage** `infra/author-app-static/main.bicep` und Workflow `deploy-author-app-static.yml` (nur manuell; Standard ist Probelauf; echtes Deployment nur mit `confirm=DEPLOY`, `dry_run=false` und Umgebung `author-app-static`; Azure-Action auf SHA gepinnt).

**Nicht umgesetzt / ungeprüft:**
- **Oberfläche:** Es gibt noch keine Bedienoberfläche für Pairing und Instanzverwaltung in der App (nur die getestete Bibliothek).
- **Submit-Endpunkt:** Es gibt keinen Connect-signierten Einreich-Endpunkt in BlogSite; das Übertragen bleibt beim Paketweg über die Entra-Sitzung.
- **CORS:** BlogSite sendet für `/api/connect/*` keine CORS-Header. Eine im Browser auf anderer Herkunft laufende App kann daher noch nicht pairen. Zu klären: Origin-Erlaubnisliste je Verbindung oder lokaler Companion-Dienst.
- **Companion/OS-Schlüsselspeicher:** Untersuchung offen (ADR-AUTHOR-APP-004). Passphrasenschutz der Verbindungsschlüssel gibt es nicht; der nicht exportierbare Schlüssel verhindert Auslesen, nicht aber Nutzung durch Schadcode auf derselben Herkunft.
- **Bicep:** Die Vorlage ist nicht kompiliert oder bereitgestellt (kein Bicep-CLI vorhanden). Der Workflow ist nicht auf GitHub gelaufen. Azure-Ressourcen wurden nicht angelegt.
- **Rechner-Wechsel:** Neu koppeln ist der vorgesehene Weg; ein Assistent dafür fehlt.


## Phase 7 – Stand (Teilumsetzung)
Umgesetzt (ADR-SUPPORT-001, ADR-LEGAL-001; 6 neue PHPUnit-Tests, gesamt 295 grün; E2E smoke/i18n/acceptance ohne neue Fehler):
- **Supportbereich** `/support` (öffentlich, de/en, im bestehenden Layout): 13 Anleitungen und 3 Referenzseiten (Connect-API, Release-Manifest, Agent-Konfiguration), eigene Suche (ohne externen Dienst, Titeltreffer zuerst), Downloads-Seite. Quelle ist Markdown unter `docs/support/{de,en}/`; `tools/build-support.php` erzeugt HTML-Fragmente unter `templates/support/` (zur Laufzeit kein Markdown). Ein Test stellt sicher, dass die erzeugten Dateien aktuell sind und beide Sprachen dieselben Seiten haben. Service-Worker-Allowlist um die öffentlichen Seiten erweitert (Suchvarianten mit `?q=` werden nicht gespeichert).
- **Downloads nur aus dem Release-Manifest** der Installation (`release-manifest.json` im App-Wurzelverzeichnis, nicht im Git): ungültige Einträge werden verworfen; Links nur mit konfigurierter https-Basis (`RELEASE_BASE_URL`, Admin → Einstellungen); ohne Manifest erscheint nur ein Hinweis.
- **Footer** mit Impressum, Datenschutz, Disclaimer, Support auf Startseite, Reader-Ansicht, Fehlerseite und den neuen Seiten.
- **Rechtliche Seiten** `/impressum`, `/datenschutz`, `/disclaimer`: Betreiberdaten aus Admin → Einstellungen („Rechtliche Angaben“). Solange Pflichtfelder (Name, Straße, Ort, E-Mail) fehlen oder „geprüft“ nicht bestätigt ist, erscheint nur „Angaben werden ergänzt“; der Admin zeigt eine Warnung. Es werden keine Angaben erfunden.

**Nicht umgesetzt / offen:**
- **Rechtsprüfung:** Die Datenschutz- und Disclaimer-Abschnitte beschreiben nur technische Fakten. Rechtsgrundlagen, Fristen und die endgültige Fassung muss der Betreiber prüfen und ergänzen; das ist keine Rechtsberatung. Die Gliederung folgt ADR-LEGAL-001.
- **Setup-Wizard:** Er wurde nicht um Legal-/Connect-Schritte erweitert; die Angaben werden nach der Installation im Admin erfasst.
- **Release-Notes:** Eine eigene Release-Notes-Seite fehlt; die Downloads-Seite zeigt Version, Commit und Kompatibilität.
- **Paketbau:** `release-manifest.json` wird nicht in das Deploy-Paket gelegt; der Download-Bereich bleibt bis dahin leer (nur Hinweis).
- **Support-Inhalte:** Sie sind von mir verfasst und nicht von Dritten gegengelesen; Aussagen zu STRATO-Headern sind ausdrücklich als ungeprüft gekennzeichnet. Die englischen Seiten sind keine Muttersprachen-Fassung.
- **Echte Betreiberdaten, Darstellung auf Mobilgeräten:** Layout geprüft nur über die bestehenden Smoke-/Akzeptanztests; die neuen Seiten wurden nicht gesondert visuell abgenommen.


## Phase 8 – Stand (Härtung, Migration, Abschluss)
Umgesetzt (PHPUnit 299 grün, Agent 15, Runner 23, Author App 34; E2E connect-http, connect-admin, agent-interop, author-interop grün):
- **Sicherheitsprüfung des Connect-Codes** (eigene Durchsicht von Verifier, API, Pairing, Zertifikatsprüfung) mit zwei Befunden, beide behoben und getestet:
  1. Vorgemerkte Erneuerungszertifikate (`next`) galten unbegrenzt; ADR-CONNECT-006 verlangt höchstens 7 Tage Überlappung. Jetzt werden `next`-Zertifikate nach 7 Tagen nicht mehr akzeptiert.
  2. Unauthentifizierte Absender konnten beliebig viele Fehlversuche und Audit-Einträge erzeugen. Jetzt gilt vor der Prüfung ein Limit je Absender (300/min).
  Geprüft und für in Ordnung befunden: einheitliche 401-Antwort, Ziel-URI aus `APP_URL` (nicht aus dem Host-Header), Signatur vor Nonce-Verbrauch, Zeitfenster ±120 s und TTL ≤300 s, Digest-Prüfung, Widerruf pro Anfrage, nur öffentliche Zertifikate in der Datenbank, einmaliger Kopplungscode nur als Hash, Besitznachweis im Pairing, Scope-Trennung (kein tick/publish für Connect-Identitäten).
- **Ablaufwarnungen 60/30/7 Tage** (ADR-CONNECT-006): Admin → Verbindungen und Admin-Übersicht zeigen sie; E-Mail über den vorhandenen Notifier (`tools/notify-tasks.php`), je Verbindung, Zertifikat und Stufe höchstens eine Nachricht, ohne Fingerabdrücke oder Schlüssel; die lokale Oberfläche des Agenten warnt ebenfalls.
- **Pool→Connect-Migrationsassistent** (ADR-CONNECT-008): Admin → Verbindungen → „Pool-Agenten übernehmen“ legt je Pool-Agent eine Verbindung „Neu koppeln erforderlich“ an. Es werden keine Schlüssel, Zertifikate oder Konfigurationen übernommen; der Pool bleibt unverändert; wiederholbar (Migration 014: Unique-Index). Getestet inklusive „Pool bleibt unverändert“ und „keine Zertifikate übernommen“.

**Weiterhin offen / nicht geprüft (Gesamtstand des Auftrags):**
- Kein Workflow ist auf GitHub gelaufen (CI, Security-Scan, Release, Deploy Static Web App); arm64, Cosign, Attestation, GHCR-Push ungetestet; GitHub-Umgebungen `release` und `author-app-static` mit Prüfern existieren nicht.
- STRATO: Durchleitung der Header `Signature`/`Signature-Input`, Long-Poll und mTLS ungeprüft (Branch-Deploy mit Freigabe nötig). Pairing aus dem Container gegen einen echten HTTPS-Server nicht getestet.
- Nicht gebaut: Job-Anbindung der MCP-Tools in die Provider-Adapter, grafischer Agenten-Editor, Crawler, Pool-Konfigurationsabruf für Connect-Identitäten, Author-App-Oberfläche für Pairing, Einreich-Endpunkt und CORS für die Author App, Offline-Image-Archiv, Setup-Wizard-Erweiterung, Release-Notes-Seite, Verbindungstest-Knopf/Diagnoseansicht im Admin.
- Keine unabhängige Sicherheitsprüfung durch Dritte; die Durchsicht oben ist meine eigene. Die 26 Abnahmeszenarien des Auftrags wurden nicht einzeln abgehakt; belegt sind nur die oben genannten Tests.
- Rechtstexte, STRATO-Betrieb, Bicep-Kompilierung und echte Azure-Bereitstellung: siehe Phasen 6 und 7.


## Konsolidierungsauftrag (Branch `feature/connect-consolidation`) – Stand je Abschnitt
Bewertung: **umgesetzt** = Code vorhanden; **getestet** = automatisierte Tests laufen grün; **produktiv verifiziert** = auf brors.org geprüft. Produktiv verifiziert ist aus diesem Auftrag bisher nichts.

| § | Anforderung | Stand |
|---|---|---|
| 1 | Alten Agent-Pool entfernen | **Code umgesetzt und getestet**: Menü, `/admin/pool`, `/api/agent/pool/*`, Scope `agent.pool`, `src/Pool`, `agent-pool/`, Pool-Tests, Werkzeuge `pool-key`, CI-/Release-Bezüge entfernt (PHPUnit 291 grün). **Offen:** Löschmigration (nur als Vorschlag `docs/proposed-migrations/015_drop_agent_pool.sql`, wartet auf Backup und Freigabe); Prüfung der Live-Daten nicht möglich; `tools/pool-env*.ps1`, `setup-github-identity.ps1`, `config/pool.env.example` bleiben, weil sie auch den Entra-basierten GitHub-Runner (`agent-runner.yml`) konfigurieren – Entscheidung nötig, ob dieser Runner ebenfalls entfällt. |
| 2 | Administration konsolidieren | **Teilweise umgesetzt und getestet**: Diagnoseseite je Verbindung (Zustand, Hinweise, Zertifikate, letzte Ereignisse), Funktionen bearbeiten, Statusanzeige. **Offen:** Menüpunkt „Agenten“ (deklarative Agenten, abhängig von §6); „Zeitpläne und Jobs“ und „MCP-Quellen“ sind unverändert. |
| 3 | Connect-Sicherheit abschließend prüfen | Eigene Durchsicht in Phase 8 (zwei Befunde behoben). **Offen:** STRATO-Header-Test (Audit-Eintrag `unknown_key` vs. `malformed` prüfen), unabhängige Prüfung; keine eigene Kryptografie – Verwendung von OpenSSL/WebCrypto/`@peculiar/x509`; die RFC-9421-Basisbildung ist eine eigene, getestete Implementierung (keine etablierte PHP-Bibliothek für RFC 9421 mit ecdsa-p256 gefunden/geprüft). |
| 4 | Docker-Release fertigstellen | **Nicht umgesetzt/ungetestet**: Workflows existieren, sind nie gelaufen; Manifest nicht im Deploy-Paket; keine echten Downloads. |
| 5 | MCP-Gateway fertigstellen | **Teilweise**: Gateway, Freigabe, SSRF, Oberfläche im Agent (getestet). **Offen:** Job-/Adapter-Anbindung, ausdrücklich freigegebene lokale Ziele, DNS-Pinning. |
| 6 | Declarative Agents | **Teilweise**: Validierung. **Offen:** grafischer Editor, Provider Google/Azure Foundry, Quellen/Tool-Zuweisung in der UI, Crawler-Profil. |
| 7 | Author App anbinden | **Teilweise**: Connect-Client-Bibliothek (getestet, Interop). **Offen:** Oberfläche, Einreich-Endpunkte, Zuordnung zu menschlicher Identität, CORS/Companion. |
| 8 | Eigenständiges Deployment | Bicep/Workflow vorhanden, nicht kompiliert und nicht gelaufen. **Offen:** Validierung, Schlüsselspeicher-Untersuchung. |
| 9 | Support und Setup-Wizard | Support de/en vorhanden (nicht Schritt für Schritt praktisch getestet). **Offen:** Anleitungen zu Provider-Zugangsdaten und deklarativen Agenten, Setup-Wizard-Erweiterung. |
| 10 | Abnahme | **Offen:** Abnahmebericht je ursprünglichem Kriterium, Neuinstallations- und Update-Test. |

Dieser Stand ist ein Zwischenstand: Die Abschnitte 4–10 sind umfangreich und erfordern weitere Arbeitspakete.

- §7 Server und Client: Migration 015, Scope `author.submit`, Zuordnung im Admin, Entwurfs-Endpunkte, restriktives CORS, Instanzen-Dialog in der Author App (getestet per PHPUnit/Client-Test; Browser-E2E offen).
- §4–§10: siehe `docs/ACCEPTANCE-CONNECT-CONSOLIDATION.md` (Abnahmebericht je Kriterium) und `docs/PR-CONNECT-CONSOLIDATION.md` (PR-Entwurf).

## Live-Test Docker-Agent gegen brors.org (2026-12-19)

Manuell durchgeführt (Nutzer im Admin, lokaler Container), nur synthetische Daten, Anbieter `mock`, keine Zugangsdaten, nichts veröffentlicht.

| Schritt | Ergebnis |
|---|---|
| Image aus dem Repo gebaut (`agent/Dockerfile`, lokal, nicht veröffentlicht), Container `AGENT_PROFILE=worker` | läuft |
| Kopplung mit `https://brors.org` (Pairing-Code, Fingerabdruck-Abgleich) | **bestanden**: Zertifikat ausgestellt (365 Tage), Status `pending` |
| Bestätigung im Admin, „Verbindung testen“ | **bestanden**: Status `active`, letzter Kontakt aktuell |
| Signatur-Header (RFC 9421, Content-Digest) über STRATO | **bestanden**: Header kommen bei PHP an, keine `.htaccess`-Änderung nötig (offener Punkt §3 geklärt) |
| Testagent `test-mock` (Mock, manuell) angelegt, „Jetzt auslösen“ | **bestanden**: Job 1 vom Agent über den signierten Weg abgeholt, Zustand `erfolgreich`, 1/3 Versuche, Kosten 0,00 € |
| Ergebnis | Prüfaufgabe „1 Agenten-Ergebnis wartet auf einen Redakteur“; veröffentlicht wurde nichts |

Gefundener Fehler, behoben (Commit `7fe1b7e`): Die Agent-Oberfläche antwortete beim Koppeln mit Fehler 500, weil Browser unter `referrer-policy: no-referrer` bei Formularen `Origin: null` senden und `new URL('null')` warf. Jetzt wird ein ungültiger Origin nur bei `Sec-Fetch-Site: same-origin` akzeptiert, sonst 403; Regressionstest ergänzt; das Fehlerlog nennt Meldung und Quellzeile.

Nicht geprüft in diesem Test:
- ob das Ergebnis als age-Chiffrat vorliegt und mit dem privaten Schlüssel lesbar ist (Sichtprüfung der Prüfaufgabe steht aus);
- Anbieter `anthropic`/`openai`/`google`/`azure-foundry` live, MCP-Gateway live, Zertifikatserneuerung, Widerruf und erneute Kopplung;
- Browser-Test der Author App gegen brors.org inklusive CORS;
- Der Job-API-Weg per Bearer (503 `not_configured`) ist nicht der Connect-Weg und wurde nicht untersucht.
- Hinweis zur Bedienung: Die Admin-Seite „Zeitpläne und Jobs“ aktualisiert sich nicht selbst (kein Monitor); Aufräumen: Agent deaktivieren, Verbindung widerrufen und entfernen, Docker-Volume löschen.

## Nachtrag: autonome Agenten (Dezember 2026)
Der zentrale Abrufweg, der Scheduler und die Entra-Maschinenidentität sind abgelöst durch lokal führende Agenten mit Push (Connect-API 2). Plan, Abnahmetabelle, Integrationstest, Deploy und Betriebsprüfung: `docs/AUTONOMOUS-AGENTS-PLAN.md`. Der im Live-Test festgestellte Befund (niemand erzeugt geplante Jobs) ist damit behoben: der Agent plant selbst.
