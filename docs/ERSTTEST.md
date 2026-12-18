# Erster Test: Ablauf und Voraussetzungen

Stand: 2026-12-18. Dieses Dokument beschreibt, wie BlogSite zum ersten Mal auf einem echten Host geprüft wird, was dafür bereitliegt und was **du** entscheiden oder bereitstellen musst. Es ist **keine Freigabe**: Ein Deployment auf STRATO und jeder Test mit echten Zugangsdaten (Entra, Mail, Provider-Schlüssel) braucht deine ausdrückliche Zustimmung (AGENTS.md).

## 1. Was bereitliegt (geprüft)

| Baustein | Stand |
|---|---|
| Release-Paket | `powershell -File tools\build-release.ps1` erzeugt `build\blogsite-<Zeit>.zip` mit SHA-256, Produktions-`vendor`, ohne Tests/Entwicklungswerkzeuge/Geheimnisse; prüft Syntax, verbotene Dateien und Secret-Scan |
| Frischinstallation | Paket entpackt: `/` und `/blog` liefern 503 („nicht installiert“), `/setup` ist erreichbar, `/workspace` und `/admin` sind 404, Assets und Manifest werden ausgeliefert (lokal geprüft) |
| PHP-Tests | 211 Tests, 874 Assertions grün |
| Runner-Tests | 23 grün; Autoren-App 26 grün; `npm audit` 0; `composer audit` 0; Token-Lint ok; Secret-Scan 0 Funde |
| Browser | Smoke, Sicherheit, Admin/Audit, Agentenvertrag, Autoren-App (Desktop und Mobil), Restore (20 Prüfungen), Abnahme in Edge/Firefox/WebKit |

**Probelauf ohne Hoster:** `docker/` bildet einen STRATO-ähnlichen Webspace nach (nur SFTP, Apache + PHP, MariaDB, Mail-Fang). Anleitung: [docker/README.md](../docker/README.md). Dort ist geprüft: Upload des Pakets per SFTP, Frischinstallation (503, `/setup` erreichbar), Bootstrap-Token per SFTP-Datei, Wizard-Schritte 01 und 02, alle 10 Migrationen auf MariaDB 10.11, Mailabfangung. **Nicht** geprüft sind Entra-Schritte und alles danach.

## 2. Was nicht getestet ist (erster Test soll genau das klären)

Echter Entra-Login (Code + PKCE, App Roles, stille Neubestätigung `prompt=none`), Zertifikats-Client-Assertion, echter Mailversand (php/Graph/SMTP, SPF/DKIM), echte Provider-API-Aufrufe der Agenten, STRATO-Umgebung (PHP-Limits, FULLTEXT, Cron, `open_basedir`, Dokumentenwurzel), Restore auf einem zweiten Host (SEC-T22), echte Mobilgeräte (iOS/Android, Tastatur, Safe Areas), Screenreader, Core Web Vitals im Feld.

## 3. Was du bereitstellen musst

1. **Freigabe** für das Deployment auf STRATO (ja/nein, welcher Tarif, welche Domain).
2. **STRATO**: PHP ≥ 8.2 (Erweiterungen `pdo_mysql`, `openssl`, `mbstring`, `curl`; empfohlen `intl`, `sodium`), MariaDB ≥ 10.5 mit FULLTEXT, HTTPS auf der Domain, SFTP-Zugang. **Dokumentenwurzel auf den Ordner `public/` setzen.** Das ist wichtig, denn `config/` muss außerhalb des Webroots liegen; ist das nicht möglich, bricht der Setup-Wizard ab (Prüfung „Konfiguration außerhalb des Webroots“).
3. **Entra ID**: ein Test-Tenant oder Single-Tenant mit Rechten, eine App-Registrierung anzulegen (Anmelde-App). Der Wizard zeigt Redirect-URI (`<APP_URL>/auth/callback`), App-Rollen-JSON und die Checkliste; das Zertifikat wird im Wizard erzeugt, der öffentliche Teil in Entra hochgeladen.
4. **Zwei Personen** für das Vier-Augen-Prinzip, oder deine ausdrückliche Genehmigung der Ein-Personen-Ausnahme (Konfigurationswert `SINGLE_PERSON_EXCEPTION=1`), sonst lässt sich nicht veröffentlichen.
5. Optional und nur mit separater Freigabe: Teampostfach und Absender für Benachrichtigungen, Entra-App für Mail, Provider-API-Schlüssel (Agenten).

