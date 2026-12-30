// OpenAI-Batch auf Basis von Responses (ADR-AI-006): ausschließlich simulierte fetch-Antworten, kein echter Aufruf.
import test from 'node:test';
import assert from 'node:assert/strict';
import { Db } from '../src/db.mjs';
import { BatchManager } from '../src/batch/manager.mjs';
import { OpenAiBatchProvider } from '../src/batch/openai.mjs';
import { createExchange } from '../src/batch/exchange.mjs';
import { decideExecution } from '../src/batch/capabilities.mjs';
import { openai } from '../../runner/src/adapters/openai.mjs';

const J = (o, status = 200) => new Response(JSON.stringify(o), { status });
function fakeOpenAi() {
  const st = { calls: [], status: 'validating', lines: null, fail: null };
  const f = async (url, init = {}) => {
    const path = new URL(url).pathname; st.calls.push({ path, method: init.method ?? 'GET', auth: init.headers?.authorization });
    if (st.fail) return J({}, st.fail);
    if (path === '/v1/files' && init.method === 'POST') { st.upload = await init.body.get('file').text(); st.purpose = init.body.get('purpose'); return J({ id: 'file-in1' }); }
    if (path === '/v1/batches' && init.method === 'POST') { st.batchReq = JSON.parse(init.body); return J({ id: 'batch_1', status: 'validating' }); }
    if (path === '/v1/batches/batch_1') return J({ id: 'batch_1', status: st.status, output_file_id: st.status === 'completed' ? 'file-out1' : null });
    if (path === '/v1/files/file-out1/content') return new Response(st.lines);
    return J({}, 404);
  };
  f.st = st; return f;
}
const body = { model: 'gpt-x', instructions: 's', input: 'u', max_output_tokens: 100, store: false };
const OUT = { id: 'resp_b', status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text: '---\ntitle: T\n---\nText' }] }], usage: { input_tokens: 10, output_tokens: 5 } };

test('Capability: openai unterstützt Batch, andere echte Anbieter weiterhin nicht', () => {
  assert.equal(decideExecution('batch_preferred', 'openai').via, 'batch');
  assert.equal(decideExecution('batch_only', 'anthropic').code, 'batch_unsupported');
  assert.equal(decideExecution('live', 'openai').via, 'live');
});

test('Einreichen: JSONL mit /v1/responses, purpose batch, Fenster 24h; Abfrage bis completed; Ergebnis; Neustart reicht nie doppelt ein', async () => {
  const f = fakeOpenAi(); const db = new Db(':memory:'); let t = 1_000_000; const now = () => t;
  const mgr = new BatchManager({ db, now });
  const ex = createExchange({ manager: mgr, provider: new OpenAiBatchProvider({ key: 'sk-test', fetchImpl: f }), name: 'openai', idemKey: 'a:run1', agentKey: 'a', now });
  await assert.rejects(() => ex.exchange(body), (e) => e.code === 'batch_pending' && e.retryable === true && e.retryAfter === 300);
  const line = JSON.parse(f.st.upload.trim());
  assert.equal(line.method, 'POST'); assert.equal(line.url, '/v1/responses'); assert.equal(line.body.store, false); assert.match(line.custom_id, /^r-[0-9a-f]{24}$/);
  assert.equal(f.st.purpose, 'batch'); assert.deepEqual(f.st.batchReq, { input_file_id: 'file-in1', endpoint: '/v1/responses', completion_window: '24h' });
  assert.ok(f.st.calls.every((c) => c.auth === 'Bearer sk-test'));
  // neuer Austausch (wie nach Agent-Neustart): fragt nur ab
  const ex2 = createExchange({ manager: new BatchManager({ db, now }), provider: new OpenAiBatchProvider({ key: 'sk-test', fetchImpl: f }), name: 'openai', idemKey: 'a:run1', agentKey: 'a', now });
  t += 2 * 3_600_000; f.st.status = 'in_progress';
  await assert.rejects(() => ex2.exchange(body), (e) => e.code === 'batch_pending' && e.retryAfter === 1200);
  f.st.status = 'completed'; f.st.lines = JSON.stringify({ custom_id: line.custom_id, response: { status_code: 200, body: OUT }, error: null }) + '\n';
  const res = await ex2.exchange(body);
  assert.equal(res.id, 'resp_b');
  assert.equal(f.st.calls.filter((c) => c.path === '/v1/batches' && c.method === 'POST').length, 1, 'genau eine Einreichung');
});

