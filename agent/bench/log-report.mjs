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
/** Wachstum: Mittel der zweiten gegen Mittel der ersten Hälfte der Messreihe in Prozent (ab 4 Werten), sonst null. */
export function growthPct(a) {
  if (a.length < 4) return null; const h = Math.floor(a.length / 2), m = (x) => x.reduce((p, c) => p + c, 0) / x.length;
  const first = m(a.slice(0, h)), second = m(a.slice(a.length - h)); return first > 0 ? Math.round(((second - first) / first) * 1000) / 10 : null;
}
export function report(events) {
  const comp = {}; const C = (k) => (comp[k] ??= { runs: 0, ok: 0, error: 0, truncated: 0, inT: [], outT: [], limit: [], est: [], reasoning: 0, cached: 0 });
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
      case 'run.end': {
        if (e.code === 'batch_pending') { runs.pending = (runs.pending ?? 0) + 1; break; } // wartet nur auf den Anbieter, kein Fehler
        const c = C(e.agent ?? 'unbekannt'); c.runs++; if (e.state === 'succeeded') c.ok++; else c.error++;
        if (/antwort_abgeschnitten/.test(e.why ?? '')) c.truncated++;
        if (Number.isFinite(e.inTokens) && e.inTokens > 0) c.inT.push(e.inTokens); if (Number.isFinite(e.outTokens) && e.outTokens > 0) c.outT.push(e.outTokens);
        if (Number.isFinite(e.outLimit) && e.outLimit > 0) c.limit.push(e.outLimit); if (Number.isFinite(e.tokensEst) && e.tokensEst > 0) c.est.push(e.tokensEst);
        c.reasoning += e.reasoningTokens ?? 0; c.cached += e.cachedTokens ?? 0;
      }
      if (e.ev === 'run.end' && e.code !== 'batch_pending') { if (e.state === 'succeeded') { runs.ok++; add('Lauf gesamt (ms)', e.ms); add('Verschlüsseln (ms)', e.encryptMs); } else { runs.error++; const k = `${e.code}${e.why && e.why !== 'none' ? ':' + e.why : ''}`; err[k] = (err[k] ?? 0) + 1; } } break;
      case 'catalog.source': add('Catalog-Quelle (ms)', e.ms); break;
      case 'log.capped': capped++; break;
    }
  }
  const rows = Object.entries(phase).map(([k, a]) => ({ phase: k, n: a.length, median: q(a, 0.5), p95: q(a, 0.95), max: Math.max(...a) }));
  const components = Object.entries(comp).map(([name, c]) => ({ name, runs: c.runs, ok: c.ok, error: c.error, truncated: c.truncated, inMax: Math.max(0, ...c.inT), inLast: c.inT.at(-1) ?? null, inGrowthPct: growthPct(c.inT), outMax: Math.max(0, ...c.outT), outLast: c.outT.at(-1) ?? null, outGrowthPct: growthPct(c.outT), outLimit: c.limit.at(-1) ?? null, outUsePct: c.limit.length && c.outT.length ? Math.round((Math.max(...c.outT) / c.limit.at(-1)) * 100) : null, estMax: Math.max(0, ...c.est), reasoningTokens: c.reasoning, cachedTokens: c.cached }));
  return { components, events: events.length, runs, errors: err, attempts, truncatedAttempts: cuts, tokens: { measuredIn: inT, measuredOut: outT }, estimatedContextTokens: est, ratioMeasuredToEstimate: est && meas ? Math.round((meas / est) * 100) / 100 : null, capped, rows };
}
if (process.argv[1]?.endsWith('log-report.mjs')) {
  const dir = process.argv[2]; if (!dir) { console.error('Aufruf: node log-report.mjs <Protokollordner> [--md]'); process.exit(2); }
  const r = report(readEvents(dir));
  if (process.argv.includes('--md')) {
    console.log(`Ereignisse: ${r.events}, Läufe: ${r.runs.ok} erfolgreich, ${r.runs.error} fehlgeschlagen; Modellversuche: ${r.attempts} (davon abgeschnitten: ${r.truncatedAttempts})`);
    console.log(`Gemessene Tokens: ein ${r.tokens.measuredIn}, aus ${r.tokens.measuredOut}; Verhältnis gemessen/geschätzt (Eingabe): ${r.ratioMeasuredToEstimate ?? 'n/a'}\n`);
    console.log('| Komponente | Läufe | Fehler | abgeschnitten | Eingabe max | Eingabe zuletzt | Wachstum Eingabe | Ausgabe max | Limit | Limit genutzt | Wachstum Ausgabe | Denk-Token |\n|---|---|---|---|---|---|---|---|---|---|---|---|');
    for (const c of r.components) console.log(`| ${c.name} | ${c.runs} | ${c.error} | ${c.truncated} | ${c.inMax} | ${c.inLast ?? '–'} | ${c.inGrowthPct === null ? 'n/a (<4 Läufe)' : c.inGrowthPct + ' %'} | ${c.outMax} | ${c.outLimit ?? '–'} | ${c.outUsePct === null ? '–' : c.outUsePct + ' %'} | ${c.outGrowthPct === null ? 'n/a' : c.outGrowthPct + ' %'} | ${c.reasoningTokens} |`);
    console.log('\n| Phase | n | Median | p95 | Max |\n|---|---|---|---|---|'); for (const x of r.rows) console.log(`| ${x.phase} | ${x.n} | ${x.median} | ${x.p95} | ${x.max} |`);
    if (Object.keys(r.errors).length) console.log('\nFehler: ' + Object.entries(r.errors).map(([k, v]) => `${k}×${v}`).join(', '));
  } else console.log(JSON.stringify(r, null, 2));
}
