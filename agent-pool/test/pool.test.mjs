import test from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync, createSign } from 'node:crypto';
import { Encrypter } from 'age-encryption';
import { newKeypair, fingerprintOf } from '../src/keys.mjs';
import { createJwtVerifier } from '../src/jwt.mjs';
import { createMcpHandler } from '../src/mcp-core.mjs';
import { createConfigClient } from '../src/config-client.mjs';
import { createApp } from '../src/app.mjs';
import { memoryStore } from '../src/agent.mjs';

const TENANT = '00000000-0000-0000-0000-000000000001', AUD = 'api://pool-test';
const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
const jwk = { ...publicKey.export({ format: 'jwk' }), kid: 'k1' };
const jwks = async () => ({ ok: true, json: async () => ({ keys: [jwk] }) });
const mk = (pay, key = privateKey) => { const h = Buffer.from(JSON.stringify({ alg: 'RS256', kid: 'k1' })).toString('base64url'); const p = Buffer.from(JSON.stringify(pay)).toString('base64url'); const s = createSign('RSA-SHA256').update(`${h}.${p}`).sign(key).toString('base64url'); return `${h}.${p}.${s}`; };
const good = { tid: TENANT, iss: `https://login.microsoftonline.com/${TENANT}/v2.0`, aud: AUD, oid: 'oid-1', roles: ['BlogSite.Agent'], exp: Math.floor(Date.now() / 1000) + 600 };

test('JWT: gültig, falsche Zielgruppe/Signatur/Ablauf/Rolle werden abgelehnt', async () => {
  const v = createJwtVerifier({ tenantId: TENANT, audience: AUD, requiredRole: 'BlogSite.Agent', fetchImpl: jwks });
  assert.equal((await v(mk(good))).oid, 'oid-1');
  assert.equal(await v(mk({ ...good, aud: 'api://andere' })), null);
  assert.equal(await v(mk({ ...good, exp: 1 })), null);
  assert.equal(await v(mk({ ...good, roles: [] })), null);
  assert.equal(await v(mk({ ...good, tid: 'x' })), null);
  assert.equal(await v(mk(good, generateKeyPairSync('rsa', { modulusLength: 2048 }).privateKey)), null);
  assert.equal(await v('müll'), null);
  const byOid = createJwtVerifier({ tenantId: TENANT, audience: AUD, allowedOids: ['oid-9'], fetchImpl: jwks });
  assert.equal(await byOid(mk(good)), null);
  assert.ok(await byOid(mk({ ...good, oid: 'oid-9', roles: [] })));
});

test('MCP-Kern: initialize, tools/list, tools/call, Fehler ohne Interna', async () => {
  const h = createMcpHandler({ name: 't', tools: [{ name: 'a', description: 'd', inputSchema: {}, run: async () => 'x' }, { name: 'b', description: 'd', inputSchema: {}, run: async () => { throw new Error('GEHEIM'); } }] });
  assert.equal((await h({ jsonrpc: '2.0', id: 1, method: 'initialize' })).result.serverInfo.name, 't');
  assert.equal((await h({ jsonrpc: '2.0', id: 2, method: 'tools/list' })).result.tools.length, 2);
  assert.equal((await h({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'a' } })).result.content[0].text, 'x');
  const e = await h({ jsonrpc: '2.0', id: 4, method: 'tools/call', params: { name: 'b' } });
  assert.ok(e.result.isError); assert.ok(!JSON.stringify(e).includes('GEHEIM'));
  assert.equal(await h({ jsonrpc: '2.0', method: 'notifications/initialized' }), null);
  assert.equal((await h({ jsonrpc: '2.0', id: 5, method: 'tools/call', params: { name: 'zzz' } })).error.code, -32602);
});

async function cipherFor(cfg, recipients) { const e = new Encrypter(); recipients.forEach((r) => e.addRecipient(r)); return Buffer.from(await e.encrypt(JSON.stringify(cfg))).toString('base64'); }

test('Konfig-Client: entschlüsselt mit altem oder neuem Schlüssel (Wechsel), prüft Inhalt', async () => {
  const a = await newKeypair(), b = await newKeypair();
  const cfg = { name: 'recherche-x', kind: 'research', version: 3, config: { topic: 'T', instructions: 'I' }, members: [] };
  const fetchImpl = async () => ({ status: 200, json: async () => ({ ciphertext_b64: await cipherFor(cfg, [a.recipient, b.recipient]), version: 3, recipients: 2 }) });
  for (const ids of [[a.identity], [b.identity], [await newKeypair().then((k) => k.identity), b.identity]]) {
    const c = createConfigClient({ apiUrl: 'https://x.example.org', getToken: async () => 't', identities: ids, fetchImpl });
    assert.equal((await c.fetchConfig()).name, 'recherche-x');
  }
  const wrong = createConfigClient({ apiUrl: 'https://x.example.org', getToken: async () => 't', identities: [(await newKeypair()).identity], fetchImpl });
  await assert.rejects(wrong.fetchConfig());
  assert.match(await fingerprintOf(a.recipient), /^[0-9a-f]{4}( [0-9a-f]{4}){3}$/);
});

test('App: ohne Token 401, mit Token Recherche über Mitglied + Mock-Modell, Store füllt sich', async () => {
  const cfg = { name: 'recherche-x', kind: 'research', version: 1, config: { topic: 'Thema', instructions: 'Fasse zusammen.', refresh_minutes: 60 }, members: [{ kind: 'mcp', name: 'quelle', url: 'https://quelle.example.org/mcp', tools: ['search'], auth: 'none' }] };
  const mcpFetch = async (url, init) => {
    const m = JSON.parse(init.body);
    const r = m.method === 'initialize' ? { protocolVersion: 'x' } : m.method === 'tools/call' ? { content: [{ type: 'text', text: 'Fundstück' }] } : {};
    return { ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), arrayBuffer: async () => new TextEncoder().encode(JSON.stringify({ jsonrpc: '2.0', id: m.id, result: r })).buffer };
  };
  const store = memoryStore(); let seenUser = '';
  const app = createApp({ env: {}, fetchImpl: mcpFetch, store, llm: async ({ user }) => { seenUser = user; return 'Ergebnis'; }, verify: async (t) => (t === 'ok' ? { oid: 'o' } : null), configClient: { fetchConfig: async () => cfg } });
  assert.equal((await app.handle({ method: 'POST', path: '/mcp', body: '{}' })).status, 401);
  assert.equal((await app.handle({ method: 'POST', path: '/mcp', authorization: 'Bearer bad', body: '{}' })).status, 401);
  const r = await app.handle({ method: 'POST', path: '/mcp', authorization: 'Bearer ok', body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'research.get' } }) });
  assert.equal(r.status, 200); assert.match(r.body.result.content[0].text, /Ergebnis/);
  assert.match(seenUser, /Fundstück/); assert.match(seenUser, /<<<QUELLE/); // Quelle als abgegrenzte Daten
  assert.ok(await store.get('recherche-x'));
  assert.equal((await app.handle({ method: 'GET', path: '/mcp' })).status, 405);
});
