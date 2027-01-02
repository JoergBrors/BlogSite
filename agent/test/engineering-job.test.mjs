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
      case 'replay': if (over.replay === false) return { status: 503, body: {} }; return { status: 200, body: over.replayBody ?? { status: 'ok', isolated: true, committed: false, stages: { persistence: { status: 'ok', records: { new: 2, changed: 0, same: 0 }, enrichment: { stored: 0, rejected: 0 } }, knowledge: { status: 'ok', items: 2 }, mcp: { status: 'ok', tool: 'knowledge_get_item', checked: 2, ok: 2 } }, items: [{ id: 1, title: 'R1', summary: '', url: 'https://example.org/r1', source: 'x', identifiers: [], references: [] }, { id: 2, title: 'R2', summary: '', url: 'https://example.org/r2', source: 'x', identifiers: [], references: [] }] } };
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
  for (const x of reps) { assert.equal(x.configHash, 'a'.repeat(64)); assert.equal(x.version, 1); assert.match(x.idempotencyKey, /^[0-9a-f]{40}$/); assert.equal(x.simulated, false, 'alle Stufen real verarbeitet (Replay)'); assert.equal(x.token, '0123456789abcdef'); }
  assert.notEqual(reps[0].idempotencyKey, reps[1].idempotencyKey);
  assert.equal(s.calls.at(-1).state, 'done');
  // Jede Ausführung hat eine eigene executionId: dieselbe Entwurfsversion ergibt bei einer neuen Ausführung neue Schlüssel (kein Zusammenlegen mit veralteten Berichten)
  const s2 = server(); await run(s2); const r2 = s2.calls.filter((c) => c.op === 'report'); assert.notDeepEqual(r2.map((c) => c.idempotencyKey), reps.map((c) => c.idempotencyKey)); assert.notEqual(r2[0].metrics.executionId, reps[0].metrics.executionId);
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
  const dir = mkdtempSync(join(tmpdir(), 'eng-job-')); try { const s = server(); await run(s, { dataDir: dir }); assert.ok(readdirSync(dir).some((f) => /^eng-01ARZ3NDEKTSV4RRFFQ69G5FAV-[0-9a-f]{8}\.json$/.test(f))); } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('dryMetrics: simulierte Stufen werden ausgewiesen', () => {
  const m = dryMetrics({ mode: 'fixture', verdict: 'unknown', stages: [{ stage: 'parsing', status: 'ok' }, { stage: 'mcp', status: 'simulated' }] });
  assert.deepEqual(m.simulatedStages, ['mcp']);
});

test('AP12: Replay-Antwort des Servers macht Persistence/Knowledge/MCP real (ok), ohne Server bleiben sie simuliert und der Bericht ist als simuliert markiert', async () => {
  const s = server(); await run(s);
  const rep = s.calls.find((c) => c.op === 'report' && c.kind === 'dryrun'); const st = Object.fromEntries(rep.metrics.stages.map((x) => [x.stage, x.status]));
  assert.deepEqual([st.persistence, st.knowledge, st.mcp], ['ok', 'ok', 'ok']); assert.equal(rep.simulated, false); assert.deepEqual(rep.metrics.simulatedStages, []);
  assert.ok(s.calls.some((c) => c.op === 'replay' && c.version === 1 && Array.isArray(c.records) && c.records.length === 2), 'Datensätze gehen an den Replay');
  const s2 = server({ replay: false }); await run(s2);
  const r2 = s2.calls.find((c) => c.op === 'report' && c.kind === 'dryrun'); assert.equal(r2.simulated, true); assert.ok(r2.metrics.simulatedStages.includes('mcp'));
  const s3 = server({ replayBody: { status: 'blocked', code: 'private_not_replayed' } }); await run(s3);
  assert.equal(s3.calls.find((c) => c.op === 'report' && c.kind === 'dryrun').simulated, true);
  const s4 = server({ replayBody: { status: 'ok', stages: { persistence: { status: 'failed', records: { new: 1 }, enrichment: { rejected: 1 } }, knowledge: { status: 'failed' }, mcp: { status: 'failed' } }, items: [] } }); await run(s4);
  const r4 = s4.calls.find((c) => c.op === 'report' && c.kind === 'dryrun'); assert.ok(r4.findings.some((f) => f.id === 'stage:persistence' && f.verdict === 'fail'));
});

test('AP13: erneutes Testen — Seed (Entwurfsversion/aktive Definition) und bereits verbrauchtes Budget werden übernommen; eigener Zustand je Eingabe', async () => {
  const seed = { schemaVersion: 1, id: 'tst-eng-job', name: 'Seed', visibility: 'public', sources: [{ id: 'example-org-feed-xml', name: 'S', type: 'rss', url: FEED, enabled: false, trust: 'official' }] };
  const s = server({ claim: { status: 200, body: { status: 'claimed', token: '0123456789abcdef', budget: { maxIterations: 5, maxRequests: 100, maxSeconds: 600 }, used: { requests: 98, seconds: 10, iterations: 2 }, goal: 'x', seed, input: { catalogId: 'tst-eng-job', urls: [FEED], mode: 'fixture', fixtures: { [FEED]: rss } } } } });
  await run(s);
  const hb = s.calls.filter((c) => c.op === 'heartbeat').at(-1); assert.ok(hb.used.requests >= 98 && hb.used.iterations >= 2, 'Verbrauch ist kumulativ');
  const fin = s.calls.at(-1); assert.ok(['exhausted', 'done', 'failed'].includes(fin.state)); const dr = s.calls.find((c) => c.op === 'draft'); if (dr) assert.equal(dr.config.name, 'Seed', 'Seed ist die Ausgangskonfiguration');
});


test('alter Replay-Server darf bei stiller Record-/Knowledge-Kürzung nicht als bestanden gelten', async () => {
  const s = server({ replayBody: { status: 'ok', stages: { persistence: { status: 'ok', records: { new: 1, changed: 0, same: 0 }, enrichment: { stored: 0, rejected: 0 } }, knowledge: { status: 'ok', items: 1 }, mcp: { status: 'ok', checked: 1, ok: 1 } }, items: [{ id: 1, title: 'R1' }] } });
  await run(s);
  const report = s.calls.find((c) => c.op === 'report' && c.kind === 'dryrun');
  assert.equal(report.metrics.stages.find((s) => s.stage === 'persistence').status, 'failed');
  assert.equal(report.metrics.verdict, 'fail');
});
