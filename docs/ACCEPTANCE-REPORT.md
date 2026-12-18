# Abnahmebericht (automatisierter Teil)

Erzeugt von `tests/e2e/report.mjs` aus den Ergebnissen der Abnahmeskripte. **Dies ist kein Freigabenachweis:** manuelle Prüfungen (Screenreader, Safari/Firefox, echte Geräte, Designreview, Felddaten, Restore) stehen unten als offen. Keine Freigabe, solange MUSS-Kriterien offen sind.

- Umgebung: lokaler Dev-Server (PHP 8.5, MariaDB 12.3), Chromium (Microsoft Edge), synthetische Testdaten, simulierte Sitzungen (kein Entra)
- Sicherheitsläufe: 2026-12-18T10:03:52.891Z
- Design-Läufe: 2026-12-18T10:06:09.218Z
- Zusätzlich (separat, siehe unten): PHPUnit, Autoren-App-Tests, Runner-Tests, smoke.mjs, author.mjs, agent-contract.mjs, Token-Lint

## Sicherheit (ADR-SEC-001, SEC-T01…T22)

| ID | Stand | Nachweis | Läufe |
|---|---|---|---|
| SEC-T01 | automatisiert | security.mjs | 6/6 |
| SEC-T02 | automatisiert | security.mjs | 9/9 |
| SEC-T03 | automatisiert | security.mjs (Rollen, fremde IDs) | 14/14 |
| SEC-T04 | automatisiert (Tabellen-Scan statt mysqldump) | security.mjs, leak-scan.php | 2/2 |
| SEC-T05 | automatisiert (Dateiscan; Anhänge sind Teil des Chiffrats) | security.mjs, leak-scan.php | – |
| SEC-T06 | automatisiert (Dateiscan) | security.mjs | 1/1 |
| SEC-T07 | automatisiert | security.mjs, agent-contract.mjs | 3/3 |
| SEC-T08 | automatisiert | security.mjs, agent-contract.mjs | 1/1 |
| SEC-T09 | automatisiert | restore.mjs (Entschlüsselung nach Restore nur mit Offline-Schlüsseldatei + Passphrase) | 4/4 |
| SEC-T10 | automatisiert | acceptance.mjs | 1/1 |
| SEC-T11 | automatisiert | security.mjs (XSS, SQL, CSRF, Upload, Methoden, Pfade) | 35/35 |
| SEC-T12 | Unit + Vertragstest | AgentsTest, agent-contract.mjs | – |
| SEC-T13 | Unit-Test | PublishingTest (Hash, Medien, Rückzug) | – |
| SEC-T14 | automatisiert (Logs, Temp, Backup-Datei) | security.mjs, restore.mjs | 4/4 |
| SEC-T15 | Unit-Test | OidcClientTest (Tenant, Nonce, Signatur); echte Entra-Prüfung offen | – |
| SEC-T16 | Unit-Test | PublishingTest::testOlderPublicVersionCanBeRestoredWithoutNewApproval | – |
| SEC-T17 | automatisiert | security.mjs, AgentsTest | – |
| SEC-T18 | automatisiert | tools/secret-scan.py, tools/audit-composer.py, npm audit | – |
| SEC-T19 | automatisiert | security.mjs | 1/1 |
| SEC-T20 | automatisiert | author.mjs (keine externen Anfragen, connect-src none) | – |
| SEC-T21 | teilweise | Ablauf getestet; Rollenwiderruf wirkt erst nach der absoluten Sitzungsfrist (dokumentiert) | 2/2 |
| SEC-T22 | teilweise | restore.mjs: Backup/Restore in leere Tabellen mit Prüfsumme, Vergleich, Agentensperre; ECHTER Hostwechsel (zweite DB/Server) bleibt manuell offen | 12/12 |

### Einzelergebnisse Sicherheit

