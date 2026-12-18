# Lokaler Webspace-Nachbau (Docker)

Ein Abbild, das sich wie ein STRATO-Webspace verhält: Dateien kommen **nur per SFTP** auf den Webspace, Apache + PHP liefern aus, die Datenbank ist MariaDB, Mails werden abgefangen. Zweck: Release-Paket und Setup-Wizard ausprobieren, ohne etwas zu deployen.

## Start
```powershell
powershell -File docker\up.ps1          # erster Aufruf erzeugt docker\.env (Zufallspasswörter, nicht im Repository)
powershell -File docker\up.ps1 -Down    # anhalten (Daten bleiben)
powershell -File docker\up.ps1 -Reset   # ALLES löschen: Webspace, Datenbank, Zertifikat, Zugangsdaten
```
Voraussetzung: Docker Desktop. Alle Ports sind nur an `127.0.0.1` gebunden.

| Was | Wo |
|---|---|
| Website | https://localhost:8443 (selbstsigniertes Zertifikat, einmal bestätigen) · http://localhost:8080 |
| SFTP | Host `127.0.0.1`, Port `2222`, Benutzer `blogsite`, Passwort in `docker\.env` (`SFTP_PASSWORD`), Ordner `webspace` |
| Datenbank (für den Wizard) | Host `db`, Port `3306`, Name `blogsite`, Benutzer `blogsite`, Passwort in `docker\.env` (`DB_PASSWORD`) |
| Mail-Fang | http://localhost:8025 (jede ausgehende Mail landet hier, nichts geht ins Internet) |

## Ablauf wie beim Hoster
1. Release bauen: `powershell -File tools\build-release.ps1` → Ordner `build\blogsite-<Zeit>\`.
2. Mit einem SFTP-Programm (WinSCP, FileZilla) verbinden und den **Inhalt** dieses Ordners nach `webspace/` laden (`public/`, `src/`, `templates/`, `config/` …). Die Dokumentenwurzel ist `webspace/public`.
3. Bootstrap-Token **lokal** erzeugen (der Webspace hat keine Shell):
   `powershell -File tools\php.ps1 tools\bootstrap-token.php --out=C:\Temp\bootstrap.json --minutes=120`
   Die Datei per SFTP als `webspace/config/bootstrap.json` hochladen, den ausgegebenen Token notieren, die lokale Datei danach löschen.
4. https://localhost:8443/setup öffnen, Token eingeben, Wizard durchlaufen (Schritt 02: Datenbank wie in der Tabelle).
5. Für den Entra-Schritt: APP_URL/Redirect-URI `https://localhost:8443/auth/callback`. Echte Entra-Anmeldung nur nach deiner ausdrücklichen Freigabe.

## Was nachgebildet ist
- Apache mit `.htaccess` (`AllowOverride All`), `mod_rewrite`, Dokumentenwurzel im Unterordner; außerhalb von `public/` wird nichts ausgeliefert.
- PHP 8.3 (änderbar in `docker\.env`: `PHP_VERSION`), Erweiterungen `pdo_mysql`, `mbstring`, `intl`, `gd`, `openssl`, `curl`, `sodium`, `opcache`.
- PHP läuft als **derselbe Benutzer wie der SFTP-Upload** (UID 1001), wie bei Shared Hosting.
- `open_basedir` (nur Webspace und `/tmp`), abgeschaltete Shell-Funktionen (`exec`, `system`, `proc_open` …), 30 s Laufzeit, 256 MB, 32 MB Upload.
- Kein Cron, kein Shell-Zugang für den Benutzer, nur SFTP.
- MariaDB 10.11 (utf8mb4, FULLTEXT), nur im Container-Netz; Host-Port `127.0.0.1:3307` zur Prüfung.
- `mail()` geht über `msmtp` an Mailpit.

## Unterschiede zu STRATO (nicht überbewerten)
Die Limits oben sind **Annahmen**, nicht aus dem STRATO-Vertrag; PHP-/MariaDB-Version, Funktionssperren, `open_basedir`, Cron, ausgehende Verbindungen und FULLTEXT-Verhalten des echten Tarifs können abweichen. Es gibt keine STRATO-Verwaltungsoberfläche, kein echtes DNS/TLS-Zertifikat, keine Last- oder Netzwerkgrenzen. Ein bestandener Test hier ersetzt **nicht** den Test auf dem echten Tarif.

## Sicherheit
- `docker\.env` enthält Testpasswörter und ist gitignoriert; trotzdem keine echten Zugangsdaten hineinschreiben.
- Das selbstsignierte Zertifikat liegt im Volume `certs`, nur für `localhost`.
- Für echte Entra-Tests brauchst du wegen `https://localhost` einen Tenant, der diese Redirect-URI akzeptiert; das ist **kein** Produktivtest.
