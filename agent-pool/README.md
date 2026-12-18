# agent-pool – KI-Agent als MCP-Server (Azure Function / Web App)

Siehe `docs/adr/ADR-INFRA-006-agent-pool.md`. Läuft nie auf STRATO.

1. Schlüssel: `node src/keygen.mjs` → öffentlichen Schlüssel + Fingerabdruck in `/admin/pool` eintragen. Privaten Schlüssel (`--private`) nur in Key Vault/App-Einstellung `AGENT_AGE_IDENTITIES` ablegen.
2. Umgebung: `config/pool.env.example` → `config/pool.env`; `pwsh tools/pool-env.ps1 -Azure` (Trockenlauf), danach mit Freigabe `-Apply`.
3. App-Einstellungen am Agenten: `POOL_TENANT_ID`, `POOL_AGENT_AUDIENCE`, `POOL_ALLOWED_OIDS`/`POOL_REQUIRED_ROLE`, `BLOGSITE_API_URL`, `BLOGSITE_API_AUDIENCE`, `AGENT_AGE_IDENTITIES`, optional `ANTHROPIC_API_KEY`/`OPENAI_API_KEY` (Key-Vault-Referenzen).
4. Start: Web App `node server.mjs`; Function `function/index.mjs` (Paket muss `runner/src` und `agent-pool/src` enthalten).
5. Schlüsselwechsel: neues Paar erzeugen, `proposeKey()` aufrufen (Fingerabdruck anzeigen), im Admin bestätigen lassen, danach `promoteKey()`.
Tests: `npm test`.
