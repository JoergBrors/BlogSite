// Regelketten A–E (lokal, Replay-Modus A, isolierte Datenbank test_replay, keine Netzwerkzugriffe, keine Kosten):
//   A Security Intelligence = Szenarien multi, keycloak, community   · D Commvault = commvault   · E Apple = apple
//   (B Technische Dokumentation und C Release Intelligence: agent/test/rule-chains.test.mjs, laufen in `npm test`)
// Je Szenario: Replay-Treiber (echter Worker, echte Enrichment-Engine, echter Server-Code) → MCP-Prüfung → LLM-Anfrageprüfung.
// Ausgabe: artifacts/capability-coverage/chain-results.{json,md}. Statuswerte: PASS / FAIL / BLOCKED (Voraussetzung fehlt; zählt nicht als bestanden).
// Aufruf: PHP_INI=<php.ini mit PDO> node tools/capabilities/run-chains.mjs [A|D|E ...]
import { spawnSync } from 'node:child_process';
import { existsSync, writeFileSync, mkdirSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'artifacts/capability-coverage');
const FIX = join(ROOT, 'artifacts/blogsite-production-replay/fixtures');
const CHAINS = { A: { name: 'Security Intelligence', scenarios: ['multi', 'keycloak', 'community'] }, D: { name: 'Commvault', scenarios: ['commvault'] }, E: { name: 'Apple', scenarios: ['apple'] } };
const want = process.argv.slice(2).filter((x) => CHAINS[x]); const run = want.length ? want : Object.keys(CHAINS);
const php = process.env.PHP_BIN ?? 'php'; const ini = process.env.PHP_INI ? ['-c', process.env.PHP_INI] : [];
const sh = (cmd, args, env = {}) => spawnSync(cmd, args, { cwd: ROOT, encoding: 'utf8', timeout: 600_000, env: { ...process.env, ...env }, maxBuffer: 64 * 1024 * 1024 });
const count = (out) => { const p = /(\d+) PASS/.exec(out), f = /(\d+) FAIL/.exec(out), b = /(\d+) BLOCKED/.exec(out); return p && f ? { pass: +p[1], fail: +f[1], blockedChecks: b ? +b[1] : 0 } : null; }; // BLOCKED-Prüfungen zählen nicht als bestanden

const results = [];
if (!existsSync(FIX)) { for (const k of run) results.push({ chain: k, name: CHAINS[k].name, status: 'BLOCKED', reason: 'keine aufgezeichneten Fixtures (artifacts/…/fixtures); Aufzeichnung: tools/replay/record-fixtures.py' }); }
else for (const k of run) {
  const steps = [];
  for (const s of CHAINS[k].scenarios) {
    const d = sh('node', ['tools/replay/replay-driver.mjs', s], s === 'multi' ? { REPLAY_TICKS: '40' } : {});
    steps.push({ scenario: s, step: 'replay', ok: d.status === 0, detail: d.status === 0 ? '' : String(d.stderr).slice(-300) });
    if (d.status !== 0) continue;
    const mcpFile = `tools/replay/mcp-${s}.php`, llmFile = `tools/replay/llm-${s}.mjs`;
    for (const [step, r, re] of [['mcp', existsSync(join(ROOT, mcpFile)) && sh(php, [...ini, mcpFile]), /(\d+) PASS, (\d+) FAIL/], ['llm', existsSync(join(ROOT, llmFile)) && sh('node', [llmFile]), /(\d+) PASS, (\d+) FAIL/]]) {
      if (!r) { steps.push({ scenario: s, step, ok: false, blocked: true, detail: 'Prüfskript fehlt' }); continue; }
      const c = count(`${r.stdout}\n${r.stderr}`); steps.push({ scenario: s, step, ok: !!c && c.fail === 0, ...(c ?? {}), detail: c ? '' : String(r.stderr).slice(-300) });
    }
  }
  const failed = steps.filter((x) => !x.ok && !x.blocked), blocked = steps.filter((x) => x.blocked);
  results.push({ chain: k, name: CHAINS[k].name, status: failed.length ? 'FAIL' : blocked.length ? 'BLOCKED' : 'PASS', steps, pass: steps.reduce((a, x) => a + (x.pass ?? 0), 0), fail: steps.reduce((a, x) => a + (x.fail ?? 0), 0), blockedChecks: steps.reduce((a, x) => a + (x.blockedChecks ?? 0), 0) });
}
mkdirSync(OUT, { recursive: true });
writeFileSync(join(OUT, 'chain-results.json'), JSON.stringify({ generated: new Date().toISOString(), mode: 'replay (lokal, isolierte Testdatenbank, ohne Netz)', results }, null, 1));
const md = ['# Regelketten (lokal, Replay)', '', '| Kette | Status | Prüfungen bestanden | fehlgeschlagen | blockiert | Schritte |', '|---|---|---|---|---|---|', ...results.map((r) => `| ${r.chain} ${r.name} | ${r.status} | ${r.pass ?? '–'} | ${r.fail ?? '–'} | ${r.blockedChecks ?? '–'} | ${(r.steps ?? []).map((x) => `${x.scenario}/${x.step}:${x.ok ? 'ok' : x.blocked ? 'blocked' : 'FAIL'}`).join(' ') || r.reason} |`), ''];
writeFileSync(join(OUT, 'chain-results.md'), md.join('\n'));
console.log(md.join('\n')); process.exit(results.some((r) => r.status === 'FAIL') ? 1 : 0);
