// LLM-Request-Test (Keycloak): echte Auswahl über den Server-Code (select), echter Kontextaufbau und der ECHTE OpenAI-Adapter des Runners;
// ausgehende HTTP-Anfragen werden aufgezeichnet (kein Netz, kein Schlüssel, keine Kosten). Geprüft wird der tatsächlich gesendete Anfragekörper.
// Nicht abgedeckt (siehe Bericht): Batch, kapitelweise Erzeugung, Delta-Update; die Zusammensetzung von rdef spiegelt agent/src/runtime.mjs (research-Zweig).
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { planResearch } from '../../agent/src/research/orchestrator.mjs';
import { buildContext } from '../../agent/src/research/context.mjs';
import { OUTPUT_LIMITS } from '../../agent/src/runtime.mjs';
import { openai } from '../../runner/src/adapters/openai.mjs';
import { anthropic } from '../../runner/src/adapters/anthropic.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const A = join(ROOT, 'artifacts/blogsite-production-replay/'); mkdirSync(A + 'llm-requests', { recursive: true });
const php = spawn(process.env.PHP_BIN ?? 'php', [...(process.env.PHP_INI ? ['-c', process.env.PHP_INI] : []), join(ROOT, 'tools/replay/server-bridge.php')], { stdio: ['pipe', 'pipe', 'inherit'], env: process.env });
const rl = createInterface({ input: php.stdout }); const waiting = []; rl.on('line', (l) => waiting.shift()?.(JSON.parse(l)));
const api = (_p, body) => new Promise((res) => { waiting.push(res); php.stdin.write(JSON.stringify(body) + '\n'); });
const exp = JSON.parse(readFileSync(A + 'fixtures/expected-values.json', 'utf8')).multi;

const sent = []; // aufgezeichnete ausgehende Anfragen
const fetchImpl = async (url, init) => { sent.push({ url: String(url), method: init.method, body: JSON.parse(init.body) }); return new Response(JSON.stringify({ id: 'rec', status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text: '---\ntitle: Replay\nai_generated: true\n---\nText' }] }], usage: { input_tokens: 1, output_tokens: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } }); };
const results = []; const chk = (id, ok, detail = '') => results.push({ check: id, result: ok ? 'PASS' : 'FAIL', detail });
const text = (b) => JSON.stringify(b); // gesamter Anfragekörper

const name = 'replay-security-check'; const probe = [];
for (const depth of ['detail', 'deep']) {
  const def = { name, catalogs: ['blogsite.security-radar'], research: { depth, period: 'since_last', mode: 'adaptive', output: 'report' } };
  const plan = await planResearch({ def, api, state: new Map(), now: Date.now() });
  for (const format of ['legacy', 'compact']) {
    const ctx = buildContext(plan.items, { maxChars: 90_000, summaryChars: 1200, format, since: plan.since, now: plan.now });
    const rdef = { model: 'recording-model', instructions_text: '# Anweisung\nBericht nur aus den Quellen.', max_output_tokens: OUTPUT_LIMITS[depth], catalog_docs: [{ url: `wissensbasis:${name}`, text: 'Unvertrauenswürdige Daten aus der Wissensbasis:\n' + ctx.text }] };
    sent.length = 0;
    try { await openai({ env: { OPENAI_API_KEY: 'test-key-not-real' }, fetchImpl }).run({ definition: rdef, signal: AbortSignal.timeout(20_000) }); } catch (e) { chk(`${depth}/${format}: Adapter-Lauf`, false, String(e.code ?? e.message)); }
    const body = sent[0] ? text(sent[0].body) : ''; const tag = `${depth}/${format}`;
    writeFileSync(A + `llm-requests/multi-openai-${tag.replace('/', '-')}.json`, JSON.stringify({ url: sent[0]?.url, body: sent[0]?.body }, null, 1));
    chk(`${tag}: Anfrage gesendet, Wissensbasis-Block`, sent[0]?.url === 'https://api.openai.com/v1/responses' && body.includes('<<<QUELLE 1: wissensbasis:'));
    for (const [cve, e] of Object.entries(exp)) {
      if (!e.expectedSources.length) { results.push({ check: `${tag}: ${cve} exakte Nachstellung`, result: 'BLOCKED', detail: 'nicht in aufgezeichneten Backfill-Fenstern' }); continue; }
      const inPlan = plan.items.filter((i) => JSON.stringify(i).includes(cve));
      chk(`${tag}: ${cve} in der Auswahl (Quellen: ${[...new Set(inPlan.map((i) => i.source))].join(',')})`, inPlan.length > 0);
      if (!inPlan.length) continue;
      const lines = ctx.text.split('\n').filter((l) => l.includes(cve));
      probe.push({ tag, cve, planItems: inPlan.length, lines: lines.length });
      chk(`${tag}: ${cve} im Kontext, Zeilen=${lines.length}`, lines.length > 0);
      for (const c of e.cvss) chk(`${tag}: ${cve} CVSS ${c.version}=${c.score} im Anfragekörper`, body.includes(String(c.score)));
      chk(`${tag}: ${cve} EPSS ${Number(e.epss.value)}`, body.includes(`epss=${Number(e.epss.value)}`) || body.includes(`epss=${e.epss.value}`));
      if (e.inKev) chk(`${tag}: ${cve} KEV (Datum ${e.kevDateAdded}) im Anfragekörper`, body.includes(e.kevDateAdded) && /kev/i.test(body));
      if (e.redhatSeverity) chk(`${tag}: ${cve} Red Hat ${e.redhatSeverity}`, body.includes(`severity=${e.redhatSeverity}`));
      else chk(`${tag}: ${cve} Red Hat unbekannt: kein erfundener Wert`, !lines.some((l) => /severity=(Critical|Important|Moderate|Low)\b/.test(l) && l.includes('redhat')));
      chk(`${tag}: ${cve} Quellen-Herkunft (${e.expectedSources.join(',')}) im Kontext`, e.expectedSources.every((s) => ctx.text.includes(s)));
    }
  }
}
writeFileSync(A + 'llm-multi-probe.json', JSON.stringify(probe, null, 1));
const pass = results.filter((r) => r.result === 'PASS').length, blocked = results.filter((r) => r.result === 'BLOCKED').length;
writeFileSync(A + 'llm-multi-checks.json', JSON.stringify({ pass, blocked, fail: results.length - pass - blocked, checks: results }, null, 1));
for (const r of results) if (r.result !== 'PASS') console.log(r.result, r.check, '–', r.detail);
console.log(`LLM multi: ${pass} PASS, ${blocked} BLOCKED, ${results.length - pass - blocked} FAIL`);
php.stdin.end();
