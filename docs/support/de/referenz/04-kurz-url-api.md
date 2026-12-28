# Kurz-URL-API

Kurzadressen wie `https://brors.org/au38we8f` kürzen lange Adressen. BlogSite nutzt dafür dieselbe Schnittstelle wie externe Systeme; der Dienst ist austauschbar. Kurzlinks erstellst du im Management Center unter **Kurz-URL** oder per API.

## Zugang

- API-Schlüssel legt ein Administrator im Management Center unter **Kurz-URL** an. Der Schlüssel beginnt mit `slk_` und wird nur einmal angezeigt; BlogSite speichert nur seinen SHA-256-Wert. Schlüssel lassen sich jederzeit widerrufen.
- Jede Anfrage trägt den Header `Authorization: Bearer slk_…`. Es gibt keine Cookies und kein CORS: Aufrufe kommen von Servern, nicht aus Browser-Seiten.
- Je Schlüssel gilt ein Tageslimit neuer Links (Standard 200). Zusätzlich sind 120 Anfragen je Minute und Absender erlaubt.
- Ziele müssen `https://` verwenden, ohne Zugangsdaten, ohne IP-Adresse oder `localhost` als Host, höchstens 2000 Zeichen.

## Kurzlink anlegen

`POST /api/shortlinks` mit JSON:

```
{ "url": "https://example.org/langer/pfad", "code": "optional1", "expiresAt": "2027-06-30T00:00:00Z" }
```

`url` ist Pflicht. `code` ist optional: genau 8 Zeichen aus a–z und 0–9 mit mindestens einer Ziffer; ohne Angabe wird er zufällig erzeugt. `expiresAt` ist optional (ISO 8601, in der Zukunft, höchstens 5 Jahre). Dasselbe Ziel desselben Schlüssels ergibt denselben Code.

Antwort `201` (neu) oder `200` (vorhanden):

```
{ "code": "au38we8f", "short": "https://brors.org/au38we8f", "url": "https://example.org/langer/pfad" }
```

## Angaben abrufen und deaktivieren

- `GET /api/shortlinks/{code}` liefert `code`, `url`, `hits` (Trefferzähler), `createdAt`, `expiresAt`, `active` und `short`. Nur eigene Links.
- `DELETE /api/shortlinks/{code}` deaktiviert den Link. Nur eigene Links.

Der Aufruf einer Kurzadresse (`GET /{code}`) leitet mit `302` zum Ziel weiter. Unbekannte, abgelaufene oder deaktivierte Codes ergeben `404`. Es werden keine IP-Adresse, kein Referrer und kein Browserkennzeichen gespeichert, nur ein Trefferzähler.

## Fehlercodes

| Status | Fehler | Bedeutung |
|---|---|---|
| 400 | invalid_request | kein JSON oder `url` fehlt |
| 401 | unauthorized | Schlüssel fehlt, ist falsch oder widerrufen |
| 404 | not_found | Code unbekannt oder nicht dein Link |
| 405 | method_not_allowed | Methode oder Pfad nicht unterstützt |
| 413 | too_large | Anfrage größer als 4096 Byte |
| 422 | invalid_value | Ziel, Code oder Ablauf ungültig, oder Code vergeben |
| 429 | rate_limited | Tageslimit oder Anfragegrenze erreicht |

## Beispiel

```
curl -sS -X POST https://brors.org/api/shortlinks \
  -H "Authorization: Bearer $SHORTLINK_KEY" \
  -H "Content-Type: application/json" \
  -d '{"url":"https://example.org/artikel"}'
```

## Dienst austauschen (Betrieb)

In `config/.env` wählt `SHORTLINK_PROVIDER` den Dienst: `local` (Standard, eigene Datenbank), `http` (anderer Dienst mit derselben API) oder `off` (nur lange Adressen). `SHORTLINK_BASE_URL` setzt die Basis der Kurzadressen (leer = `APP_URL`). Bei `http` kommen `SHORTLINK_ENDPOINT` (https) und `SHORTLINK_API_KEY` des entfernten Dienstes hinzu. Fällt der Dienst aus, bleibt die lange Adresse erhalten.

## Verwalten im Management Center

Unter **Admin → Kurz-URL** suchst du Kurzlinks nach Code, Kurzadresse, Wörtern der Ziel-Adresse oder dem Anfang einer Adresse (`https://…`). Pro Zeile kopierst du die Kurzadresse, aktivierst oder deaktivierst den Link; mit der Auswahl bearbeitest du bis zu 100 Links auf einmal. Die Liste ist auch bei sehr vielen Links schnell (25 pro Seite, „Weiter“). Dienst, Basis-Adresse und Zugang zu einem fremden Dienst stellst du unter **Einstellungen → Kurz-URL** ein.

Bereits erstellte Kurzlinks bleiben immer erhalten: Sie funktionieren auch nach einem Wechsel des Dienstes weiter und werden nie gelöscht, nur deaktiviert.
