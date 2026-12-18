// Verdrahtung: HTTP-Handler (Web App und Azure Function teilen ihn). Pfad /mcp, Methode POST, Bearer-Token (Entra) Pflicht.
import { createJwtVerifier } from './jwt.mjs';
import { createMcpHandler } from './mcp-core.mjs';
import { createConfigClient } from './config-client.mjs';
import { managedIdentityToken } from './identity.mjs';
import { createAgent, memoryStore } from './agent.mjs';
import { createLlm } from './llm.mjs';

const list = (v) => String(v ?? '').split(',').map((s) => s.trim()).filter(Boolean);

export function createApp({ env = process.env, fetchImpl = fetch, store = memoryStore(), llm = createLlm({ env, fetchImpl }), verify, configClient } = {}) {
  const need = ['POOL_TENANT_ID', 'POOL_AGENT_AUDIENCE', 'BLOGSITE_API_URL', 'BLOGSITE_API_AUDIENCE', 'AGENT_AGE_IDENTITIES'];
  const miss = need.filter((k) => !env[k]);
  if (miss.length && !(verify && configClient)) throw new Error(`Konfiguration unvollständig: ${miss.join(', ')}`);
  verify ??= createJwtVerifier({ tenantId: env.POOL_TENANT_ID, audience: env.POOL_AGENT_AUDIENCE, allowedOids: list(env.POOL_ALLOWED_OIDS), requiredRole: env.POOL_REQUIRED_ROLE || 'BlogSite.Agent', fetchImpl });
  configClient ??= createConfigClient({ apiUrl: env.BLOGSITE_API_URL, getToken: managedIdentityToken(env.BLOGSITE_API_AUDIENCE, { env, fetchImpl }), identities: list(env.AGENT_AGE_IDENTITIES), fetchImpl });
  let cached = null;
  const getConfig = async () => { if (!cached || Date.now() - cached.at > 5 * 60_000) cached = { at: Date.now(), cfg: await configClient.fetchConfig() }; return cached.cfg; };
  const agent = createAgent({ getConfig, llm, store, memberToken: (aud) => managedIdentityToken(aud, { env, fetchImpl })(), fetchImpl });

  /** @returns {Promise<{status:number, body?:object}>} */
  async function handle({ method, path, authorization, body }) {
    if (path === '/healthz') return { status: 200, body: { ok: true } }; // ohne Daten
    if (path !== '/mcp') return { status: 404 };
    if (method !== 'POST') return { status: 405 };
    const m = /^Bearer ([A-Za-z0-9._~+\/=-]+)$/.exec(authorization ?? '');
    if (!m || !(await verify(m[1]))) return { status: 401, body: { error: 'unauthorized' } };
    let msg; try { msg = typeof body === 'string' ? JSON.parse(body) : body; } catch { return { status: 400, body: { error: 'bad_request' } }; }
    const cfg = await getConfig().catch(() => null);
    if (!cfg) return { status: 503, body: { error: 'not_configured' } };
    const mcp = createMcpHandler({ name: cfg.name, tools: await agent.tools() });
    const res = await mcp(msg);
    return res ? { status: 200, body: res } : { status: 202 };
  }
  return { handle, agent, getConfig };
}
