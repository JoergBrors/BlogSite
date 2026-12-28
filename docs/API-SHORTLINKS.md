# Kurz-URL-API

Kurzadressen wie `https://brors.org/au38we8f`. Die Website nutzt für eigene Artikel und E-Mails dieselbe Schnittstelle wie externe Systeme (ADR-PUBLIC-006). Der Dienst ist austauschbar.

## Zugang
- API-Schlüssel legt ein Administrator unter **Admin → Kurz-URL** an. Der Schlüssel (`slk_` + 48 Hexzeichen) wird nur einmal angezeigt; gespeichert wird nur sein SHA-256.
- Jede Anfrage: `Authorization: Bearer slk_…`. Kein Cookie, kein CORS (Aufruf nur von Servern, nicht aus Browser-Seiten).
- Pro Schlüssel gilt ein Tageslimit neuer Links (Standard 200, einstellbar bis 5000). Allgemein: 120 Anfragen je Minute und Absender.
- Ziele müssen `https://` verwenden, ohne Zugangsdaten in der Adresse, ohne IP-Adresse oder `localhost` als Host, höchstens 2000 Zeichen.

## Endpunkte
Basis: `https://<deine-domain>`. Antworten sind JSON (`Cache-Control: no-store`).

### `POST /api/shortlinks` – Kurzlink anlegen
```json
{ "url": "https://example.org/langer/pfad?a=1", "code": "optional1", "expiresAt": "2027-06-30T00:00:00Z" }
```
- `url` (Pflicht). `code` (optional, genau 8 Zeichen `a–z0–9` mit mindestens einer Ziffer; ohne Angabe wird er zufällig erzeugt). `expiresAt` (optional, ISO 8601, in der Zukunft, höchstens 5 Jahre).
- Dasselbe Ziel desselben Schlüssels ergibt denselben Code (idempotent).
- `201` neu angelegt, `200` bestehender Link:
```json
{ "code": "au38we8f", "short": "https://brors.org/au38we8f", "url": "https://example.org/langer/pfad?a=1" }
```

### `GET /api/shortlinks/{code}` – Angaben (nur eigene Links)
`200`: `{ "code", "url", "hits", "createdAt", "expiresAt", "active", "short" }`. Der Trefferzähler ist die einzige Statistik; es gibt keine IP, keinen Referer, keinen User-Agent.

### `DELETE /api/shortlinks/{code}` – Link deaktivieren (nur eigene Links)
`200`: `{ "code": "…", "active": false }`.

### Aufruf einer Kurzadresse
`GET /{code}` leitet mit `302` zum Ziel weiter (`Cache-Control: no-store`, `Referrer-Policy: no-referrer`). Unbekannte, abgelaufene oder deaktivierte Codes ergeben `404`. Ausgeliefert werden Codes mit genau 8 Zeichen und mindestens einer Ziffer (so kollidieren sie nie mit Seitennamen wie `download`). Eigene `code`-Werte müssen deshalb 8 Zeichen lang sein und eine Ziffer enthalten, sonst lehnt die API sie mit `422` ab.

## Fehler
| Status | `error` | Bedeutung |
|---|---|---|
| 400 | `invalid_request` | kein JSON oder `url` fehlt |
| 401 | `unauthorized` | Schlüssel fehlt, falsch oder widerrufen |
| 404 | `not_found` | Code unbekannt oder nicht dein Link |
| 405 | `method_not_allowed` | Methode oder Pfad nicht unterstützt |
| 413 | `too_large` | Anfrage größer als 4096 Byte |
| 422 | `invalid_value` | Ziel/Code/Ablauf ungültig oder Code vergeben |
| 429 | `rate_limited` | Tageslimit oder Anfragegrenze erreicht |

## Beispiel
```sh
curl -sS -X POST https://brors.org/api/shortlinks \
  -H "Authorization: Bearer $SHORTLINK_KEY" -H "Content-Type: application/json" \
  -d '{"url":"https://example.org/artikel"}'
```

## Dienst tauschen (Betrieb)
Einstellung in der Serverkonfiguration (`.env`):
| Variable | Wirkung |
|---|---|
| `SHORTLINK_PROVIDER` | `local` (Standard, eigene Datenbank), `http` (anderer Dienst mit **derselben API**), `off` (nur lange Adressen) |
| `SHORTLINK_BASE_URL` | Basis der Kurzadressen (Standard `APP_URL`) |
| `SHORTLINK_ENDPOINT`, `SHORTLINK_API_KEY` | nur bei `http`: Adresse (https) und Schlüssel des entfernten Dienstes |

Interne Aufrufer nutzen ausschließlich `ShortLinkProvider` (`src/ShortLinks/`); `LocalShortLinks` und `HttpShortLinks` sprechen denselben Vertrag. Fällt der Dienst aus, bleibt die lange Adresse erhalten (Kürzen ist nie Voraussetzung).
