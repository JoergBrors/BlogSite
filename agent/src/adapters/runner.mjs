// Adapter-Test-Runner (ADR-PLATFORM-013): führt deklarative JSON-Suites gegen den produktiven Adaptercode aus (keine eigene HTTP-Implementierung).
// Fixture-Modus: kein Netz, keine Provider, keine KI-Kosten. Live nur mit ausdrücklicher Freigabe (allowLive + Host-Allowlist) – im Kern nicht implementiert (SKIPPED).
import { createHash, randomBytes } from 'node:crypto';
import { classifyError } from '../gateway/transport.mjs';
import { adapterImpl, getAdapter, TEST_KINDS, AGENT_VERSION, BUILD_COMMIT } from './registry.mjs';

export const STATUSES = Object.freeze(['PASS', 'FAIL', 'UNKNOWN', 'SKIPPED', 'NOT_APPLICABLE']);
export const CATEGORIES = Object.freeze(['runtime', 'security', 'transport', 'parsing', 'mapping', 'data_quality', 'configuration', 'harness']);
const sha = (v) => createHash('sha256').update(JSON.stringify(v)).digest('hex');
const PUB = async () => [{ address: '93.184.216.34', family: 4 }];
const mkErr = (code, name) => Object.assign(new TypeError('fetch failed'), { ...(name ? { name } : {}), cause: Object.assign(new Error(code), { code }) });

/** Schema-Prüfung der Suite (kompakt, ohne zusätzliche Bibliothek). @returns {string[]} Fehler */
export function validateSuite(s) {
  const e = []; const need = (c, m) => { if (!c) e.push(m); };
  need(s && typeof s === 'object', 'Suite fehlt'); if (!s || typeof s !== 'object') return e;
  need(/^[a-z0-9][a-z0-9.-]{2,60}$/.test(s.suite ?? ''), 'suite: ID ungültig'); need(/^\d+\.\d+\.\d+$/.test(s.version ?? ''), 'version: Semver erforderlich');
  need(Array.isArray(s.tests) && s.tests.length > 0 && s.tests.length <= 200, 'tests: 1–200 Einträge');
  const ids = new Set();
  for (const t of s.tests ?? []) {
    need(/^[a-z0-9][a-z0-9._-]{1,80}$/.test(t.id ?? ''), `test ${t.id}: ID ungültig`); need(!ids.has(t.id), `test ${t.id}: doppelt`); ids.add(t.id);
    need(TEST_KINDS.includes(t.kind), `test ${t.id}: Art unbekannt`); need(t.kind === 'parity' ? Array.isArray(t.paths) && t.paths.length >= 2 : typeof t.adapter === 'string', `test ${t.id}: adapter bzw. paths fehlt`);
    need(t.expect && typeof t.expect === 'object', `test ${t.id}: expect fehlt`);
  }
  return e;
}

