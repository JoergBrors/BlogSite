# ADR-CONNECT-018 – Token-Lebenszyklus, Bildzuordnung und Härtung (Sicherheitsabnahme 2026-12-30)
Status: vorgeschlagen (2026-12-30). Bezug: ADR-CONNECT-011 (MCP-Auth), ADR-CONNECT-016 (MCP-Bilder), ADR-CATALOG-027 (Admin-MCP), ADR-SEC-003.

## Entscheidung
1. **Deaktivierter OAuth-Client:** `Tokens::authenticate()` verknüpft den Client (`mcp_clients.enabled`); Access-Tokens eines deaktivierten Clients sind sofort ungültig. Beim Deaktivieren werden zusätzlich alle Tokens des Clients widerrufen (`revokeClient`).
2. **Rollenentzug:** Vor jedem MCP-Aufruf werden die Scopes des Tokens gegen die zuletzt bekannten Rollen des Besitzers (`known_users`) geprüft (`Tokens::ownerScopes`). Verliert die Person die Rolle, verfallen die betroffenen Scopes; bleibt keiner übrig, antwortet der Endpunkt mit 401 (Audit `owner_role_revoked`). Die Rollen werden bei der Anmeldung der Person aktualisiert; ein Entzug in Entra wirkt daher spätestens mit deren nächster Anmeldung bzw. wenn die Rolle in BlogSite entfernt wird.
3. **Laufzeit persönlicher Tokens:** höchstens 30 Tage, mit Scope `catalog:admin` höchstens 7 Tage (Formular-Vorgabe 7 Tage).
4. **Entwurfsbilder:** `DraftMedia::resolve/serve/compose` binden Pool-Bilder an den Besitzer (`user:<hash>`) bzw. an die öffentlich freigegebenen MCP-Eingaben (`mcp:*`). Ohne Besitzer wird nie ein Pool-Bild ausgeliefert. Der Rückfall auf veröffentlichte Bilder gilt nur für Artikel mit Status `published`. Entwurfs- und Pool-Bilder werden mit `Cache-Control: private, no-store` geliefert.
5. **Öffentliche Bilder und Offline-Cache:** `max-age` auf einen Tag (statt ein Jahr, ohne `immutable`); der Service Worker nutzt zwischengespeicherte Bilder höchstens einen Tag und entfernt sie bei 404/410.
6. **`media_probe_file`:** nutzt dieselbe URL-Prüfung wie der Upload (`McpMedia::checkFileUrl`: nur https, Port 443, keine Zugangsdaten, freigegebener Host).
7. **Agent-Anmeldung (`/auth/agent*`):** per Einstellung `AGENT_LOGIN_OFF=1` abschaltbar (404). Standard unverändert (bleibt erreichbar, ratenbegrenzt, ohne Konto nutzlos).
8. **Versionsangabe:** `X-Powered-By` wird entfernt (PHP und `.htaccess`); `tools/check-webroot.sh` prüft das.

## Tests
`McpPlatformTest` (Client aus ⇒ Token ungültig, Rollenverlust, Laufzeiten), `McpMediaTest` (Besitzerbindung, Probe-URL-Regeln). Keine Tests mit fremden Benutzerkonten auf Produktion; die Rollenmatrix-Abnahme bleibt offen.

## Offen / Grenzen
Entra-Rollenentzug ohne erneute Anmeldung ist nur über `known_users` abbildbar; eine Live-Abfrage gegen Entra ist nicht Teil dieser Entscheidung. Schema-Validierung des Public-MCP folgt im Public-API-Block.
