import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Db } from '../src/db.mjs';
import { QueueWorker } from '../src/queue-worker.mjs';
import { ensureAzureCertificate, AzureTokens, QueueApi } from '../src/azure.mjs';
import { startAzureMock } from '../../tests/e2e/azure-mock.mjs';

const ID = (n) => String(n).padStart(26, 'A');
const b64 = (o) => Buffer.from(JSON.stringify(o)).toString('base64');
async function env() {
  const dir = mkdtempSync(join(tmpdir(), 'qw-')); const cert = await ensureAzureCertificate(dir);
  const mock = await startAzureMock(); mock.register('rt', cert.certPem, 'processor'); mock.register('bs', cert.certPem, 'sender');
  const mk = (id) => new AzureTokens({ tenant: 't1', clientId: id, privatePem: readFileSync(join(dir, 'azure.key'), 'utf8'), certPem: cert.certPem, authority: mock.authority });
  const q = new QueueApi({ account: 'acct01', queue: 'jobs-a', tokens: mk('rt'), endpoint: mock.endpoint });
  const send = (o) => mock.queues.set('jobs-a', [...(mock.queues.get('jobs-a') ?? []), { id: 'm' + Math.random().toString(16).slice(2, 8), text: b64(o), visibleAt: 0, count: 0, receipt: '' }]);
  return { mock, q, send };
}
function worker({ q, jobs, runs = [], inbox = true }) {
  const db = new Db(':memory:'); const calls = []; const started = [];
  const central = { azureConfig: () => ({ account: 'acct01', queue: 'jobs-a', tenant: 't1', client_id: 'rt' }) };
  const repo = { get: (k) => (k === 'redaktion' ? { key: k } : null) };
  const sched = { runNow: (k, trig) => { started.push(trig); return { ok: true }; }, pump: () => {} };
  const api = async (path, body) => { calls.push(body); if (body.op === 'claim') { const j = jobs[body.jobId]; return j ? { status: 200, body: j } : { status: 404, body: {} }; } return { status: 200, body: { applied: true } }; };
  const w = new QueueWorker({ db, central, sched, repo, api, queueFor: () => q, now: Date.now, random: () => 0.5, maxDequeue: 3, visibilitySec: 30 });
  return { w, db, calls, started };
}

test('Queue-Worker: probe.ping end-to-end, Nachricht erst nach Server-Quittung gelöscht, Duplikat wird ohne zweite Ausführung verworfen', async () => {
  const { mock, q, send } = await env();
  try {
    const { w, calls, db } = worker({ q, jobs: { [ID(1)]: { op: 'probe.ping', payload: {}, component: null } } });
    const exp = Math.floor(Date.now() / 1000) + 600;
    send({ v: 1, jobId: ID(1), op: 'probe.ping', exp });
    assert.equal(await w.tick(), 1);
    assert.deepEqual(calls.map((c) => c.op === 'claim' ? 'claim' : c.state), ['claim', 'done']);
    assert.equal(mock.queues.get('jobs-a').length, 0);
    assert.equal(db.get('SELECT state FROM job_inbox WHERE job_id = ?', ID(1)).state, 'done');
    send({ v: 1, jobId: ID(1), op: 'probe.ping', exp }); w.nextPollMs = 0; // Zustellung wiederholt (at-least-once)
    await w.tick();
    assert.equal(calls.filter((c) => c.op === 'claim').length, 1, 'kein zweiter Abruf/Lauf');
    assert.equal(mock.queues.get('jobs-a').length, 0);
  } finally { await mock.close(); }
});

test('Queue-Worker: unbekannte Operation, abgelaufen, Poison, fremder/gelöschter Auftrag', async () => {
  const { mock, q, send } = await env();
  try {
    const { w, calls, db } = worker({ q, jobs: {} });
    const exp = Math.floor(Date.now() / 1000) + 600;
    send({ v: 1, jobId: ID(2), op: 'rm.rf', exp }); // nicht erlaubt → verworfen
    send({ v: 1, jobId: ID(3), op: 'probe.ping', exp: 5 }); // abgelaufen
    await w.tick();
    assert.equal(mock.queues.get('jobs-a').length, 0);
    assert.deepEqual(calls.map((c) => `${c.state}:${c.code}`), ['failed:expired']);
    const ev = db.all('SELECT kind, detail FROM queue_events ORDER BY id').map((e) => e.kind + ':' + e.detail);
    assert.ok(ev.includes('poll_ok:Anmeldung bei Azure und Abfrage erfolgreich') && ev.includes('received:2 Nachricht(en)'));
    assert.ok(ev.includes('discarded:Operation nicht erlaubt'), 'verworfene Nachricht wird protokolliert');
    assert.ok(ev.includes('job_failed:expired'));
    assert.ok(!JSON.stringify(ev).includes('rm.rf'), 'kein Nachrichteninhalt im Protokoll');
    send({ v: 1, jobId: ID(4), op: 'probe.ping', exp }); w.nextPollMs = 0; await w.tick(); // Server kennt ihn nicht (404) → verworfen
    assert.equal(mock.queues.get('jobs-a').length, 0);
    // Poison: Zustellungen über dem Limit
    send({ v: 1, jobId: ID(5), op: 'probe.ping', exp });
    const m = mock.queues.get('jobs-a')[0]; m.count = 3; w.nextPollMs = 0; await w.tick(); // wird mit count 4 geliefert
    assert.ok(calls.some((c) => c.state === 'poison' && c.code === 'max_dequeue'));
    assert.equal(mock.queues.get('jobs-a').length, 0);
  } finally { await mock.close(); }
});