## 4. Ablauf

**Vorbereiten (lokal, ohne Außenwirkung)**
1. Arbeitsverzeichnis committen, `tools\build-release.ps1` ausführen. Es warnt, wenn das Paket nicht dem Commit entspricht.
2. SHA-256 der `.zip` notieren, nach dem Hochladen auf dem Host gegenprüfen.

**Installieren (nur nach deiner Freigabe)**
3. Paket auf dem Host entpacken (Ordner enthält `public/`, `src/`, `config/` …). Dokumentenwurzel auf `…/public`. Dateirechte: `config/` nur für den Webserver-Benutzer.
4. Bootstrap-Token: mit Shell-Zugang `php tools/bootstrap-token.php`; **ohne Shell (nur SFTP)** lokal `php tools/bootstrap-token.php --out=<Datei> --minutes=120` erzeugen und die Datei per SFTP als `config/bootstrap.json` hochladen. Der Token steht nur in der Ausgabe, in der Datei nur sein Hash.
5. `https://<domain>/setup` öffnen, Token eingeben, die Schritte des Wizards durchlaufen (Systemprüfung, Datenbank, Entra, Zertifikat, Sicherheitsprüfung). Geheimnisse nur in den Wizard-Feldern, nie in Chat oder Repository.
6. Entra-Checkliste im Wizard abarbeiten (Redirect-URI **exakt**, App-Rollen, Zertifikat hochladen, Admin-Zustimmung falls nötig). Danach Admin-Anmeldung; erst dann schließt der Wizard ab, der Token wird ungültig und `/setup` ist gesperrt.

**Prüfen (Reihenfolge = Abbruchkriterien)**

| # | Prüfung | Erwartung |
|---|---|---|
| 1 | `/api/public/ping` | 204 |
| 2 | Startseite, Suche, ein Beispielartikel, Dunkelmodus, Offline-Hinweis | wie in ADR-001…016 |
| 3 | Anmeldung mit Admin | Weiterleitung zu Entra, Rückkehr nach `/workspace`, Rolle sichtbar |
| 4 | Abmeldung, Zugriff ohne Sitzung auf `/workspace`, `/admin`, `/audit` | Umleitung zur Anmeldung bzw. 403/404, nie Inhalt |
| 5 | Benutzer ohne Rolle | sieht keine redaktionellen Bereiche (Deny by Default) |
| 6 | Entwurf in der lokalen Autoren-App anlegen, „Chiffrat für Upload“, im Arbeitsbereich hochladen | Server speichert nur Chiffrat; in DB/Dateisystem kein Klartext (Marker-Suche) |
| 7 | Prüfung → Freigabe (zweite Person) → Veröffentlichungspaket → Veröffentlichung | Freigabe an Version/Hash gebunden; Artikel öffentlich sichtbar, Audit-Einträge vorhanden |
| 8 | Rollenentzug in Entra | wirkt spätestens nach `SESSION_REVALIDATE_SECONDS` (Standard 600 s) |
| 9 | `php tools/secret-check.php` | keine Fehler (Rechte, Webroot, Zertifikat) |
| 10 | `php tools/backup.php`, danach Restore-Probe laut `docs/BACKUP-RESTORE.md` | Wiederherstellung ohne Klartext |
| 11 | Agentenlauf mit **Mock**-Provider (kein echter Schlüssel) | Ergebnis als Chiffrat, Prüfaufgabe erscheint |

**Abbruch/Rückbau:** Dokumentenwurzel auf eine Wartungsseite umstellen oder `config/installed.lock` entfernen (dann 503 auf allen Seiten, `/setup` wieder nur mit neuem Bootstrap-Token; Daten bleiben); Datenbank vorher mit `tools/backup.php` sichern. Zertifikat in Entra entfernen, falls der Test beendet wird.

## 5. Bekannte Einschränkungen für den ersten Test