/** Instrumentierter Transport: liefert Fixtures bzw. injizierte Fehler; protokolliert jeden Aufruf. */
function makeCtx(test, now) {
  const seen = []; let fixtureHits = 0; const fx = test.fixtures ?? {}; const fault = test.fault ?? null; const counters = { n: 0 };
  const faultFor = (u) => (fault && (!fault.url || fault.url === u) ? fault : null);
  const fetchImpl = async (u, init) => {
    seen.push({ url: String(u), method: String(init?.method ?? 'GET').toUpperCase(), redirect: init?.redirect ?? null }); counters.n++;
    const f = faultFor(String(u));
    if (f) {
      if (f.failFirst && counters.n > f.failFirst) { /* danach normal */ } else {
        if (f.type === 'error') throw mkErr(f.code);
        if (f.type === 'timeout') throw Object.assign(new Error('The operation was aborted due to timeout'), { name: 'TimeoutError' });
        if (f.type === 'status') return new Response('x', { status: f.status, headers: { 'content-type': 'text/plain' } });
        if (f.type === 'empty') return new Response('', { status: 200, headers: { 'content-type': f.contentType ?? 'application/json' } });
        if (f.type === 'redirect_loop') return new Response('', { status: 302, headers: { location: String(u) } });
        if (f.type === 'content_type') return new Response('x', { status: 200, headers: { 'content-type': f.contentType } });
        if (f.type === 'oversize') return new Response('x'.repeat(f.bytes ?? 2_000_000), { status: 200, headers: { 'content-type': 'application/json' } });
        if (f.type === 'body') return new Response(f.body, { status: 200, headers: { 'content-type': f.contentType ?? 'application/json' } });
      }
    }
    const hit = fx[String(u)] ?? fx[String(u).replace(/#.*$/, '')];
    if (!hit) throw Object.assign(new Error('fixture_missing'), { fixture: true });
    fixtureHits++; return new Response(typeof hit.body === 'string' ? hit.body : JSON.stringify(hit.body), { status: hit.status ?? 200, headers: hit.headers ?? { 'content-type': 'application/json' } });
  };
  const dns = test.dns ?? {};
  const resolve = dns.fail ? async () => { throw Object.assign(new Error('getaddrinfo ENOTFOUND'), { code: 'ENOTFOUND' }); } : dns.private ? async () => [{ address: dns.private === true ? '10.0.0.5' : dns.private, family: 4 }] : PUB;
  return { ctx: { fetchImpl, resolve, sleep: async () => {}, now }, seen, stats: () => ({ requests: seen.length, fixtureHits }) };
}

const subset = (exp, act, path = '') => { // Teilvergleich: alle erwarteten Felder müssen passen; liefert Abweichungen
  const bad = [];
  for (const [k, v] of Object.entries(exp ?? {})) { const a = act?.[k]; if (v && typeof v === 'object' && !Array.isArray(v)) bad.push(...subset(v, a, `${path}${k}.`)); else if (JSON.stringify(a) !== JSON.stringify(v)) bad.push({ field: `${path}${k}`, expected: v, actual: a ?? null }); }
  return bad;
};
const categoryOf = (code) => (/^(ssrf_blocked|host_not_allowed|invalid_url|robots_disallowed|blocked)$/.test(code) ? 'security' : /^(dns_failure|tcp_|tls_failure|timeout|too_many_redirects|too_large|empty_response|rate_limited|http_|network|budget_exhausted|decode_failed|type_not_allowed)/.test(code) ? 'transport' : /^(format|schema)$/.test(code) ? 'parsing' : 'runtime');

/** Einen Einzeltest ausführen; liefert den Bericht-Rumpf (ohne executionId/Zeiten). */
async function runTest(suite, t, o) {
  const base = { testId: t.id, kind: t.kind, name: t.name ?? t.id, adapterId: t.kind === 'parity' ? t.paths.join('+') : t.adapter };
  if (t.kind === 'live') return { ...base, status: o.allowLive === true && Array.isArray(t.hosts) && t.hosts.length ? 'SKIPPED' : 'SKIPPED', category: 'configuration', code: o.allowLive === true ? 'live_runner_not_implemented' : 'live_not_approved', recommendation: 'Live-Tests brauchen eine ausdrückliche Freigabe (allowLive), HTTPS, Host-Allowlist und Budgets; im Kern nicht implementiert. Kein PASS ohne Ausführung.' };
  if (t.kind === 'integration') return { ...base, status: 'SKIPPED', category: 'harness', code: 'integration_server_not_available', recommendation: 'Integrationstests gegen lokale Testserver folgen in einem späteren Schritt; nicht ausgeführt, daher kein PASS.' };
  const ids = t.kind === 'parity' ? t.paths : [t.adapter];
  for (const id of ids) { const a = getAdapter(id); if (!a) return { ...base, status: 'FAIL', category: 'harness', code: 'adapter_unknown', recommendation: `Adapter ${id} ist nicht registriert.` }; if (!a.supported) return { ...base, status: 'NOT_APPLICABLE', category: 'configuration', code: 'adapter_unsupported', recommendation: a.note ?? 'Adapter nicht unterstützt.' }; if (!a.testKinds.includes(t.kind)) return { ...base, status: 'NOT_APPLICABLE', category: 'configuration', code: 'kind_not_supported', recommendation: `Adapter ${id} unterstützt ${t.kind} nicht (Runner-Anbindung: ${a.runnerBinding}).` }; }
  const paths = []; const t0 = Date.now();
  for (const id of ids) {
    const { ctx, seen, stats } = makeCtx(t, o.now); let out; let err = null;
    try { out = await adapterImpl(id).run({ input: t.input ?? {} }, ctx); } catch (e) { err = e; }
    paths.push({ adapter: id, out, err, seen, stats: stats() });
  }
  const ms = Date.now() - t0;
  const first = paths[0]; const exception = paths.find((p) => p.err);
  if (exception) { const c = classifyError(exception.err); return { ...base, status: 'FAIL', category: 'harness', code: 'adapter_threw', cause: c.causes, recommendation: `Adapter ${exception.adapter} warf eine Ausnahme (${c.code}); Testfall oder Adapter prüfen.`, measures: { ms } }; }
  const measures = { ms, requests: paths.reduce((a, p) => a + p.stats.requests, 0), fixtureHits: paths.reduce((a, p) => a + p.stats.fixtureHits, 0), bytes: first.out.measures?.bytes ?? 0, cacheHits: 0, httpStatus: first.out.measures?.status ?? null };
  // Erwartete Werte je Pfad (bei Parität: dieselbe Erwartung für alle Pfade)
  const devs = paths.flatMap((p) => subset(t.expect.actual ?? t.expect, p.out.actual).map((d) => ({ ...d, path: p.adapter })));
  let parity = null;
  if (t.kind === 'parity') { const sets = paths.map((p) => JSON.stringify([...new Set(p.seen.map((s) => `${s.method} ${s.url} ${s.redirect}`))].sort())); parity = { identical: new Set(sets).size === 1, perPath: Object.fromEntries(paths.map((p) => [p.adapter, [...new Set(p.seen.map((s) => s.url))]])) }; if (!parity.identical) devs.push({ field: 'requests', expected: 'identische Aufrufe auf allen Pfaden', actual: parity.perPath }); if (paths.some((p) => p.seen.length === 0)) devs.push({ field: 'requests', expected: '≥1 Aufruf je Pfad', actual: 'Pfad ohne Aufruf' }); }
  const code = first.out.actual.transport ?? first.out.actual.code ?? 'ok';
  if (devs.length) return { ...base, status: 'FAIL', category: t.kind === 'parity' ? 'transport' : categoryOf(String(code)), code: 'expectation_mismatch', expected: t.expect, actual: first.out.actual, deviations: devs.slice(0, 10), cause: first.out.cause ?? [], measures, ...(parity ? { parity } : {}), recommendation: first.out.hint ?? 'Abweichung zwischen Erwartung und tatsächlichem Verhalten prüfen; kein stilles Anpassen der Erwartung.' };
  return { ...base, status: 'PASS', category: categoryOf(String(code)), code: String(code), expected: t.expect, actual: first.out.actual, cause: first.out.cause ?? [], measures, ...(parity ? { parity } : {}), recommendation: null };
}

/**
 * Suite ausführen. Jede Ausführung erhält eine neue executionId; Berichte tragen Adapter-/Runtime-Versionen, Konfigurationshash und Zeiten.
 * Identische Report-Inhalte haben denselben contentHash (Deduplizierung möglich), bleiben aber je executionId referenziert.
 * @param {object} suite @param {{only?:string[], allowLive?:boolean, now?:number, runtimeId?:string, attempt?:number}} [o]
 */
export async function runSuite(suite, o = {}) {
  const errs = validateSuite(suite); if (errs.length) throw Object.assign(new Error(`Suite ungültig: ${errs.slice(0, 3).join('; ')}`), { code: 'suite_invalid', errors: errs });
  const executionId = randomBytes(8).toString('hex'); const started = new Date(); const now = o.now ?? Date.now();
  const configHash = sha(suite).slice(0, 16); const results = [];
  for (const t of suite.tests) {
    if (o.only && !o.only.includes(t.id)) continue;
    const s0 = new Date(); let r;
    try { r = await runTest(suite, t, { ...o, now }); } catch (e) { r = { testId: t.id, kind: t.kind, adapterId: t.adapter ?? t.paths?.join('+'), status: 'FAIL', category: 'harness', code: 'runner_error', cause: classifyError(e).causes, recommendation: 'Interner Fehler des Runners; Lauf wiederholen und Laufzeit-Version prüfen.' }; }
    const a = t.kind === 'parity' ? null : getAdapter(t.adapter); const av = t.kind === 'parity' ? Object.fromEntries((t.paths ?? []).map((id) => [id, getAdapter(id)?.version ?? null])) : (a?.version ?? null); // Parität: Version je Pfad
    results.push({ ...r, executionId, suite: suite.suite, suiteVersion: suite.version, configHash, mode: t.kind === 'live' ? 'live' : 'fixture', attempt: o.attempt ?? 1, adapterVersion: av, adapterBuild: BUILD_COMMIT, runtime: { id: o.runtimeId ?? null, agentVersion: AGENT_VERSION, build: BUILD_COMMIT }, startedAt: s0.toISOString(), finishedAt: new Date().toISOString(), contentHash: sha({ ...r, measures: { ...(r.measures ?? {}), ms: 0 } }).slice(0, 16) });
  }
  const count = Object.fromEntries(STATUSES.map((s) => [s, results.filter((r) => r.status === s).length]));
  const overall = count.FAIL ? 'FAIL' : results.length && count.PASS === results.length ? 'PASS' : count.PASS ? 'UNKNOWN' : 'UNKNOWN'; // nur PASS, wenn alles bestanden; SKIPPED/N-A verhindern ein glattes PASS
  return { executionId, suite: suite.suite, suiteVersion: suite.version, configHash, startedAt: started.toISOString(), finishedAt: new Date().toISOString(), durationMs: Date.now() - started.getTime(), mode: results.some((r) => r.mode === 'live') ? 'live' : 'fixture', runtime: { id: o.runtimeId ?? null, agentVersion: AGENT_VERSION, build: BUILD_COMMIT }, overall, counts: count, results };
}

/** Vergleich zweier Ausführungen derselben Suite: Regressionen (PASS → nicht PASS) und Behebungen. Alte Berichte gelten nie als aktuelle Abnahme (executionId je Lauf). */
export function compareRuns(a, b) {
  const idx = (r) => Object.fromEntries(r.results.map((x) => [x.testId, x.status])); const x = idx(a); const y = idx(b);
  const regressions = Object.keys(y).filter((k) => x[k] === 'PASS' && y[k] !== 'PASS'); const fixed = Object.keys(y).filter((k) => x[k] && x[k] !== 'PASS' && y[k] === 'PASS');
  return { from: a.executionId, to: b.executionId, sameSuiteVersion: a.suiteVersion === b.suiteVersion, regressions, fixed, added: Object.keys(y).filter((k) => !(k in x)), removed: Object.keys(x).filter((k) => !(k in y)) };
}
