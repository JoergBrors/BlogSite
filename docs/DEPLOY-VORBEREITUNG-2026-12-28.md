# Deploy-Vorbereitung: Stand `main` 20ed508 (PR #6)

Nichts davon ist ausgeführt. Ausgeliefert wird nur über den Workflow `deploy-strato` (manuell, Text `DEPLOY`, Freigabe in der Umgebung `strato-production`, ADR-INFRA-005). `config/` wird nie überschrieben.

## Vorab geprüft (lokal)
- Release-Parität (9 Werkzeuge, 50 Migrationen), Secret-Scan (0 Funde), Token-Lint, PHP-Syntax aller Dateien: bestanden
- CI auf dem PR: php, node, image grün; Migrationen 049/050 auf MariaDB 12.3 geprüft
- Kurzlinks `/{code}` erreichen `index.php` über die vorhandene Rewrite-Regel (`public/.htaccess`), keine Änderung nötig

## Vor dem Deploy (manuell, auf dem Webspace)
1. **`config/.env` prüfen** (wird nicht überschrieben):
   - `APP_SECRET` gesetzt (≥ 32 Zeichen) – ohne ihn sind E-Mail-Abos aus; **nach Abos nicht mehr ändern**, sonst werden gespeicherte Adressen und Abmeldelinks ungültig
   - `APP_URL` https; `NOTIFY_MAIL_FROM` und Versandweg (`NOTIFY_MAIL_TRANSPORT`) für Abo-Mails
   - optional `SHORTLINK_PROVIDER` (Standard `local`), `SHORTLINK_BASE_URL` (leer = `APP_URL`), siehe `config/.env.example`
2. PHP auf dem Webspace: Erweiterung **sodium** vorhanden (Abo-Verschlüsselung); sonst bleiben die Abos aus (`phpinfo` oder Admin-Systemprüfung)
3. Datenbank sichern (`tools/backup.php`), bevor die Migrationen laufen
4. Wunsch-Domain für Kurzlinks: Kurzadressen erscheinen unter `SHORTLINK_BASE_URL`/`APP_URL`

## Ablauf
1. Workflow `deploy-strato` mit `confirm=DEPLOY`, **`dry_run=true`**: baut nur und zeigt die Dateiliste
2. Dateiliste prüfen (keine `.env`, Schlüssel, `router.php`)
3. Zweiter Lauf mit `dry_run=false`; die Freigabe in `strato-production` bestätigen
4. Der erste Seitenaufruf spielt 049 (Kurz-URLs) und 050 (Abos) automatisch ein

## Nach dem Deploy prüfen
- `bash tools/check-webroot.sh` (nur lesende Anfragen)
- Admin → **Kurz-URL**: einen Schlüssel anlegen, `POST /api/shortlinks` mit curl (siehe `docs/API-SHORTLINKS.md`), Kurzadresse im Browser öffnen
- `/abonnieren`: Anmeldung mit eigener Adresse, Bestätigungsmail, Bestätigen, Abmelden
- Freigabe eines MCP-Ergebnisses: Feld „Bereich“; Artikelliste: „Verschieben“
- PWA/Handy: Aktualisieren-Knopf, Ziehen zum Aktualisieren; alte Service-Worker-Version wird beim Aufruf ersetzt
- Datenschutzerklärung `/datenschutz` zeigt die neuen Abschnitte (nur sichtbar, wenn die Rechtsseiten freigegeben sind: `LEGAL_REVIEWED`)

## Rückweg
Code: vorherigen Stand erneut deployen (Migrationen sind additiv, alte Tabellen bleiben ungenutzt). Daten: Sicherung aus Schritt 3.
