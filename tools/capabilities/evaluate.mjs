// Auswertung eines Testschritts (rein, ohne Seiteneffekte; getestet in agent/test/test-evaluation.test.mjs).
// Grundsatz (F-33): Jeder unerwartete Exit-Code, Timeout, Prozessabbruch oder nicht interpretierbare Bericht ergibt FAIL – nie PASS durch Fehlen von Fehlern.
// Statuswerte sind getrennt: PASS · FAIL · SKIP · BLOCKED · MANUAL · READY · STALE. Nur PASS zählt als bestanden.

export const STATUS = ['PASS', 'FAIL', 'SKIP', 'BLOCKED', 'MANUAL', 'READY', 'STALE'];
const ORDER = ['FAIL', 'STALE', 'BLOCKED', 'MANUAL', 'READY', 'SKIP', 'PASS']; // schlechtester zuerst: ein Teilergebnis darf das Gesamtergebnis nie beschönigen

const num = (o, re) => { const m = re.exec(o); return m ? +m[1] : null; };

/** Zählt aus dem Bericht des Node-Testläufers (`node --test`, Spec-Reporter). null = nicht interpretierbar. */
export function parseNode(out) {
  const pass = num(out, /^ℹ pass (\d+)/m), fail = num(out, /^ℹ fail (\d+)/m);
  if (pass === null || fail === null) return null;
  return { pass, fail, skip: (num(out, /^ℹ skipped (\d+)/m) ?? 0) + (num(out, /^ℹ todo (\d+)/m) ?? 0), cancelled: num(out, /^ℹ cancelled (\d+)/m) ?? 0 };
}

/** Zählt aus dem PHPUnit-Bericht. null = nicht interpretierbar. */
export function parsePhpunit(out) {
  const ok = /^OK \((\d+) tests?/m.exec(out); const okBut = /^OK, but .*\r?\n?Tests: (\d+)/m.exec(out); const t = /^Tests: (\d+)/m.exec(out);
  const total = ok ? +ok[1] : okBut ? +okBut[1] : t ? +t[1] : null; if (total === null) return null;
  const f = num(out, /Failures: (\d+)/) ?? 0, e = num(out, /Errors: (\d+)/) ?? 0, s = num(out, /Skipped: (\d+)/) ?? 0, i = num(out, /Incomplete: (\d+)/) ?? 0;
  return { pass: Math.max(0, total - f - e - s - i), fail: f + e, skip: s + i, cancelled: 0 };
}

/**
 * @param {{kind:'node'|'phpunit'|'script', exit:number|null, signal?:string|null, error?:{code?:string}|null, stdout?:string, stderr?:string,
 *          okExit?:number[], summary?:RegExp, blockedIfOutput?:RegExp, blockedExit?:number[], readyIfOutput?:RegExp}} r
 * @returns {{status:string, pass:number, fail:number, skip:number, blocked:number, reason:string}}
 */
export function evalStep(r) {
  const out = `${r.stdout ?? ''}\n${r.stderr ?? ''}`; const base = { pass: 0, fail: 0, skip: 0, blocked: 0 };
  if (r.error) return { ...base, fail: 1, status: 'FAIL', reason: r.error.code === 'ETIMEDOUT' ? 'Zeitüberschreitung' : `Prozessfehler (${r.error.code ?? 'unbekannt'})` };
  if (r.signal) return { ...base, fail: 1, status: 'FAIL', reason: `Prozess durch Signal ${r.signal} beendet` };
  if (r.exit === null || r.exit === undefined) return { ...base, fail: 1, status: 'FAIL', reason: 'kein Exit-Code' };
  const okExit = r.okExit ?? [0];
  if (r.kind === 'script') {
    if (r.blockedIfOutput?.test(out) && (r.blockedExit ?? [0]).includes(r.exit)) return { ...base, blocked: 1, status: 'BLOCKED', reason: 'Voraussetzung fehlt' };
    if (r.readyIfOutput?.test(out) && okExit.includes(r.exit)) return { ...base, status: 'READY', reason: 'Voraussetzungen erfüllt, nichts ausgeführt (READY ist kein bestandener Test)' };
    if (!okExit.includes(r.exit)) return { ...base, fail: 1, status: 'FAIL', reason: `unerwarteter Exit-Code ${r.exit}` };
    if (r.summary) { const m = r.summary.exec(out); if (!m) return { ...base, fail: 1, status: 'FAIL', reason: 'Bericht nicht interpretierbar' }; const p = +m[1], f = +m[2]; return f > 0 ? { ...base, pass: p, fail: f, status: 'FAIL', reason: `${f} Prüfungen fehlgeschlagen` } : p === 0 ? { ...base, fail: 1, status: 'FAIL', reason: 'keine Prüfung ausgeführt' } : { ...base, pass: p, status: 'PASS', reason: '' }; }
    return { ...base, pass: 1, status: 'PASS', reason: '' };
  }
  const c = r.kind === 'node' ? parseNode(out) : parsePhpunit(out);
  if (!c) return { ...base, fail: 1, status: 'FAIL', reason: 'Testbericht nicht interpretierbar' };
  const fail = c.fail + c.cancelled;
  if (fail > 0) return { pass: c.pass, fail, skip: c.skip, blocked: 0, status: 'FAIL', reason: `${fail} Tests fehlgeschlagen oder abgebrochen` };
  if (!okExit.includes(r.exit)) return { pass: c.pass, fail: 1, skip: c.skip, blocked: 0, status: 'FAIL', reason: `unerwarteter Exit-Code ${r.exit} ohne gemeldeten Testfehler` };
  if (c.pass === 0) return { pass: 0, fail: 1, skip: c.skip, blocked: 0, status: 'FAIL', reason: 'kein Test bestanden/ausgeführt' };
  return { pass: c.pass, fail: 0, skip: c.skip, blocked: 0, status: c.skip > 0 ? 'SKIP' : 'PASS', reason: c.skip > 0 ? `${c.skip} Tests übersprungen (zählen nicht als bestanden)` : '' };
}

/** Fasst Schritte zusammen: schlechtester Status gewinnt, Zähler werden vollständig addiert (auch blockierte Einzelprüfungen). */
export function aggregate(steps) {
  const sum = (k) => steps.reduce((a, s) => a + (s[k] ?? 0), 0);
  const status = steps.length ? ORDER.find((s) => steps.some((x) => x.status === s)) : 'FAIL';
  return { status, pass: sum('pass'), fail: sum('fail'), skip: sum('skip'), blocked: sum('blocked') };
}

/** Bindung an Stand: ein Ergebnis gilt nur für exakt dieselbe Commit-SHA, denselben Arbeitsbaum und dieselbe Fixture-Version. */
export function freshness(entry, now) {
  if (!entry?.provenance) return { stale: true, reason: 'keine Herkunftsangabe' };
  const p = entry.provenance, c = now;
  if (p.commit !== c.commit) return { stale: true, reason: 'anderer Commit' };
  if (p.workingTree !== c.workingTree) return { stale: true, reason: 'Arbeitsbaum geändert' };
  if (p.fixtureVersion !== c.fixtureVersion) return { stale: true, reason: 'andere Fixture-Version' };
  return { stale: false, reason: '' };
}
