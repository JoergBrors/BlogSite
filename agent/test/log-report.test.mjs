import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { gzipSync } from 'node:zlib';
import { readEvents, report } from '../bench/log-report.mjs';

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
