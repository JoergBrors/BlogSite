// Lokale Bedienung des Adapter-Test-Runners (ADR-PLATFORM-013): node src/adapters/cli.mjs list | info | run <suite.json> [--only id,id] [--out berichte/]
import { readFileSync, mkdirSync, writeFileSync, readdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { resolve as resolvePath } from 'node:path';
import { listAdapters, runtimeInfo } from './registry.mjs';
import { runSuite } from './runner.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
export const suitePath = (name) => join(ROOT, 'suites', name.endsWith('.json') ? name : `${name}.suite.json`);
export const listSuites = () => readdirSync(join(ROOT, 'suites')).filter((f) => f.endsWith('.suite.json')).map((f) => { const s = JSON.parse(readFileSync(join(ROOT, 'suites', f), 'utf8')); return { file: f, suite: s.suite, version: s.version, tests: s.tests.length }; });

if (process.argv[1] && resolvePath(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [cmd, arg, ...rest] = process.argv.slice(2);
  if (cmd === 'list') console.log(JSON.stringify({ runtime: runtimeInfo(), adapters: listAdapters(), suites: listSuites() }, null, 2));
  else if (cmd === 'info') console.log(JSON.stringify(runtimeInfo(), null, 2));
  else if (cmd === 'run' && arg) {
    const only = rest.includes('--only') ? rest[rest.indexOf('--only') + 1].split(',') : undefined; const out = rest.includes('--out') ? rest[rest.indexOf('--out') + 1] : null;
    const rep = await runSuite(JSON.parse(readFileSync(suitePath(arg), 'utf8')), { only });
    if (out) { mkdirSync(out, { recursive: true }); writeFileSync(join(out, `${rep.suite}-${rep.executionId}.json`), JSON.stringify(rep, null, 1)); }
    console.log(JSON.stringify({ executionId: rep.executionId, suite: rep.suite, overall: rep.overall, counts: rep.counts, failed: rep.results.filter((r) => r.status === 'FAIL').map((r) => `${r.testId}: ${r.code}`) }, null, 1)); process.exitCode = rep.overall === 'FAIL' ? 1 : 0;
  } else { console.error('Verwendung: list | info | run <suite> [--only id,id] [--out ordner]'); process.exitCode = 2; }
}