test('Adapter: Batch liefert denselben Text wie live, Kosten mit Batch-Faktor; Websuche/Chat-Gateway im Batch abgelehnt', async () => {
  const f = fakeOpenAi(); const db = new Db(':memory:'); const mgr = new BatchManager({ db });
  const ex = createExchange({ manager: mgr, provider: new OpenAiBatchProvider({ key: 'k', fetchImpl: f }), name: 'openai', idemKey: 'b:r', agentKey: 'b' });
  const env = { OPENAI_API_KEY: 'k', PRICE_OPENAI_IN_CENTS_PER_MTOK: '1000000', PRICE_OPENAI_OUT_CENTS_PER_MTOK: '2000000' };
  const def = { name: 'b', model: 'gpt-x', instructions_text: 'Schreibe.', max_output_tokens: 600 };
  const a = openai({ env, fetchImpl: async () => { throw new Error('kein Live-Aufruf'); }, dir: '.' });
  await assert.rejects(() => a.run({ definition: def, signal: new AbortController().signal, batch: ex }), { code: 'batch_pending' });
  f.st.status = 'completed'; f.st.lines = JSON.stringify({ custom_id: 'x', response: { status_code: 200, body: OUT } });
  const out = await a.run({ definition: def, signal: new AbortController().signal, batch: ex });
  assert.match(out.text, /Text/); assert.equal(out.costCents, Math.ceil((10 * 1 + 5 * 2) * 0.5));
  await assert.rejects(() => a.run({ definition: { ...def, web_search: true }, signal: new AbortController().signal, batch: ex }), (e) => e.hint === 'batch_nicht_moeglich');
});

test('Fehler: Anbieter lehnt ab, abgelaufen, fehlgeschlagen; kurzzeitiger Fehler beim Einreichen erlaubt Wiederholung', async () => {
  const f = fakeOpenAi(); const db = new Db(':memory:'); const mgr = new BatchManager({ db });
  const mk = (k) => createExchange({ manager: mgr, provider: new OpenAiBatchProvider({ key: 'k', fetchImpl: f }), name: 'openai', idemKey: k, agentKey: 'c' });
  f.st.fail = 503;
  await assert.rejects(() => mk('c:1').exchange(body), (e) => e.code === 'provider_error' && e.retryable === true);
  assert.equal(mgr.get('c:1'), null, 'nie abgeschickt: verworfen, Wiederholung möglich');
  f.st.fail = 401;
  await assert.rejects(() => mk('c:2').exchange(body), (e) => e.code === 'provider_auth' && e.retryable === false);
  f.st.fail = null; f.st.status = 'validating';
  await assert.rejects(() => mk('c:3').exchange(body), { code: 'batch_pending' });
  f.st.status = 'expired';
  await assert.rejects(() => mk('c:3').exchange(body), (e) => e.hint === 'batch_expired' && e.retryable === false);
  const g = fakeOpenAi(); const mg2 = new BatchManager({ db: new Db(':memory:') });
  const e4 = createExchange({ manager: mg2, provider: new OpenAiBatchProvider({ key: 'k', fetchImpl: g }), name: 'openai', idemKey: 'd:1', agentKey: 'd' });
  await assert.rejects(() => e4.exchange(body), { code: 'batch_pending' });
  g.st.status = 'failed';
  await assert.rejects(() => e4.exchange(body), (e) => e.hint === 'batch_failed');
});

test('Wiederholung nach Abschneiden: neue Stufe = eigener Schlüssel und eigene Einreichung; dieselbe Stufe wird nie doppelt eingereicht', async () => {
  const f = fakeOpenAi(); const db = new Db(':memory:'); let t = 1_000_000; const now = () => t;
  const events = []; const mgr = new BatchManager({ db, now });
  const mk = () => createExchange({ manager: mgr, provider: new OpenAiBatchProvider({ key: 'sk-test', fetchImpl: f }), name: 'openai', idemKey: 'a:run2', agentKey: 'a', now, trace: (e, x) => events.push([e, x]) });
  const ex = mk(); assert.equal(ex.resubmit, true);
  await assert.rejects(() => ex.exchange(body, { attempt: 0 }), (e) => e.code === 'batch_pending');
  await assert.rejects(() => mk().exchange(body, { attempt: 1 }), (e) => e.code === 'batch_pending');
  await assert.rejects(() => mk().exchange(body, { attempt: 1 }), (e) => e.code === 'batch_pending'); // erneute Abfrage derselben Stufe
  assert.equal(f.st.calls.filter((c) => c.path === '/v1/batches' && c.method === 'POST').length, 2, 'eine Einreichung je Stufe');
  assert.ok(db.get('SELECT 1 AS x FROM batches WHERE idem_key = ?', 'a:run2:a1'), 'Stufe 1 hat eigenen Schlüssel');
  assert.ok(events.some(([e, x]) => e === 'batch.state' && x.attempt === 1 && x.known === true) && events.some(([e]) => e === 'batch.after'));
});