- Ein-Personen-Betrieb nur mit genehmigter Ausnahme (siehe 3.4).
- E-Mail-Benachrichtigung ist ab Werk aus (`NOTIFY_MAIL_TO` leer); STRATO-Cron nicht vorausgesetzt (`tools/notify-tasks.php` manuell oder extern).
- Passphrase-Mindestlänge (12), Audit-Aufbewahrung (≥ 90 Tage / Archive ≥ 365 Tage), Sitzungsneubestätigung (600 s) sind **Vorschläge** und brauchen deine Bestätigung.
- Videoformate, SVG/GIF/AVIF, Markdown-Profil: offene Entscheidungen laut ADR.
- Zugriffsschutz der lokalen Autoren-App liegt beim Gerät (Passphrase); sie lädt keinen Code vom Webspace.

## 6. Go/No-Go vor dem Hochladen

- [ ] Freigabe für den Host liegt vor (Domain, Tarif).
- [ ] Dokumentenwurzel auf `public/` möglich und HTTPS aktiv.
- [ ] Entra-Rechte und Test-Konten vorhanden; zweite Person oder Ausnahme bestätigt.
- [ ] Paket frisch gebaut, SHA-256 notiert, Commit sauber.
- [ ] Datenbank leer und gesichert, Zugangsdaten nur im Wizard.
- [ ] Abbruch- und Rückbauplan gelesen.

## 7. Erkenntnisse vom echten STRATO-Webspace (2026-12-18)

- **SFTP:** Host im Format `<Paketnummer>.ssh.w1.strato.hosting`, Benutzer `stu…`, Port 22, nur Passwort (kein Shell-Zugang). Der Hauptordner nach der Anmeldung ist der Webspace (`/`); dort liegen `public/`, `config/`, `src/` … direkt nebeneinander. Der allgemeine Host `ssh.strato.de` beendete die Verbindung ohne Meldung vor der Anmeldung; das Paket-spezifische Format ist nötig.
- **Dateirechte:** Hauptordner `750`, Unterordner `755`, Dateien `644`. Das Hochladen mit WinSCP genügt, es sind keine Rechte nachzuziehen.
- **Domain muss dem Hosting-Paket zugeordnet sein und auf `/public` zeigen.** Ohne diese Zuordnung liefert jede Adresse (auch `/VERSION.txt`, `/setup`) denselben nackten Apache-404.
- **Schnelltest der Zuordnung (kein Eingriff in die App):** eine Textdatei mit Zufallsnamen in `public/` ablegen, `https://<domain>/<name>.txt` aufrufen, danach löschen. Kommt der Inhalt, wird `public/` ausgeliefert. Kommt 404 (auch für eine Kopie im Hauptordner), wird die Domain nicht auf diesen Webspace abgebildet.
- **Stand beim ersten Versuch:** Paket vollständig hochgeladen und strukturell richtig; `brors.org` lieferte trotz angeblicher Zuordnung für beide Probedateien 404 (Probe in `public/` und im Hauptordner). Ursache lag außerhalb der Anwendung (Domain-Zuordnung/Ziel bei STRATO).

## 8. Auslieferung per GitHub Actions (SFTP)
Workflow `.github/workflows/deploy-strato.yml` (nur manuell): baut mit `tools/build-release.sh`, führt Tests aus und überträgt per SFTP **erst nach Freigabe** in der GitHub-Umgebung `strato-production` („Review deployments“). Standard ist `dry_run=true` (nur bauen). Es wird nie `config/` überschrieben und nie auf dem Server gelöscht. Secrets (Umgebung `strato-production`): `STRATO_SFTP_HOST/PORT/USER/PASSWORD/PATH/HOSTKEY`. Neue Migrationen werden nicht automatisch angewendet.

