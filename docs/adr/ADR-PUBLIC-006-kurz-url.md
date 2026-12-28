# ADR-PUBLIC-006: Kurz-URL-Dienst (austauschbar, mit API)

Status: angenommen (ausdrücklich vom Betreiber beauftragt)

## Kontext
Der Betreiber will kurze Adressen wie `https://brors.org/au38we8f` für Artikel und E-Mails und eine API, über die auch externe Systeme Kurzlinks anlegen. Die Website selbst soll dieselbe Technik nutzen; sie muss austauschbar sein.

## Entscheidung
- Schnittstelle `ShortLinkProvider` (`create`, `resolve`). Umsetzungen: `LocalShortLinks` (eigene Datenbank, Standard) und `HttpShortLinks` (anderer Dienst mit derselben API). Auswahl über `SHORTLINK_PROVIDER` = `local` | `http` | `off`; Ausfall oder `off` heißt: lange Adresse bleibt (Kürzen ist nie Voraussetzung).
- Öffentliche API `POST /api/shortlinks`, `GET|DELETE /api/shortlinks/{code}` mit Bearer-Schlüssel (Beschreibung: [docs/API-SHORTLINKS.md](../API-SHORTLINKS.md)). Schlüssel werden im Admin angelegt, nur als SHA-256 gespeichert, sind je Tag limitiert und widerrufbar. Kein CORS, keine Cookies.
- Weiterleitung `GET /{code}` mit 302, `no-store`, `Referrer-Policy: no-referrer`. Öffentliche Codes: 8 Zeichen `a–z0–9` mit mindestens einer Ziffer (keine Kollision mit Seitennamen).
- Ziele nur `https`, ohne Zugangsdaten, ohne IP/`localhost`, höchstens 2000 Zeichen. Datensparsam: Code, Ziel, Zeitpunkt, Trefferzähler; keine IP, kein Referer, kein User-Agent.
- Interne Nutzung: Teilen-Knopf des Artikels (`data-short-url`) und E-Mail-Abonnements (ADR-PUBLIC-007).

## Tests
`tests/Unit/ShortLinksTest.php` (SQLite im Speicher: Anlegen, Idempotenz, unsichere Ziele, Ablauf, Eigentum, API-Fehlerfälle, Limit, HTTP-Anbieter).
