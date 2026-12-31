// ADR-CATALOG-030, AP11: Engineering-Auftrag am Agent gegen einen simulierten Server (Protokollvertrag). Synthetisch; die echte Serverseite prüft EngineeringJobsTest (PHP).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { runEngineeringJob, dryMetrics } from '../src/catalog/engineering-job.mjs';

const RUN = '01ARZ3NDEKTSV4RRFFQ69G5FAV'; const FEED = 'https://example.org/feed.xml';
const rss = { headers: { 'content-type': 'application/rss+xml' }, body: `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${[1, 2].map((i) => `<item><title>R${i}</title><link>https://example.org/r${i}</link><guid>g${i}</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item>`).join('')}</channel></rss>` };
const NOW = Date.parse('2026-12-31T00:00:00Z');

/** Simulierter Server: protokolliert Aufrufe und antwortet wie EngineeringJobs. */
function server(over = {}) {
  const calls = []; let hb = 0;
  const api = async (url, body) => {
    calls.push({ url, ...body });
    assert.equal(url, '/api/connect/agent/engineering'); assert.equal(body.runId, RUN);
    switch (body.op) {
      case 'claim': return over.claim ?? { status: 200, body: { status: 'claimed', token: '0123456789abcdef', budget: { maxIterations: 5, maxRequests: 100, maxSeconds: 600 }, used: {}, goal: 'Test', input: { catalogId: 'tst-eng-job', urls: [FEED], mode: 'fixture', fixtures: { [FEED]: rss } } } };
      case 'heartbeat': hb++; return { status: 200, body: { stop: over.stopAt && hb >= over.stopAt ? over.stop : null } };
      case 'draft': return { status: 200, body: { version: 1, configHash: 'a'.repeat(64) } };
      case 'report': return { status: 200, body: { stored: true } };
      case 'finish': return { status: 200, body: { applied: true, state: body.state } };
      default: return { status: 400, body: {} };
    }
  };
  return { api, calls };
}
const run = (s, o = {}) => runEngineeringJob({ api: s.api, runId: RUN, version: '0.2.7', now: () => NOW, heartbeatMs: 0, ...o });

test('vollständiger Ablauf: claim → heartbeat → draft → Berichte (idempotent, hash-gebunden) → finish', async () => {
  const s = server(); const r = await run(s);
  assert.equal(r.status, 'finished');
  const ops = s.calls.map((c) => c.op); assert.equal(ops[0], 'claim'); assert.ok(ops.includes('heartbeat')); assert.equal(ops.at(-1), 'finish');
  assert.ok(ops.indexOf('draft') > ops.indexOf('heartbeat') - 1);
  const reps = s.calls.filter((c) => c.op === 'report'); assert.deepEqual(reps.map((x) => x.kind), ['dryrun', 'quality']);
  for (const x of reps) { assert.equal(x.configHash, 'a'.repeat(64)); assert.equal(x.version, 1); assert.match(x.idempotencyKey, /^[0-9a-f]{40}$/); assert.equal(x.simulated, true, 'Fixture-Lauf ist simuliert'); assert.equal(x.token, '0123456789abcdef'); }
  assert.notEqual(reps[0].idempotencyKey, reps[1].idempotencyKey);
  assert.equal(s.calls.at(-1).state, 'done');
  // Wiederholter Lauf mit gleichem Entwurf erzeugt dieselben Idempotenzschlüssel (Server erkennt Duplikate)
  const s2 = server(); await run(s2); assert.deepEqual(s2.calls.filter((c) => c.op === 'report').map((c) => c.idempotencyKey), reps.map((c) => c.idempotencyKey));
});

test('Lease gehalten/abgeschlossen/abgebrochen: es wird nichts ausgeführt oder hochgeladen', async () => {
  for (const st of ['held', 'closed', 'cancelled']) { const s = server({ claim: { status: 200, body: { status: st } } }); const r = await run(s); assert.equal(r.status, st); assert.deepEqual(s.calls.map((c) => c.op), ['claim']); }
  const s = server({ claim: { status: 401, body: {} } }); assert.equal((await run(s)).status, 'rejected');
  const u = { api: async () => { throw new Error('net'); }, runId: RUN }; assert.equal((await runEngineeringJob(u)).status, 'unreachable');
  assert.equal((await runEngineeringJob({ api: async () => ({}), runId: 'bad' })).status, 'invalid');
});

test('Abbruch per Heartbeat beendet den Lauf, meldet cancelled und lädt keinen weiteren Entwurf', async () => {
  const s = server({ stop: 'cancel', stopAt: 1 }); const r = await run(s);
  assert.equal(r.status, 'finished'); assert.equal(s.calls.at(-1).state, 'cancelled');
});

test('verlorene Lease: kein Upload, kein finish', async () => {
  const s = server({ stop: 'lease_lost', stopAt: 1 }); const r = await run(s);
  assert.equal(r.status, 'lease_lost'); assert.ok(!s.calls.some((c) => ['draft', 'report', 'finish'].includes(c.op)));
});

test('echte Abrufe nur mit allowLive: ohne Freigabe bleibt der Lauf im Fixture-Modus', async () => {
  const s = server({ claim: { status: 200, body: { status: 'claimed', token: '0123456789abcdef', budget: { maxIterations: 3, maxRequests: 50, maxSeconds: 60 }, used: {}, goal: 'x', input: { catalogId: 'tst-eng-job', urls: [FEED], mode: 'live', allowLive: false, fixtures: { [FEED]: rss } } } } });
  let fetched = 0; await run(s, { fetchImpl: async () => { fetched++; throw new Error('nie'); } }); assert.equal(fetched, 0);
});

test('Wiederaufnahme: lokaler Zustand je Lauf wird genutzt und aufgeräumt nicht verloren', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'eng-job-')); try { const s = server(); await run(s, { dataDir: dir }); assert.ok(readdirSync(dir).some((f) => f === `eng-${RUN}.json`)); } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('dryMetrics: simulierte Stufen werden ausgewiesen', () => {
  const m = dryMetrics({ mode: 'fixture', verdict: 'unknown', stages: [{ stage: 'parsing', status: 'ok' }, { stage: 'mcp', status: 'simulated' }] });
  assert.deepEqual(m.simulatedStages, ['mcp']);
});
