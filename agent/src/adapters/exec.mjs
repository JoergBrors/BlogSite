// Befehl adapter.test (ADR-PLATFORM-013): führt deklarative Fixture-Suites lokal am Agent aus und liefert eine kompakte Quittung (≤ 2048 Zeichen).
// Nie Netz, nie Provider, nie KI: Live-Tests sind hier ausgeschlossen (allowLive wird nie gesetzt); Ergebnisse werden nie als PASS ausgegeben, wenn nichts lief.
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { listSuites, suitePath } from './cli.mjs';
import { runSuite } from './runner.mjs';

const ID = /^[a-z0-9][a-z0-9.-]{2,60}$/;

/** @param {{suite?:string, adapter?:string}} p @param {{dataDir?:string, runtimeId?:string}} [o] @returns {Promise<{code:string, data?:object}>} */
export async function runAdapterCommand(p, o = {}) {
  const suiteId = typeof p?.suite === 'string' ? p.suite : null; const adapter = typeof p?.adapter === 'string' ? p.adapter : null;
  if ((suiteId === null) === (adapter === null) || (suiteId && !ID.test(suiteId)) || (adapter && !/^[a-z0-9][a-z0-9._-]{1,64}$/.test(adapter))) return { code: 'invalid' };
  const suites = listSuites().filter((s) => (suiteId ? s.suite === suiteId : true));
  if (suiteId && suites.length === 0) return { code: 'unknown_suite' };
  const reports = [];
  for (const s of suites) {
    const suite = JSON.parse(readFileSync(suitePath(s.file), 'utf8'));
    const only = adapter ? suite.tests.filter((t) => t.adapter === adapter || (t.paths ?? []).includes(adapter)).map((t) => t.id) : undefined;
    if (adapter && only.length === 0) continue;
    reports.push(await runSuite(suite, { only, runtimeId: o.runtimeId ?? null })); // allowLive bleibt aus
  }
  if (reports.length === 0) return { code: 'no_tests' }; // Adapter ohne Testfälle: nichts behaupten
  const all = reports.flatMap((r) => r.results);
  const counts = { PASS: 0, FAIL: 0, UNKNOWN: 0, SKIPPED: 0, NOT_APPLICABLE: 0 }; for (const r of all) counts[r.status] = (counts[r.status] ?? 0) + 1;
  const overall = counts.FAIL ? 'FAIL' : counts.PASS === all.length ? 'PASS' : 'UNKNOWN';
  if (o.dataDir) { try { const d = join(o.dataDir, 'adapter-reports'); mkdirSync(d, { recursive: true }); for (const r of reports) writeFileSync(join(d, `${r.suite}-${r.executionId}.json`), JSON.stringify(r)); } catch { /* best effort */ } }
  const first = reports[0];
  const data = { x: first.executionId, s: reports.map((r) => r.suite).join(',').slice(0, 80), sv: first.suiteVersion, o: overall, c: counts, ms: reports.reduce((a, r) => a + r.durationMs, 0), m: 'fixture', b: String(first.runtime.build ?? '').slice(0, 12), v: String(first.runtime.agentVersion ?? '').slice(0, 12),
    f: all.filter((r) => r.status === 'FAIL').slice(0, 8).map((r) => `${r.testId}:${r.code}`.slice(0, 60)), k: all.filter((r) => r.status === 'SKIPPED' || r.status === 'NOT_APPLICABLE').slice(0, 6).map((r) => `${r.testId}:${r.status}`.slice(0, 60)) };
  return { code: 'ok', data };
}
