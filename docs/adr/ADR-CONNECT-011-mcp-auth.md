# ADR-CONNECT-011 – MCP-Authentifizierung (Tokens und OAuth)
Status: vorgeschlagen (2026-12-21); Vorbild geprüft: Repo learny (nur lesend)

## Entscheidung
- Persönliche Tokens: widerrufbar, Scopes, Ablauf, `last_used`; nur SHA-256-Hash in MariaDB, Klartext einmal angezeigt.
- OAuth 2.1 Authorization Code + **PKCE nur S256**, DB-gestützt; Zustimmung **nur nach BlogSite-Login** (Entra-Sitzung); opake Access-Tokens (kurz), rotierende Refresh-Tokens; Audience = kanonische `/mcp`-URL; exakter Redirect-URI-Abgleich; Scope-Teilmenge.
- Metadaten: `/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`; 401 mit `WWW-Authenticate: Bearer resource_metadata=…`.
- Registrierung: statisch (Admin) + begrenzte DCR (Rate-Limit, Redirect-Allowlist, sichtbar).
- Nicht übernommen aus learny: Zustimmung ohne Nutzerauthentifizierung, In-Memory-Zustand, HS256 mit gemeinsamem Schlüssel, PKCE plain, offene DCR, fehlender Widerruf.
- Tokens nie in Logs, URLs, Queue, Telemetrie.
