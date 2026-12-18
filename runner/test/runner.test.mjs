import test from 'node:test';
import assert from 'node:assert/strict';
import { Decrypter, generateIdentity, identityToRecipient } from 'age-encryption';
import { runOnce, ProviderError, createApi } from '../src/runner.mjs';
import { isAllowedSource, fetchSource } from '../src/sources.mjs';
import { mock } from '../src/adapters/mock.mjs';

const identity = await generateIdentity();
const recipient = await identityToRecipient(identity);
const def = (o = {}) => ({ provider: 'mock', model: 'm', instructions_ref: 'agents/x.md', sources_allowlist: ['example.org'], recipients: [recipient], budget: { max_runtime_seconds: 5, max_cost_cents_per_run: 50, max_cost_cents_per_day: 0 }, lease_seconds: 30, ...o });

/** Fake-Server: protokolliert Aufrufe, antwortet nach Skript. */
function fakeApi({ job, heartbeat = 200, result = 200 } = {}) {
  const calls = [];
  const api = async (path, body) => {
    calls.push({ path, body });
    if (path.endsWith('/claim')) return { status: 200, body: { job: job ?? null } };
    if (path.endsWith('/heartbeat')) return { status: heartbeat, body: {} };
    if (path.endsWith('/result')) return { status: result, body: { state: 'succeeded' } };
    if (path.endsWith('/fail')) return { status: 200, body: { state: body.retryable ? 'retry' : 'failed' } };
    return { status: 404, body: null };
  };
  return { api, calls };
}
const J = (o = {}) => ({ id: 7, fence: 3, attempt: 1, definition: def(o) });

test('Kein Job: idle', async () => assert.equal(await runOnce({ api: fakeApi().api, adapters: { mock } }), 'idle'));

test('Ergebnis wird nur als age-Chiffrat hochgeladen und ist mit dem Empfängerschlüssel lesbar', async () => {
  const f = fakeApi({ job: J() });
  const secret = 'GEHEIM-ZXQ-4711';
  const adapters = { mock: { run: async () => ({ text: `---\ntitle: "T"\n---\n${secret}\n`, costCents: 7, providerRunId: 'run-1' }) } };
  assert.equal(await runOnce({ api: f.api, adapters }), 'succeeded');
  const up = f.calls.find((c) => c.path.endsWith('/result')).body;
  assert.equal(up.fence, 3); assert.equal(up.cost_cents, 7); assert.equal(up.provider_run_id, 'run-1');
  const raw = Uint8Array.from(atob(up.ciphertext_b64), (c) => c.charCodeAt(0));
  assert.equal(new TextDecoder().decode(raw.slice(0, 21)), 'age-encryption.org/v1');
  assert.ok(!JSON.stringify(f.calls).includes(secret), 'kein Klartext in irgendeinem Aufruf');
  const d = new Decrypter(); d.addIdentity(identity);
  assert.match(await d.decrypt(raw, 'text'), new RegExp(secret));
  const other = new Decrypter(); other.addIdentity(await generateIdentity());
  await assert.rejects(other.decrypt(raw, 'text'));
});

test('Provider-Fehler: Timeout und Rate-Limit sind wiederholbar, Retry-After wird weitergegeben', async () => {
  let f = fakeApi({ job: J() });
  assert.equal(await runOnce({ api: f.api, adapters: { mock: { run: async () => { throw new ProviderError('provider_rate_limited', true, 120); } } } }), 'retry');
  assert.deepEqual(f.calls.find((c) => c.path.endsWith('/fail')).body, { fence: 3, code: 'provider_rate_limited', retryable: true, retry_after: 120 });
  f = fakeApi({ job: J({ budget: { max_runtime_seconds: 1, max_cost_cents_per_run: 0, max_cost_cents_per_day: 0 } }) });
  const hang = { run: ({ signal }) => new Promise((_, rej) => signal.addEventListener('abort', () => rej(signal.reason))) };
  assert.equal(await runOnce({ api: f.api, adapters: { mock: hang }, heartbeatMs: 10000 }), 'retry');
  assert.equal(f.calls.find((c) => c.path.endsWith('/fail')).body.code, 'provider_timeout');
});