test('Queue-Worker: Artikelauftrag startet Lauf der Komponente, hält die Nachricht bis zur Übertragung und quittiert dann', async () => {
  const { mock, q, send } = await env();
  try {
    const { w, db, calls, started } = worker({ q, jobs: { [ID(6)]: { op: 'article.draft.request', payload: { topic: 'X' }, component: 'redaktion' }, } });
    send({ v: 1, jobId: ID(6), op: 'article.draft.request', exp: Math.floor(Date.now() / 1000) + 600 });
    await w.tick();
    assert.deepEqual(started, ['job-' + ID(6)]);
    assert.equal(mock.queues.get('jobs-a').length, 1, 'Nachricht bleibt, solange der Lauf läuft');
    db.run("INSERT INTO runs (agent_key, run_key, config_version, trigger, trigger_id, state, max_attempts, available_ms, created_ms, transfer) VALUES ('redaktion','k',1,'command',?, 'succeeded', 1, 0, 0, 'pending')", 'job-' + ID(6));
    await w.tick(); assert.equal(mock.queues.get('jobs-a').length, 1, 'Ergebnis noch nicht übertragen');
    db.run("UPDATE runs SET transfer = 'delivered'"); await w.tick();
    assert.equal(mock.queues.get('jobs-a').length, 0);
    assert.deepEqual(calls.filter((c) => c.state).map((c) => c.state), ['running', 'result_received', 'done']);
  } finally { await mock.close(); }
});

test('Queue-Worker: Überarbeitungs- und Review-Aufträge sind erlaubte Operationen und starten die Komponente', async () => {
  const { mock, q, send } = await env();
  try {
    const exp = Math.floor(Date.now() / 1000) + 600;
    const { w, started } = worker({ q, jobs: { [ID(8)]: { op: 'article.review.request', payload: { slug: 'x', focus: 'facts' }, component: 'redaktion' }, [ID(9)]: { op: 'article.revise.request', payload: { slug: 'x', instruction: 'kürzer' }, component: 'redaktion' } } });
    send({ v: 1, jobId: ID(8), op: 'article.review.request', exp }); send({ v: 1, jobId: ID(9), op: 'article.revise.request', exp });
    await w.tick();
    assert.deepEqual(started.sort(), ['job-' + ID(8), 'job-' + ID(9)].sort());
  } finally { await mock.close(); }
});

test('Queue-Worker: Zugriff verweigert → Backoff mit Jitter, kein Absturz', async () => {
  const { mock, q } = await env();
  try {
    const { w } = worker({ q: { receive: async () => { throw Object.assign(new Error('x'), { code: 'queue_forbidden' }); } }, jobs: {} });
    const t0 = Date.now(); await w.tick();
    assert.equal(w.status().state, 'error'); assert.equal(w.lastError, 'queue_forbidden'); assert.ok(w.nextPollMs > t0 + 2000);
    assert.equal(await w.tick(), 0, 'während des Backoffs wird nicht erneut abgefragt');
  } finally { await mock.close(); }
});

import { runProbe } from '../src/probes.mjs';
test('Probes: Secret nur boolesch, Zeitplan-Vorschau, Azure-Peek und Fehlercodes', async () => {
  const central = { secretPresent: (r) => r === 'GOOGLE_API_KEY', azureConfig: () => null };
  assert.deepEqual(await runProbe({ type: 'secret', ref: 'GOOGLE_API_KEY' }, { central }), { code: 'ok', data: { present: true } });
  assert.deepEqual(await runProbe({ type: 'secret', ref: 'OPENAI_API_KEY' }, { central }), { code: 'ok', data: { present: false } });
  assert.equal((await runProbe({ type: 'secret', ref: 'sk-live-abc' }, { central })).code, 'bad_ref');
  const s = await runProbe({ type: 'schedule', schedule: { kind: 'interval', minutes: 60 } }, { now: () => Date.UTC(2026, 0, 1, 10, 0) });
  assert.equal(s.data.next.length, 3);
  assert.equal((await runProbe({ type: 'schedule', schedule: { kind: 'interval', minutes: 1 } })).code, 'invalid');
  assert.equal((await runProbe({ type: 'azure' }, { central })).code, 'not_configured');
  assert.equal((await runProbe({ type: 'nope' })).code, 'unsupported');
  const { mock, q } = await env();
  try {
    const c2 = { azureConfig: () => ({ account: 'acct01', queue: 'jobs-a', client_id: 'rt' }) };
    assert.equal((await runProbe({ type: 'azure' }, { central: c2, queueFor: () => q })).code, 'ok');
    assert.equal((await runProbe({ type: 'azure' }, { central: c2, queueFor: () => null })).code, 'no_certificate');
  } finally { await mock.close(); }
});
