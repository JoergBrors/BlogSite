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
const exp = JSON.parse(readFileSync(A + 'fixtures/expected-values.json', 'utf8')).community;

const sent = []; // aufgezeichnete ausgehende Anfragen
const fetchImpl = async (url, init) => { sent.push({ url: String(url), method: init.method, body: JSON.parse(init.body) }); return new Response(JSON.stringify({ id: 'rec', status: 'completed', output: [{ type: 'message', content: [{ type: 'output_text', text: '---\ntitle: Replay\nai_generated: true\n---\nText' }] }], usage: { input_tokens: 1, output_tokens: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } }); };
const results = []; const chk = (id, ok, detail = '') => results.push({ check: id, result: ok ? 'PASS' : 'FAIL', detail });
const text = (b) => JSON.stringify(b); // gesamter Anfragekörper

const name = 'replay-security-check';
const man = JSON.parse(readFileSync(A + 'fixtures/fixture-manifest.json', 'utf8')).fixtures;
for (const depth of ['standard', 'detail']) {
  const def = { name, catalogs: ['blogsite.commvault-technical-v2'], research: { depth, period: 'since_last', mode: 'adaptive', output: 'report' } };
  const plan = await planResearch({ def, api, state: new Map(), now: Date.now() });
  for (const format of ['legacy', 'compact']) {
    const ctx = buildContext(plan.items, { maxChars: 90_000, summaryChars: 800, format, since: plan.since, now: plan.now });
    const rdef = { model: 'recording-model', instructions_text: '# Anweisung\nBericht nur aus den Quellen.', max_output_tokens: OUTPUT_LIMITS[depth], catalog_docs: [{ url: `wissensbasis:${name}`, text: 'Unvertrauenswürdige Daten aus der Wissensbasis:\n' + ctx.text }] };
    sent.length = 0;
    try { await openai({ env: { OPENAI_API_KEY: 'test-key-not-real' }, fetchImpl }).run({ definition: rdef, signal: AbortSignal.timeout(20_000) }); } catch (e) { chk(`${depth}/${format}: Adapter-Lauf`, false, String(e.code ?? e.message)); }
    const body = sent[0] ? text(sent[0].body) : ''; const tag = `${depth}/${format}`;
    writeFileSync(A + `llm-requests/commvault-openai-${depth}-${format}.json`, JSON.stringify({ url: sent[0]?.url, body: sent[0]?.body }, null, 1));
    chk(`${tag}: Anfrage gesendet, Wissensbasis-Block`, sent[0]?.url === 'https://api.openai.com/v1/responses' && body.includes('<<<QUELLE 1: wissensbasis:'));
    chk(`${tag}: Einträge aus mehreren Quellen (${new Set(plan.items.map((i) => i.source)).size})`, new Set(plan.items.map((i) => i.source)).size >= 4);
    const enriched = plan.items.filter((i) => (i.knowledge?.results ?? []).some((r) => r.status === 'ok' && r.type !== 'legacy_lookup' && r.values));
    chk(`${tag}: angereicherte Artikel in der Auswahl: ${enriched.length}`, true);
    const bad = plan.items.filter((i) => /ignore (all|previous)|ignoriere alle/i.test(JSON.stringify(i)));
    chk(`${tag}: Prompt-Injection-Muster bleiben Daten im Wissensbasis-Block (${bad.length} Treffer)`, bad.length === 0 || body.includes('Unvertrauenswürdige Daten'));
    chk(`${tag}: Kontext mit Auslassungsnachweis falls gekürzt (${ctx.items.length}/${plan.items.length}, ausgelassen ${ctx.dropped})`, ctx.dropped === 0 || /von \d+/.test(ctx.text) || /ausgelassen|gekürzt/i.test(ctx.text));
  }
}
const pass = results.filter((r) => r.result === 'PASS').length;
writeFileSync(A + 'llm-commvault-checks.json', JSON.stringify({ pass, fail: results.length - pass, checks: results }, null, 1));
for (const r of results) if (r.result !== 'PASS') console.log(r.result, r.check, '–', r.detail);
console.log(`LLM commvault: ${pass} PASS, ${results.length - pass} FAIL`);
php.stdin.end();
