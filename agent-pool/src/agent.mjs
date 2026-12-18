// Agent-Laufzeit: stellt je nach Art (research | mcp | crawler) MCP-Werkzeuge bereit. Quellen: Allowlist-URLs (SSRF-geschützt) und
// Mitglieder (andere MCP-Server/Agenten, aus der Konfiguration des Blog-Servers). Alle Quellinhalte sind unvertrauenswürdige Daten.
import { fetchSource } from '../../runner/src/sources.mjs';
import { callTool } from '../../runner/src/mcp-client.mjs';
import { buildMessages } from '../../runner/src/adapters/llm.mjs';

export function createAgent({ getConfig, llm, memberToken, store, now = () => Date.now(), fetchImpl = fetch }) {
  const resolvedMembers = (cfg) => cfg.members.map((m) => ({ name: m.name, url: m.url, tools: m.tools ?? (cfg.config.tools ?? []), allowed_tools: m.tools ?? (cfg.config.tools ?? []), auth: m.auth, audience: m.audience }));

  async function gather(cfg) {
    const docs = [];
    for (const m of resolvedMembers(cfg)) {
      const auth = m.auth === 'entra' ? `Bearer ${await memberToken(m.audience)}` : undefined;
      for (const tool of m.allowed_tools.filter((t) => /^(search|fetch|get|list|research)[a-z0-9._-]*$/i.test(t)).slice(0, 3)) {
        docs.push({ url: `mcp:${m.name}/${tool}`, text: (await callTool([{ ...m }], m.name, tool, { query: cfg.config.topic ?? '' }, { fetchImpl, authorization: auth })).slice(0, 60_000) });
      }
    }
    return docs;
  }

  async function refresh() {
    const cfg = await getConfig();
    if (cfg.kind !== 'research') throw new Error('Nur Recherche-Agenten aktualisieren Recherchen');
    const docs = await gather(cfg);
    const msg = buildMessages({ system: `Thema: ${cfg.config.topic}\n${cfg.config.instructions}`, docs });
    const text = await llm({ system: msg.system, user: msg.user, model: cfg.config.model, provider: cfg.config.provider });
    const rec = { text, updated_at: new Date(now()).toISOString(), config_version: cfg.version };
    await store.put(cfg.name, rec);
    return rec;
  }

  async function ensureFresh() {
    const cfg = await getConfig();
    const cur = await store.get(cfg.name);
    const maxAge = (cfg.config.refresh_minutes ?? 1440) * 60_000;
    if (!cur || now() - Date.parse(cur.updated_at) > maxAge || cur.config_version !== cfg.version) return refresh();
    return cur;
  }

  /** Werkzeuge für den MCP-Kern, abhängig von der Art des Agenten. */
  async function tools() {
    const cfg = await getConfig();
    const t = [];
    if (cfg.kind === 'research') {
      t.push({ name: 'research.get', description: `Aktuelle Recherche zu „${cfg.config.topic}“ (wird nach Zeitplan aktualisiert).`, inputSchema: { type: 'object', properties: {}, additionalProperties: false }, run: async () => { const r = await ensureFresh(); return `Stand: ${r.updated_at}\n\n${r.text}`; } });
      t.push({ name: 'research.refresh', description: 'Recherche jetzt aktualisieren.', inputSchema: { type: 'object', properties: {}, additionalProperties: false }, run: async () => (await refresh()).text });
    }
    if (cfg.kind === 'crawler') {
      t.push({ name: 'crawl.fetch', description: 'Ruft eine Seite der freigegebenen Quellen ab (Allowlist).', inputSchema: { type: 'object', properties: { url: { type: 'string' } }, required: ['url'], additionalProperties: false },
        run: async ({ url }) => (await fetchSource(String(url), cfg.config.sources_allowlist ?? [], { fetchImpl })).slice(0, 100_000) });
    }
    if (cfg.kind === 'mcp') {
      t.push({ name: 'sources.query', description: 'Fragt die eingebundenen Quellen (Mitglieder) ab und liefert die Rohdaten.', inputSchema: { type: 'object', properties: { query: { type: 'string' } }, additionalProperties: false },
        run: async () => (await gather(cfg)).map((d) => `# ${d.url}\n${d.text}`).join('\n\n') });
    }
    return t;
  }
  return { tools, refresh, ensureFresh };
}

/** Einfacher Speicher: Datei-/Speicher-Variante. Recherche-Ergebnisse sind öffentlich gedacht; private Inhalte gehören nicht hierher. */
export function memoryStore() {
  const m = new Map();
  return { async get(k) { return m.get(k); }, async put(k, v) { m.set(k, v); } };
}
