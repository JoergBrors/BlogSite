// ACE-04..07: getrennte Telemetrie, atomarer Abschluss, vollständige Befunde, NOT_APPLICABLE statt UNKNOWN, MCP-Nachweis. Synthetisch, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runEngineeringJob } from '../src/catalog/engineering-job.mjs';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate, toFindings, findingStats, MAX_FINDINGS } from '../src/catalog/quality.mjs';

const RUN = '01ARZ3NDEKTSV4RRFFQ69G5FAV'; const FEED = 'https://example.org/feed.xml'; const NOW = Date.parse('2026-12-31T00:00:00Z');
const rss = { headers: { 'content-type': 'application/rss+xml' }, body: `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${[1, 2].map((i) => `<item><title>R${i}</title><link>https://example.org/r${i}</link><guid>g${i}</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item>`).join('')}</channel></rss>` };
const MCP_OK = { status: 'ok', tool: 'knowledge_get_item', checked: 2, ok: 2, fields: ['id'] };

function server(replay = true) {
  const calls = [];
  const api = async (_u, b) => { calls.push(b); switch (b.op) {
    case 'claim': return { status: 200, body: { status: 'claimed', token: '0123456789abcdef', budget: { maxIterations: 5, maxRequests: 100, maxSeconds: 600 }, used: {}, goal: 'T', input: { catalogId: 'tst-ace', urls: [FEED], mode: 'fixture', fixtures: { [FEED]: rss } } } };
    case 'heartbeat': return { status: 200, body: { stop: null } };
    case 'draft': return { status: 200, body: { version: 1, configHash: 'a'.repeat(64) } };
    case 'report': return { status: 200, body: { stored: true } };
    case 'replay': return replay ? { status: 200, body: { status: 'ok', isolated: true, committed: false, stages: { persistence: { status: 'ok', records: { new: 2, changed: 0, same: 0 }, enrichment: { stored: 0, rejected: 0 } }, knowledge: { status: 'ok', items: 2, withIdentifiers: 0 }, mcp: MCP_OK }, items: [{ id: 1, title: 'R1', url: 'https://example.org/r1' }, { id: 2, title: 'R2', url: 'https://example.org/r2' }] } } : { status: 503, body: {} };
    case 'finish': return { status: 200, body: { applied: true, state: b.state } };
    default: return { status: 400, body: {} }; } };
  return { api, calls };
}
const run = (s) => runEngineeringJob({ api: s.api, runId: RUN, version: '0.2.7', now: () => NOW, heartbeatMs: 0 });

test('ACE-04: Fixture-Lauf zählt keine externen Requests; Fixture-Zugriffe, Cache-Treffer und Laufzeit getrennt', async () => {
  const d = await runDryRun({ key: 'tst', visibility: 'public', definition: { schemaVersion: 1, id: 'tst', visibility: 'public', sources: [{ id: 'f', type: 'rss', url: FEED, enabled: true, rules: {} }] } }, { fixtures: { [FEED]: rss } });
  assert.equal(d.usage.externalRequests, 0); assert.ok(d.usage.fixtureHits >= 1); assert.equal(d.usage.requests, d.usage.fixtureHits, 'requests = alle Zugriffe der Fetch-Schicht (Altfeld)');
  assert.equal(d.dataSource.mode, 'fixture'); assert.equal(d.dataSource.externalRequests, 0); assert.ok(d.usage.durationMs >= 0 && 'cacheHits' in d.usage);
  const s = server(); await run(s);
  const fin = s.calls.find((c) => c.op === 'finish'); assert.equal(fin.used.requests, 0); assert.ok(fin.used.fixtureHits > 0); assert.ok(fin.used.wallMs >= 0);
  const hb = s.calls.filter((c) => c.op === 'heartbeat'); assert.ok(hb.length && hb.every((h) => 'fixtureHits' in h.used && 'wallMs' in h.used));
});

test('ACE-05: finaler Fortschritt und Abschluss in einem Aufruf; nie „running“ bei abgeschlossenem Auftrag', async () => {
  const s = server(); await run(s); const fin = s.calls.find((c) => c.op === 'finish');
  assert.equal(fin.state, 'done'); assert.equal(fin.progress.status, 'done'); assert.equal(fin.progress.final, true); assert.ok(fin.progress.steps > 0);
  assert.equal(s.calls.at(-1).op, 'finish', 'kein Heartbeat nach dem Abschluss');
});

test('ACE-06: MCP-Verfügbarkeit ist mit Server-Replay nachgewiesen, ohne Replay unbekannt; nicht Benötigtes ist NOT_APPLICABLE', async () => {
  const s = server(true); await run(s); const q = s.calls.find((c) => c.op === 'report' && c.kind === 'quality');
  const f = (id) => q.findings.find((x) => x.id === id);
  assert.equal(f('component:mcp_availability').verdict, 'pass'); assert.match(f('component:mcp_availability').detail, /2\/2/);
  assert.equal(f('component:server_replay_consistent').verdict, 'pass');
  const dry = s.calls.find((c) => c.op === 'report' && c.kind === 'dryrun');
  assert.equal(dry.findings.find((x) => x.id === 'stage:lookup').verdict, 'not_applicable'); assert.match(dry.findings.find((x) => x.id === 'stage:lookup').detail, /Lookup/);
  assert.equal(dry.findings.find((x) => x.id === 'stage:mcp').verdict, 'pass');
  const s2 = server(false); await run(s2); const q2 = s2.calls.find((c) => c.op === 'report' && c.kind === 'quality');
  assert.equal(q2.findings.find((x) => x.id === 'component:mcp_availability').verdict, 'unknown', 'ohne Replay nicht nachgewiesen');
  assert.ok(s2.calls.find((c) => c.op === 'report' && c.kind === 'dryrun').metrics.simulatedStages.includes('mcp'));
});

test('ACE-07: Befunde vollständig mit Messwert, Grenzwert, Belegen; Gesamtzahl und Abschneide-Kennzeichen; Grenzwerte im Bericht', async () => {
  const s = server(true); await run(s); const rep = s.calls.find((c) => c.op === 'report' && c.kind === 'quality');
  const m = rep.metrics; assert.equal(m.findingsTotal, rep.findings.length); assert.equal(m.findingsTruncated, false); assert.equal(m.byVerdict.not_applicable + m.byVerdict.pass + m.byVerdict.fail + m.byVerdict.unknown, m.findingsTotal);
  assert.ok(m.thresholds.source.minRecords === 1 && m.thresholds.component.maxRequests === 50);
  const rec = rep.findings.find((x) => x.id.endsWith(':records')); assert.equal(rec.value, 2); assert.equal(rec.threshold, 1); assert.equal(rec.op, 'min');
  const fresh = rep.findings.find((x) => x.id.endsWith(':freshness_days')); assert.ok(fresh.evidence?.length >= 1, 'konkreter Beleg');
  const fake = { sources: Array.from({ length: 20 }, (_, i) => ({ id: `s${i}`, checks: Array.from({ length: 40 }, (_, j) => ({ id: `c${j}`, scope: `s${i}`, verdict: j % 7 === 0 ? 'fail' : 'pass' })) })), rules: [], component: { checks: [] } };
  const st = findingStats(fake); assert.equal(st.findingsTotal, 800); assert.equal(st.findingsSent, MAX_FINDINGS); assert.equal(st.findingsTruncated, true);
  const list = toFindings(fake); assert.equal(list.length, MAX_FINDINGS); assert.equal(list[0].verdict, 'fail', 'schlechteste zuerst');
});

test('ACE-06: evaluate weist NOT_APPLICABLE aus und zählt es weder als bestanden noch als unbekannt', async () => {
  const cat = { key: 'tst', visibility: 'public', definition: { schemaVersion: 1, id: 'tst', visibility: 'public', sources: [{ id: 'f', type: 'rss', url: FEED, enabled: true, rules: {} }] } };
  const d = await runDryRun(cat, { fixtures: { [FEED]: rss } }); const q = evaluate(d, cat.definition, {}, { now: NOW });
  const c = q.component.checks.find((x) => x.id === 'source_consistency'); assert.equal(c.verdict, 'not_applicable'); assert.ok(c.why);
  assert.ok(!q.unknown.includes('component:source_consistency')); assert.ok(q.unknown.includes('component:mcp_availability'), 'ohne Replay bleibt MCP unbekannt');
});
