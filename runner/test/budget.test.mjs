import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planBudget, estimateTokens, reasoningLikely } from '../src/budget.mjs';

test('Leiter: aufsteigend, begrenzt durch Obergrenze, ohne Duplikate', () => {
  assert.deepEqual(planBudget({ baseOutput: 8192, cap: 32000, inputTokensEst: 1000 }).ladder, [8192, 12288, 20480]);
  assert.deepEqual(planBudget({ baseOutput: 30000, cap: 32000, inputTokensEst: 1000 }).ladder, [30000, 32000]);
  assert.deepEqual(planBudget({ baseOutput: 32000, cap: 32000, inputTokensEst: 1000 }).ladder, [32000]);
  assert.equal(planBudget({ baseOutput: 100, cap: 32000, inputTokensEst: 0 }).ladder[0], 512, 'Untergrenze');
});
test('Reasoning-Modell: Reserve schon im ersten Versuch', () => {
  const p = planBudget({ baseOutput: 8000, cap: 32000, inputTokensEst: 1000, reasoning: true });
  assert.equal(p.ladder[0], 12000); assert.ok(p.reasons.includes('reasoning_reserve')); assert.ok(p.ladder.at(-1) <= 32000);
});
test('Kontextfenster: Leiter passt sich an, zu großer Kontext wird vorab abgelehnt; ohne Angabe keine Prüfung', () => {
  const p = planBudget({ baseOutput: 8192, cap: 32000, inputTokensEst: 90_000, contextWindow: 100_000 });
  assert.ok(p.fits && p.ladder.every((v) => v <= 100_000 * 0.95 - 90_000));
  const big = planBudget({ baseOutput: 8192, cap: 32000, inputTokensEst: 99_000, contextWindow: 100_000 });
  assert.equal(big.fits, false); assert.deepEqual(big.reasons, ['kontext_zu_gross']);
  assert.equal(planBudget({ baseOutput: 8192, cap: 32000, inputTokensEst: 5_000_000 }).fits, true, 'unbekanntes Fenster: nicht geraten');
});
test('Schätzung und Heuristik', () => {
  assert.equal(estimateTokens(4001), 1001); assert.equal(estimateTokens(-5), 0); assert.equal(estimateTokens(400, 2), 200);
  assert.ok(reasoningLikely('o3-mini') && reasoningLikely('gpt-5') && reasoningLikely('claude-x-thinking'));
  assert.ok(!reasoningLikely('gpt-4o') && !reasoningLikely('claude-sonnet-4'));
});
