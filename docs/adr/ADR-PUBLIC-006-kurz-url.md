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

## Ergänzung: Verwaltung im großen Maßstab (~2 Mio. Links) und Erhalt alter Links
- **Alte Kurzlinks bleiben immer erhalten.** `GET /{code}` löst stets aus der eigenen Datenbank auf (`LocalShortLinks`), unabhängig von `SHORTLINK_PROVIDER` (auch bei `http` und `off`) und unabhängig von `SHORTLINK_BASE_URL`. Es gibt keinen Löschweg (weder im Code noch in Migrationen); Links werden nur deaktiviert und können wieder aktiviert werden. Test: `testOldLinksSurviveProviderChangeAndAreNeverDeleted`.
- Einstellungen `SHORTLINK_PROVIDER`, `SHORTLINK_BASE_URL`, `SHORTLINK_ENDPOINT`, `SHORTLINK_API_KEY` sind im Management Center (Einstellungen, Gruppe „Kurz-URL“) änderbar; der Schlüssel wird nie angezeigt.
- Migration 051: Code als `ascii_bin`, Index `(key_id, created_at, code)` zum Blättern, Präfix-Index auf `target(191)`, FULLTEXT auf `target`.
- Verwaltung (`ShortLinkAdmin`): Blättern per Cursor (kein OFFSET, keine `COUNT(*)`), Suche nach Code/Kurzadresse (Primärschlüssel), Adress-Anfang `https://…` (Index), Wörtern der Ziel-Adresse (FULLTEXT, Abbruch nach 3 s bei zu allgemeinen Begriffen). Aktionen: kopieren, aktivieren/deaktivieren, Sammelaktion (höchstens 100).
- Messung auf MariaDB 12.3 mit 2 Mio. Links: Liste/Seite 3 ms, Code 1 ms, Adress-Anfang 7 ms, spezifische Wortsuche ≤ 3 s (sehr allgemeine Wörter werden abgebrochen), Migration 051 auf 2 Mio. Zeilen ≈ 80 s (einmalig; Wartungsfenster, Deploy-Sperre ist aktiv).
- Teilen und Abo-Mails nutzen die Kurzlinks bereits (alle öffentlichen Artikel-/Recherche-Adressen); Token-Links (Bestätigen/Abmelden) und private Workspace-Adressen werden bewusst nicht gekürzt.

## Ergänzung: Kurzlinks für Abschnitte und Zitate; öffentliche Schreibwege
- Abschnitt-Link, Zitat und „Teilen“ im Browser holen einen Kurzlink über `POST /api/teilen/kurzlink` (ohne Anmeldung). Zulässig sind nur Adressen veröffentlichter Artikel dieser Seite (`/blog|outside|recherche/{slug}`), optional mit Textfragment `#:~:text=…` (nur percent-kodierte Zeichen, höchstens 2 × 900). Same-Origin, höchstens 30 Anfragen/Minute und Aufrufer, ohne Cookies. Bei jedem Fehler bleibt der lange Link. Das markierte Textfragment wird als Teil der Zieladresse gespeichert (Datenschutzerklärung ergänzt).
- Fehlerbehebung: `App::publicWrite()` erlaubt die öffentlichen Schreibwege ausdrücklich (POST `/abonnieren`, `/abo/bestaetigen`, `/abo/abmelden`, `/api/shortlinks`, `/api/teilen/kurzlink`; DELETE `/api/shortlinks/{code}`). Zuvor lieferten diese Aufrufe `405`; die Abo-Formulare und die Kurz-URL-API waren dadurch auf dem Server nicht benutzbar.
