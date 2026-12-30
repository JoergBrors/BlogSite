# ADR-PUBLIC-003 – Öffentliche Lese-API und read-only MCP

Status: angenommen (lokal umgesetzt, nicht deployt)

## Entscheidung
- `GET /api/public/posts` (Filter `area`, `lang`, `q`, `limit` 1–50, `offset`) liefert nur `status=published`, `is_test_data=0`, Allowlist-Felder (kein Rohtext der Datenbank, keine IDs, keine Autoren). 60 Aufrufe/Minute je Aufrufer (429 + `Retry-After`).
- `/entdecken` erklärt Feeds, API und MCP; `/llms.txt` verweist auf Feed, Sitemap, API.
- `POST /mcp/public`: eigener Dispatcher (`PublicMcp`), **getrennt vom geschützten `/mcp`**, stateless, ohne Anmeldung, **standardmäßig aus** (`PUBLIC_MCP=1` in den Einstellungen, sonst 404). Tools (alle `readOnlyHint`): `list_posts`, `search_posts`, `get_post`, `list_tags`, `get_site_info`. Keine Schreib-, Entwurfs- oder Admin-Funktion. GET → 405, Batches → 400, Body ≤ 8 KiB, Antworttext je Artikel ≤ 20 000 Zeichen. Fremde `Origin` → 403, kein `Access-Control-Allow-Origin`-Wildcard am MCP. Suchtexte werden nicht protokolliert.
- Die POST-Ausnahme in `ProtectedRoutes::allowsPost` gilt exakt für `/mcp/public`.

## Abgrenzung
Gleiche Sichtbarkeitsregeln wie die Website; private Inhalte, Entwürfe, Archiv und Testdaten sind nie erreichbar. Kein Klartext privater Inhalte auf dem Host (AGENTS.md).

## Tests
`tests/Unit/PublicApiTest.php` (Sichtbarkeit, Allowlist, Limits, Protokoll, unbekanntes Werkzeug, Batch, Größe), `DbPolicyTest`, `SettingsTest`. Nicht im Browser gesehen; echte MCP-Clients nicht getestet.

Erweiterung: siehe ADR-PUBLIC-011 (Einzelartikel, Inkrement, Catalogs, strikte Validierung).