test('Ungültige Ausgabe, Budgetüberschreitung, unbekannter Provider, unerwartete Fehler', async () => {
  let f = fakeApi({ job: J() });
  assert.equal(await runOnce({ api: f.api, adapters: { mock: { run: async () => ({ text: '   ' }) } } }), 'failed');
  assert.equal(f.calls.at(-1).body.code, 'invalid_output');
  f = fakeApi({ job: J() });
  assert.equal(await runOnce({ api: f.api, adapters: { mock: { run: async () => ({ text: 'x', costCents: 51 }) } } }), 'failed');
  assert.equal(f.calls.at(-1).body.code, 'budget_exceeded');
  assert.ok(!f.calls.some((c) => c.path.endsWith('/result')), 'bei Budgetüberschreitung wird nichts abgelegt');
  f = fakeApi({ job: J({ provider: 'unbekannt' }) });
  assert.equal(await runOnce({ api: f.api, adapters: { mock } }), 'failed');
  f = fakeApi({ job: J() });
  assert.equal(await runOnce({ api: f.api, adapters: { mock: { run: async () => { throw new Error('Interner Text mit Geheimnis'); } } } }), 'retry');
  const b = f.calls.at(-1).body; assert.equal(b.code, 'runner_error'); assert.ok(!JSON.stringify(b).includes('Geheimnis'), 'keine Fehlertexte an den Server');
});

test('Lease verloren (Heartbeat 409): Lauf wird abgebrochen und es wird nichts hochgeladen', async () => {
  const f = fakeApi({ job: J(), heartbeat: 409 });
  const slow = { run: ({ signal }) => new Promise((res, rej) => { signal.addEventListener('abort', () => rej(signal.reason)); setTimeout(() => res({ text: 'zu spät' }), 3000); }) };
  assert.equal(await runOnce({ api: f.api, adapters: { mock: slow }, heartbeatMs: 20 }), 'aborted');
  assert.ok(!f.calls.some((c) => c.path.endsWith('/result') || c.path.endsWith('/fail')));
});

test('Veralteter Fence beim Upload (409) wird als stale gemeldet', async () => {
  assert.equal(await runOnce({ api: fakeApi({ job: J(), result: 409 }).api, adapters: { mock } }), 'stale');
});

test('Ungültige Empfänger verhindern den Upload', async () => {
  const f = fakeApi({ job: J({ recipients: ['age1zzz'] }) });
  const r = await runOnce({ api: f.api, adapters: { mock } });
  assert.notEqual(r, 'succeeded'); assert.ok(!f.calls.some((c) => c.path.endsWith('/result')));
});

test('Quellen-Allowlist: nur https, keine IPs, keine Userinfo, Weiterleitungen werden geprüft', async () => {
  const al = ['example.org'];
  assert.ok(isAllowedSource('https://example.org/a', al) && isAllowedSource('https://www.example.org/a', al));
  for (const u of ['http://example.org/', 'https://evil.com/', 'https://example.org.evil.com/', 'https://127.0.0.1/', 'https://[::1]/', 'https://localhost/', 'https://u:p@example.org/', 'https://example.org:8443/', 'https://169.254.169.254/', 'ftp://example.org/']) assert.equal(isAllowedSource(u, al), false, u);
  const f = async (url) => url.startsWith('https://example.org/start') ? new Response(null, { status: 302, headers: { location: 'http://169.254.169.254/x' } }) : new Response('ok');
  await assert.rejects(fetchSource('https://example.org/start', al, { fetchImpl: f }), /nicht erlaubt/);
  assert.equal(await fetchSource('https://example.org/ok', al, { fetchImpl: f }), 'ok');
});

test('API-Client verlangt HTTPS (außer lokal) und sendet das Token nur als Bearer', async () => {
  assert.throws(() => createApi({ baseUrl: 'http://example.org', token: 't' }), /HTTPS/);
  let seen; const api = createApi({ baseUrl: 'https://blog.example/', token: 'tok', fetchImpl: async (u, o) => { seen = { u, o }; return new Response('{"ok":1}'); } });
  await api('/api/agent/jobs/claim');
  assert.equal(seen.o.headers.authorization, 'Bearer tok'); assert.equal(seen.u, 'https://blog.example/api/agent/jobs/claim');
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
  let ran = false;
  const f = fakeApi({ job: { ...J({ mcp_servers: ['suche'] }), mcp_servers: [] } });
  assert.equal(await runOnce({ api: f.api, adapters: { mock: { run: async () => { ran = true; return { text: 'x' }; } } } }), 'failed');
  assert.equal(ran, false, 'Provider wird ohne Freigabe nicht gestartet'); assert.equal(f.calls.at(-1).body.code, 'runner_error');
  const g = fakeApi({ job: { ...J({ mcp_servers: ['suche'] }), mcp_servers: srv } });
  const seen = []; await runOnce({ api: g.api, adapters: { mock: { run: async (a) => { seen.push(a.mcp); return { text: '---\ntitle: T\n---\nx' }; } } } });
  assert.deepEqual(seen[0], srv);
});
