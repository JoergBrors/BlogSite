// ADR-PLATFORM-013: Adapter-Registry und Test-Runner (Kern). Offline, produktiver Adaptercode, keine Live-Abrufe.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';
import { listAdapters, getAdapter, adapterImpl, runtimeInfo, health, TEST_KINDS } from '../src/adapters/registry.mjs';
import { runSuite, validateSuite, compareRuns, STATUSES } from '../src/adapters/runner.mjs';
import { listSuites, suitePath } from '../src/adapters/cli.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const load = (n) => JSON.parse(readFileSync(suitePath(n), 'utf8'));
const cap = JSON.parse(readFileSync(join(ROOT, 'tools/capabilities/coverage-map.json'), 'utf8')).map;

test('Registry: Discovery mit Version, Build, Capabilities, Schema, Abhängigkeiten, Testarten, Health; Nicht-Unterstütztes ausdrücklich', () => {
  const all = listAdapters(); assert.ok(all.length >= 8);
  for (const a of all) for (const k of ['id', 'type', 'version', 'agentVersion', 'build', 'capabilities', 'configSchema', 'dependencies', 'testKinds', 'health', 'supported', 'runnerBinding']) assert.ok(k in a, `${a.id}: ${k}`);
  const pdf = getAdapter('document.ocr'); assert.equal(pdf.supported, false); assert.equal(pdf.health.status, 'unsupported'); assert.match(pdf.note, /nicht unterstützt/);
  assert.equal(getAdapter('gibt-es-nicht'), null); assert.equal(health('gibt-es-nicht').status, 'unknown');
  for (const a of all) for (const k of a.testKinds) assert.ok(TEST_KINDS.includes(k));
  assert.equal(runtimeInfo().build, all[0].build);
});

test('Registry: Capability-IDs stammen aus der bestehenden Capability-Registry (Reuse First), Abhängigkeiten existieren', () => {
  const ids = new Set(listAdapters().map((a) => a.id));
  for (const a of listAdapters()) { for (const c of a.capabilities) assert.ok(cap[c], `${a.id}: Capability ${c} unbekannt`); for (const d of a.dependencies) assert.ok(ids.has(d), `${a.id}: Abhängigkeit ${d}`); }
  assert.equal(getAdapter('llm.providers').costBearing, true, 'kostenpflichtige Adapter sind gekennzeichnet');
});

test('Suites: deklarativ, versioniert, gültig; ungültige Suiten werden abgelehnt', async () => {
  for (const s of listSuites()) { assert.deepEqual(validateSuite(load(s.suite)), [], s.suite); assert.match(s.version, /^\d+\.\d+\.\d+$/); }
  assert.ok(validateSuite({ suite: 'x', version: '1', tests: [] }).length >= 3);
  assert.ok(validateSuite({ suite: 'abc', version: '1.0.0', tests: [{ id: 'a1', kind: 'nope', adapter: 'x', expect: {} }] }).some((e) => /Art unbekannt/.test(e)));
  await assert.rejects(() => runSuite({ suite: 'x' }), (e) => e.code === 'suite_invalid');
});

test('Transport-Fault-Suite und GMM-Parität laufen gegen den produktiven Code und bestehen', async () => {
  for (const n of ['transport-faults', 'source-parity-gmm']) { const r = await runSuite(load(n)); assert.equal(r.overall, 'PASS', `${n}: ${JSON.stringify(r.results.filter((x) => x.status !== 'PASS').map((x) => [x.testId, x.code, x.deviations]))}`); assert.equal(r.counts.FAIL, 0); assert.equal(r.mode, 'fixture'); }
});

test('Negativkontrolle: falsche Erwartung ergibt FAIL mit erwarteten/tatsächlichen Werten und Empfehlung', async () => {
  const s = load('transport-faults'); s.tests = s.tests.filter((t) => t.id === 'dns-failure'); s.tests[0].expect.transport = 'tls_failure';
  const r = await runSuite(s); assert.equal(r.overall, 'FAIL'); const x = r.results[0];
  assert.equal(x.status, 'FAIL'); assert.equal(x.category, 'transport'); assert.deepEqual(x.deviations[0], { field: 'transport', expected: 'tls_failure', actual: 'dns_failure', path: 'http.transport' }); assert.ok(x.recommendation);
  assert.ok(x.measures.requests >= 1);
});

