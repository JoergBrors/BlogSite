// Auswertung des Betriebsprotokolls (ADR-AGENT-009): Median/p95 je Phase, Token, Abschneidungen. Liest agent-*.log und *.log.gz.
// Aufruf: node agent/bench/log-report.mjs <Protokollordner> [--md]
import { readdirSync, readFileSync } from 'node:fs';
import { gunzipSync } from 'node:zlib';
import { join } from 'node:path';

const q = (a, p) => { if (!a.length) return null; const s = [...a].sort((x, y) => x - y); return s[Math.min(s.length - 1, Math.floor(p * s.length))]; };
export function readEvents(dir) {
  const out = [];
  for (const n of readdirSync(dir).sort()) {
    if (!/^agent-\d{4}-\d{2}-\d{2}\.log(\.gz)?$/.test(n)) continue;
    let t; try { t = readFileSync(join(dir, n)); if (n.endsWith('.gz')) t = gunzipSync(t); } catch { continue; }
    for (const l of t.toString('utf8').split('\n')) { if (!l) continue; try { out.push(JSON.parse(l)); } catch { /* beschädigte Zeile überspringen */ } }
  }
  return out;
}
export function report(events) {
  const phase = {}; const add = (k, v) => { if (Number.isFinite(v)) (phase[k] ??= []).push(v); };
  const runs = { ok: 0, error: 0 }, err = {}; let attempts = 0, cuts = 0, inT = 0, outT = 0, est = 0, meas = 0, capped = 0;
  for (const e of events) {
    switch (e.ev) {
      case 'run.start': add('Wartezeit bis Start (ms)', e.waitMs); break;
      case 'research.plan': add('Abruf/Auswahl (ms)', e.ms); break;
      case 'research.context': est += e.tokensEst ?? 0; add('Kontext geschätzte Tokens', e.tokensEst); add('Kontext Einträge', e.items); break;
      case 'llm.run': add('Modellaufruf gesamt (ms)', e.ms); break;
      case 'chapters.call': add(`Kapitelmodus ${e.kind} (ms)`, e.ms); break;
      case 'llm.attempt': attempts++; add('Modellversuch (ms)', e.ms); if (e.cut && e.cut !== 'no') cuts++; if (e.ok) { inT += e.inTokens ?? 0; outT += e.outTokens ?? 0; meas += e.inTokens ?? 0; add('Ausgabe-Tokens je Versuch', e.outTokens); } break;
      case 'run.end': if (e.state === 'succeeded') { runs.ok++; add('Lauf gesamt (ms)', e.ms); add('Verschlüsseln (ms)', e.encryptMs); } else { runs.error++; const k = `${e.code}${e.why && e.why !== 'none' ? ':' + e.why : ''}`; err[k] = (err[k] ?? 0) + 1; } break;
      case 'catalog.source': add('Catalog-Quelle (ms)', e.ms); break;
      case 'log.capped': capped++; break;
    }
  }
  const rows = Object.entries(phase).map(([k, a]) => ({ phase: k, n: a.length, median: q(a, 0.5), p95: q(a, 0.95), max: Math.max(...a) }));
  return { events: events.length, runs, errors: err, attempts, truncatedAttempts: cuts, tokens: { measuredIn: inT, measuredOut: outT }, estimatedContextTokens: est, ratioMeasuredToEstimate: est && meas ? Math.round((meas / est) * 100) / 100 : null, capped, rows };
}
if (process.argv[1]?.endsWith('log-report.mjs')) {
  const dir = process.argv[2]; if (!dir) { console.error('Aufruf: node log-report.mjs <Protokollordner> [--md]'); process.exit(2); }
  const r = report(readEvents(dir));
  if (process.argv.includes('--md')) {
    console.log(`Ereignisse: ${r.events}, Läufe: ${r.runs.ok} erfolgreich, ${r.runs.error} fehlgeschlagen; Modellversuche: ${r.attempts} (davon abgeschnitten: ${r.truncatedAttempts})`);
    console.log(`Gemessene Tokens: ein ${r.tokens.measuredIn}, aus ${r.tokens.measuredOut}; Verhältnis gemessen/geschätzt (Eingabe): ${r.ratioMeasuredToEstimate ?? 'n/a'}\n`);
    console.log('| Phase | n | Median | p95 | Max |\n|---|---|---|---|---|'); for (const x of r.rows) console.log(`| ${x.phase} | ${x.n} | ${x.median} | ${x.p95} | ${x.max} |`);
    if (Object.keys(r.errors).length) console.log('\nFehler: ' + Object.entries(r.errors).map(([k, v]) => `${k}×${v}`).join(', '));
  } else console.log(JSON.stringify(r, null, 2));
}
