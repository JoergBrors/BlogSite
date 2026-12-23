# Hosting: Dokumentenwurzel und Dateilayout (STRATO)

Stand: 2026-12-23 · ADR-SEC-003, ADR-INFRA-005 · Prüfskript: `bash tools/check-webroot.sh`

## Soll
Die Domains `brors.org` und `www.brors.org` zeigen in der STRATO-Domainverwaltung **direkt auf den Unterordner `public/`** des Projektordners. Alles außerhalb von `public/` ist nicht aus dem Web erreichbar.

## Layout auf dem Webspace
Das Deployment (`deploy-strato.yml`, SFTP) überträgt das Release in den Projektordner (`STRATO_SFTP_PATH`); die Aufteilung ist dieselbe wie im Repository:

| Ordner / Datei | Inhalt | Im Webroot? |
|---|---|---|
| `public/` | `index.php`, `assets/`, `manifest.webmanifest`, Service Worker, Support-Downloads (`downloads/agent/`) | **ja** (einziger Webroot) |
| `src/`, `templates/`, `migrations/`, `tools/`, `vendor/` | Anwendungscode | nein |
| `config/` | `.env`, `.env.local`, Zertifikate (`config/certs`), `installed.lock`, Sitzungen | nein, zusätzlich per `.htaccess` gesperrt; wird vom Deployment nie überschrieben oder gelöscht |
| Wurzel-`.htaccess` | Auffangnetz: sperrt interne Ordner und leitet auf `public/` um, falls die Dokumentenwurzel fälschlich der Projektordner wäre | nur Notfall |

Backups und Datenbankdumps gehören nicht in den Projektordner (`*.sql`, `*.bak` sind zusätzlich gesperrt). Private Schlüssel (age, Connect) liegen nie auf dem Host (AGENTS.md).

## Belegt (Messung von außen, 2026-12-23)
`bash tools/check-webroot.sh` gegen `https://brors.org` und `https://www.brors.org`: **bestanden**. Die Messung unterscheidet die beiden möglichen Konfigurationen:

| Anfrage | Webroot = `public/` (Soll) | Webroot = Projektordner (Auffangnetz) | Gemessen |
|---|---|---|---|
| `/manifest.webmanifest` | 200 | 200 | 200 |
| `/public/manifest.webmanifest` | 404 | 200 | **404** |
| `/composer.json`, `/VERSION.txt` | 404 | 403 | **404** |
| `/config/.env`, `/src/App.php`, `/vendor/autoload.php`, `/.env`, `/.git/config`, `/docker/.env`, `/AGENTS.md`, `/public/index.php` | 403 oder 404 | 403 | 403 |

Die Wurzel-`.htaccess` ist damit nicht aktiv; die Domain zeigt auf `public/`. Zusätzlich sperrt `public/.htaccess` Skripte außer `index.php`, versteckte Dateien und Endungen wie `.env`, `.sql`, `.key`, `.pem`, `.cer` (Ausnahme: die App-Download-Routen für öffentliche Zertifikate).

## Grenzen dieser Aussage
- Die Prüfung ist eine Messung von außen. Die Einstellung selbst (STRATO-Kundenservicebereich → Domains → Ziel) und die tatsächliche Dateiliste des Webspace sind aus dem Repository nicht einsehbar. Sie sollten bei Gelegenheit einmal im STRATO-Bereich bestätigt und dort per Screenshot oder Eintrag in der Betriebsdokumentation festgehalten werden.
- `config/` liegt im Projektordner neben `public/`, also außerhalb des Webroots, aber nicht außerhalb des Projektordners. Ein weiter entferntes Verzeichnis (oberhalb des Projektordners) wäre eine zusätzliche Härtung und ist nicht Teil dieser Entscheidung.
- Der Staging-Nachweis mit harmlosen Testdateien ist als Test abgebildet: `tests/e2e/htaccess.sh` (Wegwerf-Apache, beide Dokumentenwurzel-Varianten).

## Wiederholen
Nach jeder Änderung an Hosting, Domains oder Deployment: `bash tools/check-webroot.sh` (nur lesende Anfragen). Ein Fehlschlag bedeutet, dass der Webroot oder die Sperren verändert wurden – nicht freigeben.