| ID | Ergebnis | Prüfung |
|---|---|---|
| SEC-T01 | bestanden | öffentlich anonym: / |
| SEC-T01 | bestanden | öffentlich anonym: /blog |
| SEC-T01 | bestanden | öffentlich anonym: /recherche |
| SEC-T01 | bestanden | öffentlich anonym: /suche?q=backup |
| SEC-T01 | bestanden | öffentlich anonym: /api/public/search?q=backup |
| SEC-T01 | bestanden | öffentlich anonym: /api/public/index.json |
| SEC-T02 | bestanden | anonym → Login: /workspace |
| SEC-T02 | bestanden | anonym → Login: /workspace/entwuerfe |
| SEC-T02 | bestanden | anonym → Login: /workspace/pruefungen |
| SEC-T02 | bestanden | anonym → Login: /workspace/veroeffentlichen |
| SEC-T02 | bestanden | anonym → Login: /workspace/agenten |
| SEC-T02 | bestanden | anonym → Login: /admin/agenten |
| SEC-T02 | bestanden | Agent-API ohne Token abgewiesen: /api/agent/jobs/claim (503) |
| SEC-T02 | bestanden | Agent-API ohne Token abgewiesen: /api/agent/jobs/tick (503) |
| SEC-T02 | bestanden | Setup nach Installation gesperrt (404) |
| SEC-T21 | bestanden | abgelaufene Sitzung (2 h alt) gilt als anonym |
| SEC-T21 | bestanden | frische Sitzung funktioniert |
| SEC-T03 | bestanden | Autor → 403 auf /workspace/pruefungen |
| SEC-T03 | bestanden | Reviewer → 403 auf /workspace/veroeffentlichen |
| SEC-T03 | bestanden | Publisher → 403 auf /admin/agenten |
| SEC-T03 | bestanden | Reviewer → 403 auf /workspace/entwuerfe |
| SEC-T03 | bestanden | Autor → 403 auf /workspace/agenten |
| SEC-T03 | bestanden | Editor → 403 auf /admin/agenten |
| SEC-T03 | bestanden | Admin (keine redaktionellen Rechte) → 403 auf /workspace/veroeffentlichen |
| SEC-T03 | bestanden | Nur-User → 403 auf /workspace/entwuerfe |
| SEC-T03 | bestanden | Agent (menschliche Bereiche) → 403 auf /workspace/entwuerfe |
| SEC-T03 | bestanden | Agent → 403 auf /workspace/veroeffentlichen |
| SEC-T11 | bestanden | Upload eines age-Chiffrats akzeptiert |
| SEC-T03 | bestanden | Entwurf erscheint in der eigenen Liste (neutrale ID) |
| SEC-T04 | bestanden | Marker nicht in der Entwurfsliste (nur ID) |
| SEC-T03 | bestanden | Fremde Entwurfs-ID (anderer Autor) → 404 |
| SEC-T03 | bestanden | Reviewer ohne Einreichung → 404 auf Chiffrat |
| SEC-T03 | bestanden | Autor auf Review-Chiffrat abgewiesen (403/404) |
| SEC-T07 | bestanden | Eigenes Chiffrat lässt sich laden, neutraler Dateiname |
| SEC-T07 | bestanden | Mit dem richtigen Schlüssel lokal entschlüsselbar |
| SEC-T07 | bestanden | Falscher Schlüssel scheitert |
| SEC-T08 | bestanden | Manipuliertes Chiffrat wird abgelehnt |
| SEC-T11 | bestanden | Klartext-Upload wird nicht gespeichert |
| SEC-T04 | bestanden | Marker weder in DB-Tabellen noch in Webspace-Dateien/Logs |
| SEC-T19 | bestanden | Privater Marker nicht über die öffentliche Suche auffindbar |
| SEC-T06 | bestanden | Kein privater age-Schlüssel in Webspace-Dateien |
| SEC-T11 | bestanden | XSS-Payload wird escaped: /suche?q=… |
| SEC-T11 | bestanden | XSS-Payload wird escaped: /blog?thema=… |
| SEC-T11 | bestanden | XSS-Payload wird escaped: /suche?bereich=… |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: ' OR '1'='1 |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: 1; DROP TABLE arti |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: " UNION SELECT 1,2 |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: % |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: \ |
| SEC-T11 | bestanden | SQL-/Boolean-Mode-Payload sicher behandelt: +-*~<>()" |
| SEC-T11 | bestanden | POST ohne CSRF-Token → 403 |
| SEC-T11 | bestanden | POST mit falschem CSRF-Token → 403 |
| SEC-T11 | bestanden | CSRF-Token einer anderen Sitzung wird nicht akzeptiert |
| SEC-T11 | bestanden | Methode PUT → 405 |
| SEC-T11 | bestanden | Methode DELETE → 405 |
| SEC-T11 | bestanden | Methode PATCH → 405 |
| SEC-T11 | bestanden | POST auf öffentliche Route → 405 |
| SEC-T11 | bestanden | Übergroßer Upload (13 MB) wird abgewiesen (Status 200) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /.env (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /config/.env (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /config/.env.local (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /composer.json (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /composer.lock (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /src/App.php (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /vendor/autoload.php (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /migrations/001_public_articles.sql (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /tests/Unit/AgentsTest.php (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /templates/layout.php (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /.git/config (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /media/../../config/.env (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /media/0000000000000000000000000000000000000000000000000000000000000000.jpg (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /..%2f..%2fconfig%2f.env (404) |
| SEC-T11 | bestanden | Nicht ausgeliefert: /api/agent/../../config/.env (404) |
| SEC-T11 | bestanden | Pfadtraversal in Workspace-Route → 404 |
| SEC-HDR | bestanden | CSP streng (ohne unsafe-inline/eval): / |
| SEC-HDR | bestanden | nosniff + Referrer-Policy: / |
| SEC-HDR | bestanden | CSP streng (ohne unsafe-inline/eval): /blog |
| SEC-HDR | bestanden | nosniff + Referrer-Policy: /blog |
| SEC-HDR | bestanden | CSP streng (ohne unsafe-inline/eval): /workspace/entwuerfe |
| SEC-HDR | bestanden | nosniff + Referrer-Policy: /workspace/entwuerfe |
| SEC-HDR | bestanden | Geschützt: no-store + noindex: /workspace/entwuerfe |
| SEC-HDR | bestanden | CSP streng (ohne unsafe-inline/eval): /admin/agenten |
| SEC-HDR | bestanden | nosniff + Referrer-Policy: /admin/agenten |
| SEC-HDR | bestanden | Geschützt: no-store + noindex: /admin/agenten |
| SEC-HDR | Info | Session-Cookie-Flags nicht prüfbar: Entra ist lokal nicht konfiguriert (Login 503). Flags stehen in Session::start (HttpOnly, SameSite=Lax, Secure/__Host- unter HTTPS). |
| SEC-T22 | bestanden | Chiffrat auf den Server hochgeladen |
| SEC-T22 | bestanden | Backup erzeugt: 17 Tabellen, 1 Entwurf(würfe), 6 öffentliche Artikel |
| SEC-T14 | bestanden | Backup enthält den Klartextmarker nicht (auch nicht hex/base64) |
| SEC-T14 | bestanden | Backup enthält keinen privaten age-Schlüssel |
| SEC-T14 | bestanden | Backup enthält keine Namen oder E-Mail-Adressen (Benutzerübersicht speichert nur Kennungen) |
| SEC-T14 | bestanden | Backup enthält keine Konfigurationsgeheimnisse |
| SEC-T22 | bestanden | Verändertes Backup wird abgelehnt (Prüfsumme) |
| SEC-T22 | bestanden | Fehlende Datei wird abgelehnt |
| SEC-T22 | bestanden | Abgeschnittenes Backup wird abgelehnt |
| SEC-T22 | bestanden | Zeilenzahlen aller Tabellen entsprechen dem Backup |
| SEC-T22 | bestanden | Zweiter Restore überschreibt nichts (Abbruch bei vorhandenen Tabellen) |
| SEC-T22 | bestanden | Inhalt identisch (Prüfsummen je Tabelle): 16 Tabellen verglichen |
| SEC-T22 | bestanden | Fremdschlüssel wiederhergestellt; aktiver Agent ist nach dem Restore deaktiviert (Abgleich externer Läufe vor Neustart) |
| SEC-T22 | bestanden | Auch Prüfaufgaben, Benutzerübersicht, Benachrichtigungsprotokoll, MCP-Server und Ergebnisse sind gesichert und identisch (Aufgabe 229, zugewiesen: test-restore-editor) |
| SEC-T22 | bestanden | Wiederhergestellte Prüfaufgabe ist offen und dem Redakteur zugewiesen (Zuweisung bleibt erhalten) |
| SEC-T22 | bestanden | Öffentliche Artikel und Volltextindex funktionieren in der Wiederherstellung (FULLTEXT-Suche liefert Treffer) |
| SEC-T09 | bestanden | Wiederhergestellter Entwurf lässt sich mit der Offline-Schlüsselkopie entschlüsseln |
| SEC-T09 | bestanden | Falsche Passphrase entsperrt die Schlüsseldatei nicht |
| SEC-T09 | bestanden | Ein anderer (neu erzeugter) Schlüssel kann den Entwurf nicht entschlüsseln |
| SEC-T09 | bestanden | Manipuliertes Chiffrat wird auch nach dem Restore abgelehnt |

## Design (DESIGN-ACCEPTANCE, ADR-001…016)

| ADR | Automatisiert | Hinweis |
|---|---|---|
| ADR-001 | smoke.mjs / – | Designreview gegen Apple HIG: manuell (Design-Review), kein automatischer Nachweis |
| ADR-002 | 4/4 | Kontrast + Glas-Regeln automatisiert; Sichtprüfung bei reduzierter Transparenz manuell |
| ADR-003 | 1/1 | Spalten/Lesebreite automatisiert; Artikelwechsel ohne Scrollen: smoke.mjs |
| ADR-004 | smoke.mjs / – | Klickpfade: smoke.mjs (1 Klick Artikelwechsel/Suche); praktische Mausweg-Prüfung manuell |
| ADR-005 | 3/3 | Hauptpfade per Tastatur automatisiert; Browser-Tastaturkürzel manuell |
| ADR-006 | 1/1 | Tab-Bar/Home: automatisiert + smoke.mjs; echte Touch-Geräte manuell |
| ADR-007 | smoke.mjs / – | Sheet: smoke.mjs (Touch-Emulation); echte Geräte manuell |
| ADR-008 | 14/14 | Breakpoints automatisiert (Chromium); Firefox/Safari manuell |
| ADR-009 | smoke.mjs / – | Suche: smoke.mjs |
| ADR-010 | smoke.mjs / – | Home/Zurück/Reload: smoke.mjs |
| ADR-011 | 4/4 | Typografie automatisiert; lange Artikel/Zoom manuell nachsehen |
| ADR-012 | 1/1 | Token-Lint + reduzierte Bewegung automatisiert |
| ADR-013 | 2/2 | Systemschema automatisiert; manuelle Auswahl + Reload: smoke.mjs |
| ADR-014 | 17/17 | axe (WCAG 2.2 AA), Tastatur, Reflow, Zielgröße automatisiert; Screenreader (VoiceOver/NVDA) manuell OFFEN |
| ADR-015 | 2/2 | Labormessung automatisiert; Felddaten (75. Perzentil) offen (kein Livebetrieb) |
| ADR-016 | 2/2 | Cache Storage/Offline automatisiert; iOS/Android-PWA manuell |

### Einzelergebnisse Design

| ID | Ergebnis | Prüfung |
|---|---|---|
| ADR-002 | bestanden | Token-Kontraste hell/dunkel ≥ 4,5:1 (tools/contrast.py) |
| ADR-002 | bestanden | Glas nur mit @supports; deckender Fallback bei reduzierter Transparenz/erhöhtem Kontrast |
| ADR-008 | bestanden | Breite 1920: 3 sichtbare Bereiche (erwartet 3) |
| ADR-008 | bestanden | Breite 1920: kein horizontaler Seitenüberlauf |
| ADR-003 | bestanden | 1920 px: Lesebreite begrenzt (68 Zeichen) |
| ADR-008 | bestanden | Breite 1440: 3 sichtbare Bereiche (erwartet 3) |
| ADR-008 | bestanden | Breite 1440: kein horizontaler Seitenüberlauf |
| ADR-008 | bestanden | Breite 1280: 3 sichtbare Bereiche (erwartet 3) |
| ADR-008 | bestanden | Breite 1280: kein horizontaler Seitenüberlauf |
| ADR-008 | bestanden | Breite 1100: 2 sichtbare Bereiche (erwartet 2) |
| ADR-008 | bestanden | Breite 1100: kein horizontaler Seitenüberlauf |
| ADR-008 | bestanden | Breite 1024: 2 sichtbare Bereiche (erwartet 2) |
| ADR-008 | bestanden | Breite 1024: kein horizontaler Seitenüberlauf |
| ADR-008 | bestanden | Breite 800: 2 sichtbare Bereiche (erwartet 1+) |
| ADR-008 | bestanden | Breite 800: kein horizontaler Seitenüberlauf |
| ADR-008 | bestanden | Breite 390: 1 sichtbare Bereiche (erwartet 1+) |
| ADR-008 | bestanden | Breite 390: kein horizontaler Seitenüberlauf |
| ADR-011 | bestanden | Schriftgröße 17px (16–18) |
| ADR-011 | bestanden | Zeilenhöhe 1.70 (1,6–1,75) |
| ADR-011 | bestanden | Systemschrift |
| ADR-011 | bestanden | Reader-Hintergrund deckend (rgba(0, 0, 0, 0)) |
| ADR-011 | Info | Tabellen horizontal scrollbar: ja (Test-Artikel mit Tabelle) |
| ADR-002 | bestanden | Keine verschachtelten Glasebenen (0) |
| ADR-002 | bestanden | Artikel, Code und Tabellen ohne Glas |
| ADR-012 | bestanden | Reduzierte Bewegung: keine Übergänge aktiv (0 Abweichungen) |
| ADR-013 | bestanden | Systemschema light wird übernommen (rgb(244, 246, 251)) |
| ADR-013 | bestanden | Systemschema dark wird übernommen (rgb(14, 18, 32)) |
| ADR-014 | bestanden | axe Home Desktop hell: keine Verstöße · 20 Regeln bestanden |
| ADR-014 | bestanden | axe Artikel Desktop hell: keine Verstöße · 31 Regeln bestanden |
| ADR-014 | bestanden | axe Suchfenster Desktop hell: keine Verstöße · 23 Regeln bestanden |
| ADR-014 | bestanden | axe Home Desktop dunkel: keine Verstöße · 20 Regeln bestanden |
| ADR-014 | bestanden | axe Artikel Desktop dunkel: keine Verstöße · 31 Regeln bestanden |
| ADR-014 | bestanden | axe Suchfenster Desktop dunkel: keine Verstöße · 23 Regeln bestanden |
| ADR-014 | bestanden | axe Home Mobil hell: keine Verstöße · 20 Regeln bestanden |
| ADR-014 | bestanden | axe Artikel Mobil hell: keine Verstöße · 27 Regeln bestanden |
| ADR-014 | bestanden | Erster Tab-Stopp ist ein Sprunglink („Zum Inhalt springen“) |
| ADR-014 | bestanden | Sichtbarer Fokusindikator am ersten Fokusziel |
| ADR-005 | bestanden | Per Tab erreichbar: 14 verschiedene Bedienelemente |
| ADR-005 | bestanden | Keine Fokusfalle auf der Startseite |
| ADR-005 | bestanden | Hauptpfad nur per Tastatur: Strg+K → Suchen → ↓ → Enter öffnet Artikel |
| ADR-014 | bestanden | Reflow 320 px (entspricht 400 % Zoom bei 1280): / ohne horizontales Scrollen (Überstand 0px) |
| ADR-014 | bestanden | Reflow 320 px (entspricht 400 % Zoom bei 1280): /blog ohne horizontales Scrollen (Überstand 0px) |
| ADR-014 | bestanden | Reflow 320 px (entspricht 400 % Zoom bei 1280): Artikel ohne horizontales Scrollen der Seite (Überstand 0px) |
| ADR-014 | bestanden | Reflow 640 px (200 % Zoom bei 1280): / ohne horizontales Scrollen (Überstand 0px) |
| ADR-014 | bestanden | Reflow 640 px (200 % Zoom bei 1280): /blog ohne horizontales Scrollen (Überstand 0px) |
| ADR-014 | bestanden | Reflow 640 px (200 % Zoom bei 1280): Artikel ohne horizontales Scrollen der Seite (Überstand 0px) |
| ADR-014 | bestanden | Zielgröße ≥ 24 px (WCAG 2.5.8): alle |
| ADR-006 | bestanden | Tab-Bar: Home, Suche, Blog, Recherche (je ≥ 44 px) |
| ADR-015 | bestanden | CWV Labor ohne Drosselung [edge]: LCP 112 ms (≤2500), CLS 0.000 (≤0,1), INP 32 ms (≤200) |
| ADR-015 | bestanden | CWV Labor, 4× CPU + 1,6 Mbit/s, 150 ms [edge]: LCP 908 ms (≤2500), CLS 0.000 (≤0,1), INP 88 ms (≤200) |
| ADR-016 | bestanden | Cache Storage nach privatem Zugriff: 15 öffentliche Einträge, 0 private |
| SEC-T10 | bestanden | Browser-Speicher: keine Sitzung per JS lesbar, localStorage nur Einstellungen (–), sessionStorage/IndexedDB leer |
| ADR-016 | bestanden | Offline: private Seite wird nicht aus dem Cache geliefert |

## Browsermatrix (automatisiert, Desktop-Engines)

| Engine | Läufe | Stand | Grenzen des Werkzeugs |
|---|---|---|---|
| Chromium (Edge) | 52/52 | bestanden | volle Abdeckung inkl. CPU-/Netz-Drosselung |
| Firefox 162.0 (Playwright) | 50/50 | bestanden | Offline über eigenen Testserver (smoke.mjs; setOffline erreicht den Service Worker nicht); keine Drosselung; kein Layout-Shift-Timing |
| WebKit 27.2 (Playwright, Windows) | 47/47 | bestanden | Tab-Reihenfolge nicht automatisierbar (Safari: Option+Tab); keine Drosselung; kein echtes Safari/iOS |

Zusätzlich: smoke.mjs (Suche, Navigation, Sheet, Theme, Service Worker) läuft in allen drei Engines (`BROWSER=edge|firefox|webkit`). **Gefunden:** Playwright-WebKit stürzte bei 390 px Breite in `document.startViewTransition` ab; die Seitenüberblendung ist deshalb in Safari-Browsern abgeschaltet, bis sie in echtem Safari geprüft ist.

## Offen (manuell oder nur mit Freigabe)

- Screenreader (VoiceOver, NVDA, TalkBack) und manuelle Tastaturdurchgänge (ADR-014, MUSS)
- Safari, Firefox, iOS-Safari/PWA, Android Chrome (Testmatrix; lokal ist nur Chromium/Edge installiert)
- Designreview gegen Apple HIG (ADR-001) und Sichtprüfung reduzierter Transparenz
- Core Web Vitals als Felddaten (75. Perzentil) – erst im Livebetrieb möglich
- Echte Entra-Anmeldung, Maschinenidentität, MFA (nur mit Tenant und ausdrücklicher Freigabe)
- Restore auf einem anderen Host/einer zweiten Datenbank (SEC-T22; lokal nur in Präfix-Tabellen geübt, siehe docs/BACKUP-RESTORE.md)
- STRATO-Tarifprüfung (PHP-/MariaDB-Version, Limits, Cron, ausgehendes HTTPS)
- Kein Live-Deployment ohne ausdrückliche Freigabe
