import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { gzipSync } from 'node:zlib';
import { readEvents, report, growthPct } from '../bench/log-report.mjs';

test('Auswertung liest .log und .log.gz, ignoriert fremde/beschädigte Zeilen und fasst Phasen zusammen', () => {
  const dir = mkdtempSync(join(tmpdir(), 'lr-'));
  const L = (o) => JSON.stringify({ t: '2026-12-20T10:00:00Z', lvl: 'info', ...o });
  writeFileSync(join(dir, 'agent-2026-12-19.log.gz'), gzipSync([L({ ev: 'run.end', state: 'error', code: 'invalid_output', why: 'antwort_abgeschnitten:max_tokens' }), L({ ev: 'llm.attempt', ok: true, ms: 9000, inTokens: 1000, outTokens: 8192, cut: 'max_tokens' })].join('\n')));
  writeFileSync(join(dir, 'agent-2026-12-20.log'), [L({ ev: 'research.context', tokensEst: 900, items: 40 }), L({ ev: 'llm.attempt', ok: true, ms: 7000, inTokens: 1100, outTokens: 3000, cut: 'no' }), L({ ev: 'run.end', state: 'succeeded', ms: 12000, encryptMs: 20 }), 'kaputt{', ''].join('\n'));
  writeFileSync(join(dir, 'fremd.log'), L({ ev: 'run.end', state: 'succeeded', ms: 1 }));
  const r = report(readEvents(dir));
  assert.equal(r.events, 5); assert.deepEqual(r.runs, { ok: 1, error: 1 }); assert.equal(r.attempts, 2); assert.equal(r.truncatedAttempts, 1);
  assert.deepEqual(r.tokens, { measuredIn: 2100, measuredOut: 11192 }); assert.deepEqual(r.errors, { 'invalid_output:antwort_abgeschnitten:max_tokens': 1 });
  assert.equal(r.rows.find((x) => x.phase === 'Lauf gesamt (ms)').median, 12000);
});

test('Pro Komponente: Maximum, zuletzt, Wachstum und Limitauslastung der Token', () => {
  const e = (agent, i, o, lim, st = 'succeeded', why = 'none') => ({ ev: 'run.end', agent, state: st, ms: 1000, inTokens: i, outTokens: o, outLimit: lim, why, tokensEst: Math.round(i / 3) });
  const ev = [e('commvault', 6000, 3000, 8000), e('commvault', 6200, 3500, 8000), e('commvault', 7800, 4200, 8000), e('commvault', 9000, 7900, 8000), e('security', 2000, 800, 4096), e('commvault', 9500, 8000, 8000, 'error', 'antwort_abgeschnitten:max_output_tokens')];
  const r = report(ev); const c = r.components.find((x) => x.name === 'commvault');
  assert.deepEqual([c.runs, c.error, c.truncated, c.inMax, c.inLast, c.outMax, c.outLimit, c.outUsePct], [5, 1, 1, 9500, 9500, 8000, 8000, 100]);
  assert.equal(c.inGrowthPct, Math.round(((9250 - 6100) / 6100) * 1000) / 10, 'Mittel zweite Hälfte gegen erste Hälfte');
  assert.equal(r.components.find((x) => x.name === 'security').inGrowthPct, null, 'unter 4 Läufen kein Wachstum');
  assert.equal(growthPct([1, 2, 3]), null); assert.equal(growthPct([100, 100, 150, 150]), 50);
});

test('Wartender Batch (batch_pending) zählt nicht als Fehler oder Lauf', () => {
  const ev = [
    { ev: 'run.end', agent: 'commvault', state: 'error', code: 'batch_pending', why: 'none', retry: true },
    { ev: 'run.end', agent: 'commvault', state: 'succeeded', ms: 10, inTokens: 5944, outTokens: 5851, outLimit: 8000 },
  ];
  const r = report(ev); const c = r.components.find((x) => x.name === 'commvault');
  assert.deepEqual([r.runs.error, r.runs.ok, r.runs.pending, c.runs, c.error], [0, 1, 1, 1, 0]);
  assert.deepEqual(r.errors, {});
});
