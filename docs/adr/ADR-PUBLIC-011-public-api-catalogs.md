# ADR-PUBLIC-011 – Öffentliche Artikel-API erweitert und öffentliche Catalogs

Status: angenommen (lokal umgesetzt, nicht deployt)

## Entscheidung
- **Artikel:** `GET /api/public/posts/{area}/{slug}` liefert einen Artikel mit `canonical_url`, `content_language`, `author` (nur Anzeigename), `updated_at`, `checked_at`, `version`, `content_hash` (SHA-256 des Markdown), `topics`, `sources`, `truncated`/`content_truncated`, `content_url` und `text` (REST bis 200.000, MCP bis 20.000 Zeichen). Namen bleiben snake_case.
- **Inkrement:** `updated_since` (ISO-8601) plus Cursor (`updated_at`,`id`, Keyset) und `withdrawn` (Slug, Bereich, Sprache, Zeitpunkt zurückgenommener Artikel). Ohne `updated_since` bleibt die bisherige Sortierung.
- **Catalogs** (`PUBLIC_CATALOGS=1`, Standard aus): `GET /api/public/catalogs`, `/{key}/items`, `/{key}/items/{id}` und MCP-Werkzeuge `list_catalogs`, `search_catalog_items`, `get_catalog_item`. Nur `visibility=public`, `enabled=1`, keine Vorlagen. Allowlist je Eintrag: Titel, Zusammenfassung, Link zur Meldung (`url`), Zeiten, Hersteller, Produkte, Klasse, Vertrauensstufe, Relevanz, gefundene Kennungen, Revisionszähler. **Nie:** Quelle (`source_id`), `external_id`, `evidence`, `attributes`, Anreicherungsdaten/Herkunft, Regeln, Läufe, Definitionen.
- **MCP-Validierung:** Argumente werden gegen das veröffentlichte `inputSchema` geprüft (Typ, enum, Länge, min/max, Pflichtfelder, keine unbekannten Felder); Verstoß ⇒ JSON-RPC `-32602` `invalid_argument: …`.
- **Doku:** `GET /api/public/openapi.json` (handgepflegt, OpenAPI 3.1, `src/schemas/public-api.openapi.json` (liegt in `src/`, weil nur dieser Teil ausgeliefert wird)), Hinweise auf `/entdecken`, `llms.txt` nennt Einzelartikel, OpenAPI, MCP und das Limit (60/Minute).

- **Admin-Steuerung des Lese-MCP** (Einstellungen, Gruppe Sicherheit): `PUBLIC_MCP_TOOLS` (erlaubte Werkzeuge, leer = alle), `PUBLIC_MCP_AREAS` (erlaubte Bereiche; bei Einschränkung ist `area` bei Liste/Suche Pflicht und `list_tags` entfällt), `PUBLIC_MCP_MAX_LIMIT` (1–50), `PUBLIC_MCP_RATE` (1–600 Aufrufe/Minute, Standard 60). Nicht erlaubte Werkzeuge sind weder in `tools/list` sichtbar noch aufrufbar; das veröffentlichte Schema spiegelt die Grenzen. Eingaben werden gegen die Werkzeug- und Bereichsnamen geprüft.

## Abgrenzung
Gleiche Sichtbarkeit wie die Website (veröffentlicht, keine Testdaten). Keine Schreibzugriffe, keine Anmeldung, kein neues Paket. Ändert ADR-PUBLIC-003 nur additiv.

## Tests
`tests/Unit/PublicApiTest.php` (Metadaten, Inkrement, Allowlist der Catalogs, private/deaktivierte Catalogs, strikte Validierung, Werkzeuge nur bei Freigabe). Nicht mit echten MCP-Clients geprüft.
