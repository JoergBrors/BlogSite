#!/usr/bin/env node
// Führt Testgruppen aus (Dauerkommandos) und schreibt artifacts/capability-coverage/test-results.json.
// Aufruf: node tools/capabilities/run-groups.mjs --list | <gruppe>... | --all   (Umgebung: PHP_BIN, PHP_INI, OPENSSL_CONF wie in docs/CAPABILITIES.md)
// Auswertung: tools/capabilities/evaluate.mjs (getestet). Status getrennt: PASS · FAIL · SKIP · BLOCKED · MANUAL · READY · STALE; nur PASS zählt als bestanden.
// Jedes Ergebnis ist an vollständige Commit-SHA, Arbeitsbaumzustand, Testlauf-ID und Fixture-Version gebunden (F-35).
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { writeFileSync, mkdirSync, existsSync, readFileSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GROUPS } from './groups.mjs';
import { evalStep, aggregate } from './evaluate.mjs';
import { provenanceNow } from './provenance.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'); const OUT = join(ROOT, 'artifacts/capability-coverage');
const args = process.argv.slice(2);
if (args.includes('--list')) { for (const g of GROUPS) console.log(`${g.id.padEnd(10)} ${g.name.padEnd(22)} ${g.manual ? 'MANUAL' : g.cmds.map((c) => c.kind === 'script' ? `${c.cmd} ${c.args.join(' ')}` : `${c.kind}${c.cwd ? '@' + c.cwd : ''}:${c.all ? 'alle' : c.files.length + ' Dateien'}`).join(' + ')}${g.needs ? '  [braucht: ' + g.needs.join(', ') + ']' : ''}`); process.exit(0); }
const want = args.includes('--all') ? GROUPS.filter((g) => g.id !== 'e2e').map((g) => g.id) : args; const unknown = want.filter((w) => !GROUPS.some((g) => g.id === w));
if (!want.length || unknown.length) { console.error('Gruppen:', GROUPS.map((g) => g.id).join(', '), unknown.length ? `\nUnbekannt: ${unknown}` : ''); process.exit(2); }
const php = process.env.PHP_BIN ?? 'php'; const ini = process.env.PHP_INI ? ['-c', process.env.PHP_INI] : [];
const sh = (cmd, a, cwd) => spawnSync(cmd, a, { cwd: join(ROOT, cwd ?? '.'), encoding: 'utf8', timeout: 1_800_000, maxBuffer: 256 * 1024 * 1024, env: process.env, stdio: ['ignore', 'pipe', 'pipe'] });

function runStep(g, c, started) {
  let res, extra = {};
  if (c.kind === 'node') { const files = c.all ? String(JSON.parse(readFileSync(join(ROOT, c.cwd, 'package.json'), 'utf8')).scripts.test).replace(/^node --test\s+/, '').split(/\s+/) : c.files; res = sh('node', ['--test', ...files], c.cwd); }
  else if (c.kind === 'phpunit') res = sh(php, [...ini, 'vendor/bin/phpunit', '--no-progress', ...(c.all ? [] : c.files)]);
  else res = c.cmd === 'php' ? sh(php, [...ini, ...c.args]) : sh(c.cmd, c.args);
  let ev = evalStep({ kind: c.kind, exit: res.status, signal: res.signal, error: res.error, stdout: res.stdout, stderr: res.stderr, okExit: c.okExit, summary: c.summary, blockedIfOutput: c.blockedIfOutput, blockedExit: c.blockedExit, readyIfOutput: c.readyIfOutput });
  if (c.chainJson) { // Regelketten: Zähler aus dem Ergebnisbericht; veraltete Berichte (vor diesem Lauf erzeugt) sind ein Fehler
    try {
      const j = JSON.parse(readFileSync(join(ROOT, c.chainJson), 'utf8')); const cr = j.results ?? [];
      if (!cr.length || Date.parse(j.generated) < started) ev = { pass: 0, fail: 1, skip: 0, blocked: 0, status: 'FAIL', reason: 'Kettenbericht fehlt oder ist nicht aus diesem Lauf' };
      else { const sum = (k) => cr.reduce((a, x) => a + (x[k] ?? 0), 0); const blocked = sum('blockedChecks') + cr.filter((x) => x.status === 'BLOCKED' && !x.blockedChecks).length;
        const st = ev.status === 'FAIL' || cr.some((x) => x.status === 'FAIL') ? 'FAIL' : blocked ? 'BLOCKED' : 'PASS'; ev = { pass: sum('pass'), fail: sum('fail') + (st === 'FAIL' && !sum('fail') ? 1 : 0), skip: 0, blocked, status: st, reason: blocked ? `${blocked} Prüfungen blockiert (Voraussetzung fehlt, zählen nicht als bestanden)` : ev.reason }; }
    } catch { ev = { pass: 0, fail: 1, skip: 0, blocked: 0, status: 'FAIL', reason: 'Kettenbericht nicht lesbar' }; }
  }
  const label = c.kind === 'script' ? `${c.cmd} ${c.args.join(' ')}` : `${c.kind}${c.cwd ? '@' + c.cwd : ''} ${c.all ? '(alle)' : c.files.join(' ')}`;
  return { cmd: label, exit: res.status, signal: res.signal ?? null, quiet: !!c.quiet, ...ev, ...extra };
}

const runId = randomUUID(); const prov = provenanceNow(); const results = [];
for (const id of want) {
  const g = GROUPS.find((x) => x.id === id); const started = Date.now();
  if (g.manual) { results.push({ id, name: g.name, status: 'MANUAL', pass: 0, fail: 0, skip: 0, blocked: 0, steps: [], note: g.manual }); continue; }
  const steps = g.cmds.map((c) => runStep(g, c, started));
  // „quiet“-Schritte (Vor-/Nachbereitung) tragen nur bei Fehlern bei, nie zu den Zählern
  const counted = steps.filter((s) => !s.quiet || s.status === 'FAIL');
  const agg = aggregate(counted.map((s) => (s.quiet ? { status: s.status, fail: 1 } : s)));
  const r = { id, name: g.name, ...agg, steps, reasons: steps.filter((s) => s.reason).map((s) => `${s.cmd}: ${s.reason}`) };
  console.log(`${r.status.padEnd(8)} ${g.name}: ${r.pass} bestanden, ${r.fail} fehlgeschlagen, ${r.skip} übersprungen, ${r.blocked} blockiert${r.reasons.length ? ' – ' + r.reasons.join('; ') : ''}`); results.push(r);
}
mkdirSync(OUT, { recursive: true });
const prev = existsSync(join(OUT, 'test-results.json')) ? JSON.parse(readFileSync(join(OUT, 'test-results.json'), 'utf8')).groups ?? {} : {};
for (const r of results) prev[r.id] = { ...r, at: new Date().toISOString(), runId, provenance: prov };
writeFileSync(join(OUT, 'test-results.json'), JSON.stringify({ generated: new Date().toISOString(), runId, provenance: prov, groups: prev }, null, 1));
process.exit(results.some((r) => r.status === 'FAIL') ? 1 : 0);
