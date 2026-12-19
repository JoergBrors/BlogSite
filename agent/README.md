# BlogSite Agent

Docker-/lokaler Agent für BlogSite Connect ([ADR-CONNECT-004](../docs/adr/ADR-CONNECT-004-docker-integration.md)). Läuft nie auf STRATO.

## Schnellstart (Docker Desktop)
```bash
docker build -f agent/Dockerfile -t blogsite-agent:dev .          # später: docker pull ghcr.io/joergbrors/blogsite-agent:<version> (erst nach Release-Freigabe)
AGENT_IMAGE=blogsite-agent:dev docker compose -f agent/docker-compose.yml up -d
docker compose -f agent/docker-compose.yml logs agent               # enthält den Einrichtungslink mit einmaligem Zugriffstoken
```
1. Link aus dem Log öffnen (`http://127.0.0.1:8787/?t=…`), nur lokal erreichbar.
2. In BlogSite unter **Admin → Verbindungen** eine Verbindung anlegen und den Kopplungscode kopieren.
3. In der Oberfläche BlogSite-Adresse, Namen und Code eingeben → **Koppeln**.
4. In BlogSite die Verbindung **bestätigen**, danach **Verbindung testen**.

## Profile (`AGENT_PROFILE`)
`connect` (nur Verbindung) · `worker` und `research` (Aufträge verarbeiten) · `mcp` (MCP-Gateway) · `all-in-one`. `crawler` (Quellen prüfen: nur die in Agenten genannten https-Hosts, öffentliche Adressen). Agenten legst du in der lokalen Oberfläche unter „Agenten“ an; sie liefern Ergebnisse nur zur Prüfung.

**MCP:** Server stehen in `mcp.json` im Datenvolumen (`{"allowHosts":["mcp.example"],"servers":[{"id":"suche","type":"http","url":"https://mcp.example/mcp"},{"id":"lokal","type":"stdio","command":"/pfad/server","args":[]}]}`). Erkannte Tools bleiben gesperrt, bis sie in der lokalen Oberfläche mit Scope und Limits freigegeben werden. Ergebnisse sind nicht vertrauenswürdige Daten.

## Sicherheit
- Läuft als Benutzer `node`, ohne Root, mit `cap_drop: ALL`, `no-new-privileges`, schreibgeschütztem Wurzeldateisystem, ohne Docker-Socket.
- Es gibt keinen eingehenden Verkehr aus dem Internet; der Agent baut Verbindungen zu BlogSite selbst auf.
- Die Oberfläche ist an `127.0.0.1` des Hosts gebunden, prüft den Host-Header (DNS-Rebinding), verlangt das Start-Token, setzt CSRF-Tokens und eine strenge CSP.
- Der private Verbindungsschlüssel entsteht in `/data` (Datei `key.pem`, 0600) und wird nie übertragen. Der Kopplungscode wird nicht gespeichert.
- Provider-Schlüssel (`ANTHROPIC_API_KEY`, `OPENAI_API_KEY`) gehören nur in die Umgebung bzw. ein Docker-Secret, nicht ins Image und nicht ins Repository.

## Daten und Volumes
`/data` (Volume `agent-data`) enthält Schlüssel und Zustand. **Container entfernen** (`docker compose down`) behält das Volume, die Verbindung bleibt. **Volume löschen** (`down -v`) vernichtet den privaten Schlüssel; danach ist ein neues Pairing nötig (in BlogSite „Neu koppeln“).

## Tests
`npm test` (6 Tests: Identität, Signatur, Pairing, Erneuerung, Oberfläche). Interop gegen PHP: `node tests/e2e/agent-interop.mjs` im Repository-Wurzelordner (Dev-Server nötig).

**Hinweis Port:** Die Oberfläche akzeptiert nur Anfragen an `127.0.0.1:<AGENT_UI_PORT>` bzw. `localhost` (Schutz vor DNS-Rebinding). Wird der Host-Port geändert, muss `AGENT_UI_PORT` gleich gesetzt werden (z. B. `8788:8788` und `AGENT_UI_PORT=8788`).
