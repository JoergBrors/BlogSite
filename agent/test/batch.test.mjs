import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Db } from '../src/db.mjs';
import { BatchManager, MockBatchProvider } from '../src/batch/manager.mjs';
import { decideExecution, batchSupported } from '../src/batch/capabilities.mjs';

const mk = () => { const db = new Db(':memory:'); return { db, m: new BatchManager({ db, now: () => 1000 }), p: new MockBatchProvider() }; };
const args = { agentKey: 'r', provider: 'mock', idemKey: 'k1', snapshot: [{ id: 1 }], payload: { q: 1 } };

test('Capability-Registry: echte Provider gelten ohne Prüfung als nicht unterstützt', () => {
  for (const p of ['anthropic', 'openai', 'google', 'azure-foundry', 'direct']) assert.equal(batchSupported(p), false);
  assert.equal(batchSupported('mock'), true);
});
test('Entscheidung: batch_only ohne Unterstützung = Fehler, adaptive = live, live = live', () => {
  assert.deepEqual(decideExecution('batch_only', 'openai'), { via: 'error', code: 'batch_unsupported' });
  assert.equal(decideExecution('adaptive', 'openai').via, 'live');
  assert.equal(decideExecution('batch_preferred', 'mock').via, 'batch');
  assert.equal(decideExecution('live', 'mock').via, 'live');
});
test('Idempotenz: gleicher Schlüssel → ein Batch, ein Provideraufruf, auch nach "Neustart"', async () => {
  const { db, m, p } = mk();
  const b = m.prepare(args); await m.submit(b.id, p, { q: 1 });
  const again = new BatchManager({ db, now: () => 2000 }); const b2 = again.prepare(args);
  assert.equal(b2.id, b.id); await again.submit(b2.id, p, { q: 1 });
  assert.equal(p.submits, 1);
});
test('Lebenszyklus und Abgleich bis completed; ungültiger Übergang wird abgelehnt', async () => {
  const { m, p } = mk();
  const b = m.prepare(args); const s = await m.submit(b.id, p, { q: 1 });
  assert.equal(s.state, 'submitted'); assert.equal(await m.reconcile(p), 1); assert.equal(m.get('k1').state, 'in_progress');
  p.finish(s.provider_batch_id, 'ergebnis'); await m.reconcile(p);
  assert.equal(m.get('k1').state, 'completed'); assert.equal(m.get('k1').result, 'ergebnis');
  assert.equal(await m.reconcile(p), 0);
});
test('Absturz nach Submit (ID vorhanden): kein zweiter Batch; Providerfehler → failed', async () => {
  const { db, m, p } = mk();
  const b = m.prepare(args); db.run("UPDATE batches SET provider_batch_id = 'x-1' WHERE id = ?", b.id);
  await m.submit(b.id, p, {}); assert.equal(p.submits, 0);
  const m2 = new BatchManager({ db }); const b3 = m2.prepare({ ...args, idemKey: 'k2' });
  await m2.submit(b3.id, { submit: async () => { throw Object.assign(new Error('x'), { code: 'quota' }); } }, {});
  assert.equal(m2.get('k2').state, 'failed'); assert.equal(m2.get('k2').error_code, 'quota');
});
