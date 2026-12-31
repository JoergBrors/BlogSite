#!/usr/bin/env node
// Führt Testgruppen aus (Dauerkommandos) und schreibt artifacts/capability-coverage/test-results.json.
// Aufruf: node tools/capabilities/run-groups.mjs --list | <gruppe>... | --all   (Umgebung: PHP_BIN, PHP_INI, OPENSSL_CONF wie in docs/CAPABILITIES.md)
// Status je Gruppe: PASS · FAIL · SKIP (Tests ohne Fixtures übersprungen: zählt nicht als bestanden) · BLOCKED (Voraussetzung fehlt) · MANUAL (nur von Hand, nie automatisch).
import { spawnSync } from 'node:child_process';
import { writeFileSync, mkdirSync, existsSync, readFileSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GROUPS } from './groups.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'); const OUT = join(ROOT, 'artifacts/capability-coverage');
const args = process.argv.slice(2);
if (args.includes('--list')) { for (const g of GROUPS) console.log(`${g.id.padEnd(10)} ${g.name.padEnd(22)} ${g.manual ? 'MANUAL' : g.cmds.map((c) => c.kind === 'script' ? `${c.cmd} ${c.args.join(' ')}` : `${c.kind}${c.cwd ? '@' + c.cwd : ''}:${c.all ? 'alle' : c.files.length + ' Dateien'}`).join(' + ')}${g.needs ? '  [braucht: ' + g.needs.join(', ') + ']' : ''}`); process.exit(0); }
const want = args.includes('--all') ? GROUPS.filter((g) => g.id !== 'e2e').map((g) => g.id) : args; const unknown = want.filter((w) => !GROUPS.some((g) => g.id === w));
if (!want.length || unknown.length) { console.error('Gruppen:', GROUPS.map((g) => g.id).join(', '), unknown.length ? `\nUnbekannt: ${unknown}` : ''); process.exit(2); }
const php = process.env.PHP_BIN ?? 'php'; const ini = process.env.PHP_INI ? ['-c', process.env.PHP_INI] : [];
const sh = (cmd, a, cwd) => spawnSync(cmd, a, { cwd: join(ROOT, cwd ?? '.'), encoding: 'utf8', timeout: 1_800_000, maxBuffer: 256 * 1024 * 1024, env: process.env, stdin: 'ignore' });
const nodeCounts = (o) => { const g = (k) => +(new RegExp(`^ℹ ${k} (\\d+)`, 'm').exec(o)?.[1] ?? 0); return { pass: g('pass'), fail: g('fail'), skip: g('skipped') + g('todo') }; };
const phpCounts = (o) => { const t = /Tests: (\d+)/.exec(o), ok = /^OK \((\d+) tests?/m.exec(o), f = /Failures: (\d+)/.exec(o), e = /Errors: (\d+)/.exec(o), s = /Skipped: (\d+)/.exec(o); const total = ok ? +ok[1] : +(t?.[1] ?? 0); const fail = +(f?.[1] ?? 0) + +(e?.[1] ?? 0), skip = +(s?.[1] ?? 0); return { pass: Math.max(0, total - fail - skip), fail, skip }; };

const results = [];
for (const id of want) {
  const g = GROUPS.find((x) => x.id === id); const r = { id, name: g.name, status: 'PASS', pass: 0, fail: 0, skip: 0, steps: [] };
  if (g.manual) { results.push({ ...r, status: 'MANUAL', note: g.manual }); continue; }
  for (const c of g.cmds) {
    let res, counts;
    if (c.kind === 'node') { const files = c.all ? String(JSON.parse(readFileSync(join(ROOT, c.cwd, 'package.json'), 'utf8')).scripts.test).replace(/^node --test\s+/, '').split(/\s+/) : c.files; res = sh('node', ['--test', ...files], c.cwd); counts = nodeCounts(res.stdout + res.stderr); }
    else if (c.kind === 'phpunit') { res = sh(php, [...ini, 'vendor/bin/phpunit', '--no-progress', ...(c.all ? [] : c.files)]); counts = phpCounts(res.stdout + res.stderr); }
    else { res = c.cmd === 'php' ? sh(php, [...ini, ...c.args]) : sh(c.cmd, c.args); const out = res.stdout + res.stderr; counts = c.summary ? (() => { const m = c.summary.exec(out); return m ? { pass: +m[1], fail: +m[2], skip: 0 } : { pass: 0, fail: res.status === 0 ? 0 : 1, skip: 0 }; })() : { pass: res.status === 0 ? 1 : 0, fail: res.status === 0 ? 0 : 1, skip: 0 }; if (c.chainJson) { try { const cr = JSON.parse(readFileSync(join(ROOT, c.chainJson), 'utf8')).results; counts = { pass: cr.reduce((a, x) => a + (x.pass ?? 0), 0), fail: cr.filter((x) => x.status === 'FAIL').length + cr.reduce((a, x) => a + (x.fail ?? 0), 0), skip: 0 }; if (cr.some((x) => x.status === 'BLOCKED')) counts.blocked = true; } catch { counts = { pass: 0, fail: 1, skip: 0 }; } } if (c.blockedIfOutput?.test(out)) counts = { pass: 0, fail: 0, skip: 0, blocked: true }; }
    const label = c.kind === 'script' ? `${c.cmd} ${c.args.join(' ')}` : `${c.kind}${c.cwd ? '@' + c.cwd : ''} ${c.all ? '(alle)' : c.files.join(' ')}`;
    r.steps.push({ cmd: label, exit: res.status, ...counts }); if (c.quiet) { if (res.status !== 0) { r.status = 'FAIL'; r.fail++; } continue; } r.pass += counts.pass; r.fail += counts.fail; r.skip += counts.skip;
    if (counts.blocked) r.status = 'BLOCKED'; else if (counts.fail > 0 || (res.status !== 0 && counts.pass + counts.skip === 0) || res.error) r.status = 'FAIL';
  }
  if (r.status === 'PASS' && r.skip > 0) r.status = 'PASS (mit SKIP)'; if (r.status === 'PASS' && r.pass === 0) r.status = 'FAIL';
  console.log(`${r.status.padEnd(16)} ${g.name}: ${r.pass} bestanden, ${r.fail} fehlgeschlagen, ${r.skip} übersprungen`); results.push(r);
}
mkdirSync(OUT, { recursive: true });
let commit = ''; try { commit = spawnSync('git', ['rev-parse', '--short', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).stdout.trim(); } catch { /* ohne Commit-Angabe */ }
const prev = existsSync(join(OUT, 'test-results.json')) ? JSON.parse(readFileSync(join(OUT, 'test-results.json'), 'utf8')).groups ?? {} : {};
for (const r of results) prev[r.id] = { ...r, at: new Date().toISOString(), commit };
writeFileSync(join(OUT, 'test-results.json'), JSON.stringify({ generated: new Date().toISOString(), commit, groups: prev }, null, 1));
process.exit(results.some((r) => r.status === 'FAIL') ? 1 : 0);
