import test from 'node:test';
import assert from 'node:assert/strict';
import { Decrypter, generateIdentity, identityToRecipient } from 'age-encryption';
import { encryptFor, createApi } from '../src/runner.mjs';
import { isAllowedSource, fetchSource } from '../src/sources.mjs';

const identity = await generateIdentity();
const recipient = await identityToRecipient(identity);
const def = (o = {}) => ({ provider: 'mock', model: 'm', instructions_ref: 'agents/x.md', sources_allowlist: ['example.org'], recipients: [recipient], budget: { max_runtime_seconds: 5, max_cost_cents_per_run: 50, max_cost_cents_per_day: 0 }, lease_seconds: 30, ...o });

test('Ergebnis wird als age-Chiffrat erzeugt und ist nur mit dem Empfängerschlüssel lesbar', async () => {
  const secret = 'GEHEIM-ZXQ-4711';
  const raw = await encryptFor([recipient], `---\ntitle: "T"\n---\n${secret}\n`);
  assert.equal(new TextDecoder().decode(raw.slice(0, 21)), 'age-encryption.org/v1');
  assert.ok(!Buffer.from(raw).includes(secret), 'kein Klartext im Chiffrat');
  const d = new Decrypter(); d.addIdentity(identity);
  assert.match(await d.decrypt(raw, 'text'), new RegExp(secret));
  const other = new Decrypter(); other.addIdentity(await generateIdentity());
  await assert.rejects(other.decrypt(raw, 'text'));
  await assert.rejects(encryptFor(['age1zzz'], 'x'), /gültigen age-Empfänger/);
});


test('Quellen-Allowlist: nur https, keine IPs, keine Userinfo, Weiterleitungen werden geprüft', async () => {
  const al = ['example.org'];
  assert.ok(isAllowedSource('https://example.org/a', al) && isAllowedSource('https://www.example.org/a', al));
  for (const u of ['http://example.org/', 'https://evil.com/', 'https://example.org.evil.com/', 'https://127.0.0.1/', 'https://[::1]/', 'https://localhost/', 'https://u:p@example.org/', 'https://example.org:8443/', 'https://169.254.169.254/', 'ftp://example.org/']) assert.equal(isAllowedSource(u, al), false, u);
  const f = async (url) => url.startsWith('https://example.org/start') ? new Response(null, { status: 302, headers: { location: 'http://169.254.169.254/x' } }) : new Response('ok');
  await assert.rejects(fetchSource('https://example.org/start', al, { fetchImpl: f }), /nicht erlaubt/);
  assert.equal(await fetchSource('https://example.org/ok', al, { fetchImpl: f }), 'ok');
});

test('API-Client verlangt HTTPS (außer lokal) und signiert über die übergebene Funktion', async () => {
  assert.throws(() => createApi({ baseUrl: 'http://example.org', sign: async () => ({}) }), /HTTPS/);
  let seen; const api = createApi({ baseUrl: 'https://blog.example/', sign: async () => ({ signature: 's' }), fetchImpl: async (u, o) => { seen = { u, o }; return new Response('{"ok":1}'); } });
  await api('/api/connect/agent/sync');
  assert.equal(seen.o.headers.signature, 's'); assert.equal(seen.u, 'https://blog.example/api/connect/agent/sync');
});

import { checkMcp, isToolAllowed, guardedCall } from '../src/mcp.mjs';
test('MCP: nicht (mehr) freigegebene Server führen zum Abbruch, Werkzeuge nur laut Liste', async () => {
  const srv = [{ name: 'suche', url: 'https://mcp.example.org/v1', allowed_tools: ['search'] }];
  assert.deepEqual(checkMcp({ mcp_servers: ['suche'] }, srv), { ok: true, missing: [] });
  assert.deepEqual(checkMcp({ mcp_servers: ['suche', 'weg'] }, srv), { ok: false, missing: ['weg'] });
  assert.deepEqual(checkMcp({}, undefined), { ok: true, missing: [] });
  assert.equal(isToolAllowed(srv, 'suche', 'search'), true);
  for (const [s, t] of [['suche', 'delete'], ['anderer', 'search'], ['suche', '*']]) assert.equal(isToolAllowed(srv, s, t), false);
  assert.throws(() => guardedCall(srv, 'suche', 'delete', () => 1), (e) => e.code === 'runner_error' && e.retryable === false);
  assert.equal(guardedCall(srv, 'suche', 'search', () => 42), 42);
});
