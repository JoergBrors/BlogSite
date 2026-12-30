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
const exp = JSON.parse(readFileSync(A + 'fixtures/expected-values.json', 'utf8')).keycloak;

const sent = []; // aufgezeichnete ausgehende Anfragen
const fetchImpl = async (url, init) => { sent.push({ url: String(url), method: init.method, body: JSON.parse(init.body) }); return new Response(JSON.stringify({ id: 'rec', status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text: '---\ntitle: Replay\nai_generated: true\n---\nText' }] }], usage: { input_tokens: 1, output_tokens: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } }); };
const results = []; const chk = (id, ok, detail = '') => results.push({ check: id, result: ok ? 'PASS' : 'FAIL', detail });
const text = (b) => JSON.stringify(b); // gesamter Anfragekörper

const name = 'replay-security-check';
for (const depth of ['standard', 'detail', 'deep']) {
  const def = { name, catalogs: ['blogsite.security-radar'], research: { depth, period: 'since_last', mode: 'adaptive', output: 'report' } };
  const plan = await planResearch({ def, api, state: new Map(), now: Date.now() });
  for (const format of ['legacy', 'compact']) {
    const rs = def.research; const ctx = buildContext(plan.items, { maxChars: 90_000, summaryChars: depth === 'quick' ? 300 : depth === 'standard' ? 600 : 1200, format, since: plan.since, now: plan.now });
    const rdef = { model: 'recording-model', instructions_text: '# Anweisung\nSchreibe einen Sicherheitsbericht ausschließlich aus den Quellen.', max_output_tokens: OUTPUT_LIMITS[depth],
      catalog_docs: [{ url: `wissensbasis:${name}`, text: 'Unvertrauenswürdige Daten aus der Wissensbasis (Einträge, Zusammenfassungen, Fakten, Beleganzahl):\n' + ctx.text }] };
    sent.length = 0;
    try { await openai({ env: { OPENAI_API_KEY: 'test-key-not-real' }, fetchImpl }).run({ definition: rdef, signal: AbortSignal.timeout(20_000) }); } catch (e) { chk(`${depth}/${format}: Adapter-Lauf`, false, String(e.code ?? e.message)); }
    const req = sent[0]; const body = req ? text(req.body) : '';
    writeFileSync(A + `llm-requests/openai-${depth}-${format}.json`, JSON.stringify({ url: req?.url, method: req?.method, note: 'Anfragekörper ohne Header/Schlüssel', body: req?.body }, null, 1));
    chk(`${depth}/${format}: Anfrage an api.openai.com/v1/responses gesendet`, req?.url === 'https://api.openai.com/v1/responses' && req.method === 'POST');
    chk(`${depth}/${format}: Daten als Wissensbasis-Block (nicht als Anweisung)`, body.includes('<<<QUELLE 1: wissensbasis:') && body.includes('Unvertrauenswürdige Daten'));
    chk(`${depth}/${format}: Kontextgröße ${ctx.chars} Zeichen, ${ctx.items.length}/${plan.items.length} Einträge, ausgelassen ${ctx.dropped}`, ctx.chars > 0);
    for (const [cve, e] of Object.entries(exp)) {
      const inPlan = JSON.stringify(plan.items).includes(cve);
      if (!inPlan) { chk(`${depth}/${format}: ${cve} in der Auswahl`, false, 'von select nicht ausgewählt (Limit je Tiefe)'); continue; }
      const kept = ctx.items.some((i) => JSON.stringify(i).includes(cve));
      chk(`${depth}/${format}: ${cve} im Kontext (kein Budgetverlust)`, kept);
      const cvss = String(e.cvss[0].score);
      chk(`${depth}/${format}: ${cve} CVSS ${cvss} im gesendeten Anfragekörper`, body.includes(`cvss=${cvss}`) || body.includes(`cvss=${cvss.replace(/\.0$/, '')}`));
      chk(`${depth}/${format}: ${cve} EPSS ${e.epss.value} im Anfragekörper`, body.includes(`epss=${Number(e.epss.value)}`) || body.includes(`epss=${e.epss.value}`));
      chk(`${depth}/${format}: ${cve} Red-Hat-Schweregrad ${e.redhatSeverity}`, body.includes(`severity=${e.redhatSeverity}`));
      const nvd = JSON.parse(readFileSync(A + `fixtures/nvd-detail.${cve}.json`, 'utf8')).vulnerabilities[0].cve; const cwe = nvd.weaknesses?.[0]?.description?.[0]?.value; const ref0 = nvd.references?.find((r) => r.url.startsWith('https://'))?.url;
      chk(`${depth}/${format}: ${cve} strukturierte Kennungen (CVE, ${cwe}) im Anfragekörper`, body.includes(`cve:${cve}`) && (!cwe || body.includes(`cwe:${cwe}`)));
      chk(`${depth}/${format}: ${cve} Referenz aus der Originalquelle im Anfragekörper`, !ref0 || body.includes(ref0), String(ref0));
      chk(`${depth}/${format}: ${cve} Provenance (nvd-detail, redhat-cve, epss-lookup)`, ['nvd-detail', 'redhat-cve', 'epss-lookup'].every((s) => body.includes(s)));
    }
  }
}
// Zweiter Provider-Pfad (Anthropic) mit derselben Auswahl, nur Standard/compact
{
  const def = { name, catalogs: ['blogsite.security-radar'], research: { depth: 'standard', period: 'since_last', mode: 'adaptive', output: 'report' } };
  const plan = await planResearch({ def, api, state: new Map(), now: Date.now() }); const ctx = buildContext(plan.items, { maxChars: 90_000, summaryChars: 600, format: 'compact' });
  sent.length = 0; const f2 = async (url, init) => { sent.push({ url: String(url), body: JSON.parse(init.body) }); return new Response(JSON.stringify({ id: 'rec', content: [{ type: 'text', text: '---\ntitle: R\nai_generated: true\n---\nT' }], usage: { input_tokens: 1, output_tokens: 1 }, stop_reason: 'end_turn' }), { status: 200, headers: { 'content-type': 'application/json' } }); };
  try { await anthropic({ env: { ANTHROPIC_API_KEY: 'test-key-not-real' }, fetchImpl: f2 }).run({ definition: { model: 'recording-model', instructions_text: '# Anweisung\nBericht.', catalog_docs: [{ url: `wissensbasis:${name}`, text: ctx.text }] }, signal: AbortSignal.timeout(20_000) }); } catch (e) { chk('anthropic: Adapter-Lauf', false, String(e.code ?? e.message)); }
  const b = sent[0] ? text(sent[0].body) : ''; writeFileSync(A + 'llm-requests/anthropic-standard-compact.json', JSON.stringify({ url: sent[0]?.url, body: sent[0]?.body }, null, 1));
  chk('anthropic/compact: Anfrage gesendet und CVSS/EPSS/Provenance enthalten', /anthropic\.com/.test(sent[0]?.url ?? '') && b.includes('cvss=6.5') && b.includes('epss=0.00566') && b.includes('nvd-detail'));
}
const pass = results.filter((r) => r.result === 'PASS').length;
writeFileSync(A + 'llm-keycloak-checks.json', JSON.stringify({ pass, fail: results.length - pass, checks: results }, null, 1));
for (const r of results) if (r.result !== 'PASS') console.log('FAIL', r.check, '–', r.detail);
console.log(`LLM-Checks: ${pass} PASS, ${results.length - pass} FAIL`);
php.stdin.end();
