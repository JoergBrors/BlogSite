# Deploy Phase A: Abhak-Liste (vor dem Produktiv-Deploy)

Nichts davon ist ausgeführt. Gehört zu `docs/DEPLOY-PROTOKOLL-2027-01-01.md`. Befehle stammen aus `tools/backup.php`, `tools/restore.php`, `tools/secret-check.php`, `tools/check-webroot.sh` und `docs/BACKUP-RESTORE.md`. Ob der STRATO-Tarif Shell-Zugang mit PHP-CLI bietet, ist nicht bekannt; ohne ihn lassen sich die `php tools/…`-Befehle nicht auf dem Webspace starten.

## 1. Ausgangsstand festhalten (im Projektordner auf dem Webspace)
- [ ] Code-Stand: `cat VERSION.txt` – Commit notieren.
- [ ] Migrationen zählen (nach dem Deploy sollen es 69 sein):
  `php -r "require 'vendor/autoload.php'; BlogSite\Env::load('config'); echo BlogSite\Db::pdo()->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn(), PHP_EOL;"`
- [ ] Agent-Versionen je Runtime im Cockpit ablesen und notieren.

## 2. Geheimnisse und Konfiguration (ohne Werte auszugeben)
- [ ] `php tools/secret-check.php` – Exitcode 0, keine Warnungen zu Ablauf oder Dateirechten.
- [ ] `config/.env`: `APP_SECRET` gesetzt, mindestens 32 Zeichen. Den Wert nicht ändern (Abo-Daten und Abmeldelinks würden ungültig).
- [ ] Entscheidung festhalten: `PUBLIC_MCP=1` ja/nein; falls ja `PUBLIC_MCP_TOOLS` (leer = alle Werkzeuge der Allowlist).

## 3. Datenbank sichern (Pflicht, Migrationen laufen danach automatisch)
- [ ] `php tools/backup.php /sicherer/pfad/blogsite-2027-01-01.jsonl` (Zieldatei darf nicht existieren; Pfad außerhalb des Webroots).
- [ ] Ausgabe notieren: Tabellen, Zeilen, Prüfsumme.
- [ ] Sicherung an einen zweiten Ort kopieren (nicht dasselbe Laufwerk).
- [ ] `config/.env` und Entra-Zertifikat getrennt und verschlüsselt sichern (nicht im Backup).
- [ ] Schlüsseldatei der Autoren-App (`blogsite-schluessel.age`) samt Passphrase liegt getrennt gesichert vor.

## 4. Rückweg realistisch einschätzen
- [ ] `php tools/restore.php <Datei>` braucht eine **leere Datenbank** und überschreibt bestehende Tabellen nie. Für Produktion: zuerst eine leere Datenbank bereitstellen, dann zurückspielen. Ein Restore auf einem anderen Host ist laut `docs/BACKUP-RESTORE.md` noch nicht geübt (SEC-T22); vorher einmal an einer Kopie durchspielen, falls gewünscht.
- [ ] Nach einem Restore sind alle Agenten deaktiviert und werden bewusst wieder aktiviert.

## 5. Vor dem Start
- [ ] Ruhiges Zeitfenster (während der Übertragung antwortet die App mit 503).
- [ ] Vorher-Zustand: `bash tools/check-webroot.sh` – alles `PASS` (nur lesende Anfragen).
- [ ] Workflow-Eingaben bereit: `confirm=DEPLOY`, `dry_run=false`, `agent_packages=false`.

Erst wenn alles abgehakt ist, folgt Phase B (echter Lauf, Freigabe in `strato-production`).
