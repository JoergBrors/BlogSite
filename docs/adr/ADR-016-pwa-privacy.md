# ADR-016 – PWA und Datenschutz

Status: Verbindlich / akzeptiert
Datum: 2026-12-17
Priorität: P0

## Kontext

BlogSite benötigt eine schnelle, adaptive und Apple-inspirierte Weboberfläche für Desktop und mobile PWA.

## Entscheidung (MUSS)

Nur zuvor erfolgreich gecachte öffentliche Inhalte offline verfügbar machen; Offline-Status sichtbar und Navigation funktionsfähig. Admin, Entwürfe, Zugangsdaten, private Anhänge und private Daten niemals im Service-Worker-Cache.

## Abnahme

Cache Storage online/offline nach öffentlichen und privaten Zugriffen prüfen; keine privaten Routen in Cache-Allowlist.

## Konsequenzen

Abweichungen erfordern eine ausdrücklich genehmigte Folge-ADR; Abnahme vor Freigabe dokumentieren.

Rechtlicher Rahmen: [ADR Design-IP und Legal Compliance](ADR-Design-IP-and-Legal-Compliance.md) hat bei Konflikten Vorrang.

## Umsetzungsstand: Offline-Hinweis und Firefox-Test

- **Lücke gefunden:** Der Offline-Hinweis hing nur an `navigator.onLine`. Ist der Server nicht erreichbar, der Browser aber „online“ (Serverausfall, Captive Portal, instabile Verbindung), wurde die gespeicherte Seite ohne Hinweis angezeigt. Das verletzte „Offline-Status sichtbar“.
- **Behebung:** Zusätzlich prüft eine kleine Anfrage `GET /api/public/ping` (204, `no-store`, vom Service Worker nie angefasst, ohne Cookies) die Erreichbarkeit: nach dem Laden (verzögert, damit LCP/INP unberührt bleiben), bei `online` und wenn der Tab wieder sichtbar wird. Der Hinweis erscheint, wenn `navigator.onLine` false ist **oder** die Probe scheitert.
- **Firefox-Test:** Playwright-Firefox wendet `setOffline` nicht auf Service-Worker-Anfragen an. `tests/e2e/smoke.mjs` beendet deshalb in Firefox einen eigenen Testserver (Port 8773, nur Listener dieses Ports) und prüft echtes Offline-Verhalten: gespeicherter Artikel lesbar, Hinweis sichtbar, nicht gespeicherte Seite zeigt die Offline-Seite, private Seite wird nicht aus dem Cache geliefert. Chromium und WebKit nutzen weiter `setOffline`. Alle drei Browser bestehen.
- **Messung nach der Änderung (Edge, Labor):** LCP 84 ms, ungedrosselt; gedrosselt 916 ms; INP 136 ms (Grenzen 2500 ms bzw. 200 ms).
- **Nicht geprüft:** echtes Firefox-Verhalten auf Endgeräten (Flugmodus, Captive Portal), Safari/iOS.

## Ergänzung: Netz zuerst für vorab gecachte Oberflächen-Dateien

Skripte und Styles aus der Vorab-Cache-Liste werden netzwerk-zuerst geladen und nur offline aus dem Cache bedient, damit geänderte Oberflächen sofort wirken (zuvor lieferte der Worker bis zum Worker-Wechsel veraltete Dateien). Inhalt und Umfang der Allowlist bleiben unverändert.
