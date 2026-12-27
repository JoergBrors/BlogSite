# ADR-CONNECT-011 – MCP-Authentifizierung (Tokens und OAuth)
Status: vorgeschlagen (2026-12-21); Vorbild geprüft: Repo learny (nur lesend)

## Entscheidung
- Persönliche Tokens: widerrufbar, Scopes, Ablauf, `last_used`; nur SHA-256-Hash in MariaDB, Klartext einmal angezeigt.
- OAuth 2.1 Authorization Code + **PKCE nur S256**, DB-gestützt; Zustimmung **nur nach BlogSite-Login** (Entra-Sitzung); opake Access-Tokens (kurz), rotierende Refresh-Tokens; Audience = kanonische `/mcp`-URL; exakter Redirect-URI-Abgleich; Scope-Teilmenge.
- Metadaten: `/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`; 401 mit `WWW-Authenticate: Bearer resource_metadata=…`.
- Registrierung: statisch (Admin) + begrenzte DCR (Rate-Limit, Redirect-Allowlist, sichtbar).
- Nicht übernommen aus learny: Zustimmung ohne Nutzerauthentifizierung, In-Memory-Zustand, HS256 mit gemeinsamem Schlüssel, PKCE plain, offene DCR, fehlender Widerruf.
- Tokens nie in Logs, URLs, Queue, Telemetrie.

## Nachtrag: Abfrage per URL (Prüfung `mcp` mit `url` + `name`)
Die Runtime kann einen MCP-Server direkt per https-URL abfragen: nur `initialize` und `tools/list` (nie `tools/call`), Host auf die URL beschränkt, Zieladressen SSRF-geprüft. Ergebnis: Auth-Art (`none` | `oauth` mit PKCE/DCR-Angabe und Issuer-Host | `key`) und – nur ohne Anmeldung – die Werkzeugliste als `name/werkzeug` für die Auswahl unter „MCP-Quellen“. Bei OAuth/Schlüssel erfolgt die Anmeldung weiterhin ausschließlich lokal am Agent; zentral werden keine Tokens oder Schlüssel gespeichert oder übertragen. Wirkt erst mit einem neuen Agent-Paket (0.1.3). Tests: `agent/test/probe-mcp-url.test.mjs`, `AzureConnectionsTest::testProbesAreValidatedAndHaveHints`.
