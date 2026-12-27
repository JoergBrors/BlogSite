# ADR-SEC-003 – HTTPS am Hosting-Eingang und HSTS
Status: umgesetzt (2026-12-23), Sicherheitsmaßnahme P0; ergänzt ADR-SEC-001, ADR-INFRA-005

## Befund
Vor der Maßnahme lieferten `http://brors.org/` und `http://www.brors.org/` Seiteninhalt (200), und es gab kein HSTS.

## Entscheidung
1. **HTTPS-Pflicht in `public/.htaccess`** (und im Auffangnetz `.htaccess`): Aufrufe ohne HTTPS liefern nie Inhalt, sondern `301` auf `https://`. Als HTTPS gilt `%{HTTPS}=on` oder der Proxy-Header `X-Forwarded-Proto: https` (die App verlässt sich ohnehin auf `HTTPS=on`; damit entsteht hinter dem Proxy keine Redirect-Schleife).
2. **Fester Host:** `brors.org` und `www.brors.org` behalten ihren Namen; jeder andere Host-Header wird auf `https://brors.org` umgeleitet (kein offener Redirect über den Host-Header). Weitere Aliase müssen bewusst in die Regel aufgenommen werden.
3. **HSTS** (`Strict-Transport-Security: max-age=7776000`) per `Header always set`, nur über HTTPS, damit auch auf Redirects, Login-Weiterleitungen und Fehlerseiten. **Ohne** `includeSubDomains` und `preload`, bis alle Subdomains geprüft sind. Stufenplan: 7 Tage (2026-12-23), **90 Tage (2026-12-27, aktuell)**, danach bei weiterhin unauffälligem Betrieb ein Jahr (31536000).
4. Der Entwicklungsserver (`php -S`, Cloudflare-Tunnel) nutzt keine `.htaccess` und ist nicht betroffen.

## Tests
`tests/e2e/htaccess.sh` (Wegwerf-Apache in Docker, beide Dokumentenwurzel-Varianten): HTTP → 301 mit Pfad und Query für beide Hosts, fremder Host → fester Host, gesperrte Pfade liefern über HTTP nur den Redirect, mit `X-Forwarded-Proto: https` kein Redirect und HSTS auf Datei, `index.php`, 404 und 403, kein HSTS über HTTP, kein `includeSubDomains`.

## Noch offen / bewusst nicht Teil dieser Änderung
- Dokumentenwurzel: Die Domain zeigt auf `public/` (von außen gemessen und in [docs/HOSTING-WEBROOT.md](../HOSTING-WEBROOT.md) dokumentiert, Prüfskript `tools/check-webroot.sh`); die Root-`.htaccess` bleibt nur Auffangnetz. Offen: Bestätigung der STRATO-Einstellung selbst im Kundenbereich.
- `includeSubDomains`/Preload erst nach Prüfung aller Subdomains.