## 9. Dateischutz (.htaccess) und Mailversand „im Namen von“
- **Dateischutz:** `public/.htaccess` sperrt versteckte Dateien, Skripte außer `index.php` sowie `.env/.sql/.bak/.key/.pem/.cer/…` und schaltet Verzeichnislisten ab. Die `.htaccess` im Hauptordner greift nur bei falscher Dokumentenwurzel und liefert dann ausschließlich `public/` aus. Prüfung: `bash tests/e2e/htaccess.sh` (Docker, beide Fälle). Auf brors.org liefern `/config`, `/src`, `/vendor`, `/tools`, `/migrations`, `/templates`, `composer.json`, `VERSION.txt` nur die 404-Seite der App.
- **Microsoft 365 (Graph, Anwendungsberechtigung Mail.Send):** `pwsh tools/setup-mail-app.ps1 -TenantId <GUID> -Mailbox <Absender>` erzeugt lokal das Zertifikat (Standard `out\mail-cert`, nie im Repository) und zeigt im Trockenlauf die Entra-Schritte; mit `-Apply` legt es die App an und lädt nur das öffentliche Zertifikat hoch. Danach Exchange-`ApplicationAccessPolicy` setzen (sonst darf die App im Namen aller Postfächer senden), `.crt` und `.key` per SFTP nach `config/certs/`, im Admin-Bereich Versandweg `graph`, Anwendungs-ID und Pfade eintragen und „Testmail senden“.
- **Zertifikate im Admin:** Einstellungen → Zertifikate: erzeugen (wie im Setup), erneuern (neu erzeugen → öffentliches .cer in Entra hochladen → aktivieren → alte Dateien entfernen) für Anmelde- und Mailversand-App; nur das .cer ist herunterladbar, nie der Schlüssel.
- **Versandweg `php`:** nutzt `mail()` des Hosters; Absender muss ein Postfach der Domain sein. `sendmail_path`/`sendmail_from` stellt der Hoster ein bzw. eine `php.ini` im Webspace – nicht aus der App änderbar.

## 10. OAuth-Anmeldung für den Mailversand (Refresh-Token)
Alternative zum Zertifikats-Versand: Einstellungen → „OAuth-Anmeldung für den Mailversand“ → „Mit Microsoft anmelden“ (Authorization Code + PKCE, Client-Authentifizierung per Zertifikat der Versand-App). Das **Refresh-Token** wird wie die Datenbankzugangsdaten in `config/.env` gespeichert (`MAIL_REFRESH_TOKEN`), nie angezeigt oder geloggt; Access-Tokens liegen nur im Speicher. Ein rotiertes Refresh-Token wird sofort neu gespeichert. Versandweg `graph_oauth` sendet über Graph `/me/sendMail` als angemeldeter Benutzer. Voraussetzung in Entra (Versand-App): Web-Umleitungs-URI `https://<domain>/admin/oauth/mail/callback`, delegierte Berechtigung `Mail.Send` (`pwsh tools/setup-mail-app.ps1 … -RedirectUri …`). Das Refresh-Token verfällt nach ca. 90 Tagen ohne Nutzung bzw. bei Kennwortänderung/Widerruf → erneut anmelden. „Verbindung trennen“ entfernt das Token.

## 11. Mehrsprachigkeit (de, en)

- Migration 012 anwenden (`tools/migrate.php` bzw. Setup). Danach unter **Admin → Einstellungen → Anwendung** *Standardsprache* und *Aktivierte Sprachen* prüfen.
- Besucher: Sprache automatisch per Browser, Umschalter DE/EN oben bzw. in der Navigation (Cookie `bs_lang`, nur Sprachcode).
- Artikel: im Frontmatter `lang: en` und optional `translation: <schlüssel>` (gleicher Schlüssel in beiden Sprachen verknüpft die Fassungen). Die Autoren-App hat dafür zwei Felder. Slugs sind je Sprache eindeutig.
- Nicht übersetzte Artikel erscheinen in der anderen Sprache mit Hinweis. Der Admin-/Workspace-Bereich bleibt deutsch (siehe ADR-I18N-001).

**Automatische Migrationen:** Nach einem Deploy spielt die Anwendung fehlende Migrationen beim ersten Seitenaufruf selbst ein (`Migrator::runIfPending`, per DB-Sperre `GET_LOCK` gegen Parallelläufe, Fehler nur im Log). Migrationen müssen wiederholbar sein (`IF [NOT] EXISTS`). Das DB-Konto braucht dafür DDL-Rechte (ADR-SEC-001, DB-Admin-Ausnahme).