test('Parität erkennt abweichende Aufrufe zwischen Codepfaden (Negativkontrolle)', async () => {
  const s = load('source-parity-gmm'); s.tests = [s.tests[0]]; const probe = adapterImpl('source.probe'); const orig = probe.run;
  probe.run = async (a, c) => orig({ input: { url: a.input.url + '&extra=1' } }, c); // anderer Pfad ruft eine andere URL ab
  try { const r = await runSuite(s); assert.equal(r.results[0].status, 'FAIL'); assert.ok(r.results[0].deviations.some((d) => d.field === 'requests')); } finally { probe.run = orig; }
});

test('Jede Ausführung hat eine neue executionId; gleicher Inhalt = gleicher contentHash; Berichte tragen Versionen, Hash, Zeiten, Versuch', async () => {
  const s = load('transport-faults'); s.tests = s.tests.slice(0, 3);
  const a = await runSuite(s); const b = await runSuite(s, { attempt: 2, runtimeId: 'rt-1' });
  assert.notEqual(a.executionId, b.executionId); assert.equal(a.configHash, b.configHash);
  assert.deepEqual(a.results.map((r) => r.contentHash), b.results.map((r) => r.contentHash), 'Inhalt identisch → deduplizierbar');
  assert.ok(b.results.every((r) => r.executionId === b.executionId && r.attempt === 2 && r.suiteVersion === '1.0.0' && r.runtime.id === 'rt-1' && r.startedAt && r.finishedAt));
  for (const st of [a.overall]) assert.ok(['PASS', 'FAIL', 'UNKNOWN'].includes(st)); for (const r of a.results) assert.ok(STATUSES.includes(r.status));
  const cmp = compareRuns(a, b); assert.deepEqual(cmp.regressions, []); assert.notEqual(cmp.from, cmp.to);
});

test('Nicht ausgeführt heißt nie PASS: live/integration = SKIPPED, nicht unterstützt = NOT_APPLICABLE, Gesamturteil höchstens UNKNOWN', async () => {
  const s = { suite: 'skip-suite', version: '1.0.0', tests: [
    { id: 'l1', kind: 'live', adapter: 'http.transport', hosts: ['www.example.org'], input: { url: 'https://www.example.org/' }, expect: {} },
    { id: 'i1', kind: 'integration', adapter: 'http.transport', expect: {} },
    { id: 'p1', kind: 'contract', adapter: 'document.ocr', expect: {} },
    { id: 'e1', kind: 'contract', adapter: 'enrichment.article_url', expect: {} },
    { id: 'u1', kind: 'contract', adapter: 'gibt.es.nicht', expect: {} }] };
  const r = await runSuite(s); const st = Object.fromEntries(r.results.map((x) => [x.testId, x.status]));
  assert.deepEqual(st, { l1: 'SKIPPED', i1: 'SKIPPED', p1: 'NOT_APPLICABLE', e1: 'NOT_APPLICABLE', u1: 'FAIL' });
  assert.equal(r.results[0].code, 'live_not_approved'); assert.equal(r.mode, 'live', 'Modus sichtbar');
  const only = await runSuite({ ...s, tests: s.tests.slice(0, 2) }); assert.equal(only.overall, 'UNKNOWN'); assert.equal(only.counts.PASS, 0);
});

test('Sicherheit: keine Query-Parameter/Tokens in Berichten; Fixture-Lauf nutzt kein Netz', async () => {
  const s = { suite: 'sec-suite', version: '1.0.0', tests: [{ id: 'q1', kind: 'fault', adapter: 'http.transport', input: { url: 'https://www.example.org/x?token=GEHEIM123&a=1' }, fault: { type: 'error', code: 'ENOTFOUND' }, expect: { transport: 'dns_failure' } }] };
  const realFetch = globalThis.fetch; let netCalls = 0; globalThis.fetch = (...a) => { netCalls++; return realFetch(...a); };
  try { const r = await runSuite(s); assert.equal(r.overall, 'PASS'); assert.ok(!JSON.stringify(r).includes('GEHEIM123'), 'Token nicht im Bericht'); assert.equal(netCalls, 0); } finally { globalThis.fetch = realFetch; }
});

test('GMM-Regression 0 Datensätze: Transportfehler ergibt nie ein PASS der abhängigen Qualitätsprüfungen', async () => {
  const s = load('source-parity-gmm'); s.tests = s.tests.filter((t) => t.id === 'gmm-zero-records-not-pass'); const r = await runSuite(s);
  assert.equal(r.results[0].status, 'PASS'); assert.equal(r.results[0].actual.verdict, 'fail'); assert.deepEqual(r.results[0].actual.sources['gmm-news'].causes, ['transport']);
});
