// Unified Knowledge, Phase 1 (ADR-CATALOG-031): konfigurationsbewusster Lebenszyklus der Anreicherung (A01–A08). Offline, ohne Netz.
import test from 'node:test';
import assert from 'node:assert/strict';
import { currentParts, staleReason, changedParts, lifecycleState, factSchemaHash, contentHashOf } from '../src/catalog/enrich/lifecycle.mjs';
import { isDue, nextRow, DAY } from '../src/catalog/enrich/queue.mjs';
import { LocalStore } from '../src/catalog/local-store.mjs';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const rule = { id: 'r1', name: 'R', enabled: true, type: 'article_url', extract: { title: true }, limits: { cacheDays: 7 } };
const def = { linkPolicy: { enabled: true, hosts: ['example.test'], paths: ['/a/'] }, factSchemas: [{ type: 'standing', naturalKey: ['rider'] }] };
const T0 = Date.UTC(2027, 0, 1);
const okRes = { status: 'ok', code: 'ok' };
const evaluate = (r = rule, d = def, v = () => '1', now = T0) => { const cur = currentParts(r, d, v); return { cur, row: { ...nextRow(undefined, okRes, cur.rule, now, { cur, contentHash: 'c1' }) } }; };

test('A01 erste Auswertung stempelt die Konfiguration (evalHash, Teile, Zeit)', () => {
  const { cur, row } = evaluate();
  assert.equal(row.state, 'completed'); assert.equal(row.evalHash, cur.eval); assert.equal(row.evaluatedMs, T0);
  assert.deepEqual(Object.keys(JSON.parse(row.parts)).sort(), ['adapter', 'factSchema', 'linkPolicy', 'rule']);
});
test('A02 unveränderte Konfiguration ist nicht fällig und nicht stale', () => {
  const { cur, row } = evaluate();
  assert.equal(isDue(row, rule, cur.rule, T0 + DAY, cur, 'c1'), false); assert.equal(staleReason(row, cur, { now: T0 + DAY, contentHash: 'c1' }), null);
});
test('A03 Regeländerung ⇒ stale_config und fällig', () => {
  const { row } = evaluate(); const r2 = { ...rule, extract: { title: true, description: true } }; const cur = currentParts(r2, def, () => '1');
  assert.equal(staleReason(row, cur, { now: T0 }), 'stale_config'); assert.equal(isDue(row, r2, cur.rule, T0, cur), true);
});
test('A04 Link-Richtlinie geändert ⇒ nur stale_config (Regel-Hash bleibt gleich)', () => {
  const { row } = evaluate(); const d2 = { ...def, linkPolicy: { ...def.linkPolicy, paths: ['/a/', '/b/'] } }; const cur = currentParts(rule, d2, () => '1');
  assert.equal(cur.rule, JSON.parse(row.parts).rule); assert.deepEqual(changedParts(row, cur), ['linkPolicy']); assert.equal(isDue(row, rule, cur.rule, T0, cur), true);
});
test('A05 Faktenschema geändert ⇒ stale_config; Adapterversion geändert ⇒ stale_adapter', () => {
  const { row } = evaluate(); const cur = currentParts(rule, { ...def, factSchemas: [{ type: 'standing', naturalKey: ['rider', 'season'] }] }, () => '1');
  assert.equal(staleReason(row, cur), 'stale_config'); assert.notEqual(factSchemaHash(def.factSchemas), factSchemaHash([])); assert.equal(factSchemaHash([]), 'none');
  assert.equal(staleReason(row, currentParts(rule, def, () => '2')), 'stale_adapter');
});
test('A06 geänderter Datensatz-Inhalt ⇒ stale_content; gleicher Inhalt nicht', () => {
  const { cur, row } = evaluate(); assert.equal(staleReason(row, cur, { now: T0, contentHash: 'c2' }), 'stale_content'); assert.equal(staleReason(row, cur, { now: T0, contentHash: 'c1' }), null);
  assert.equal(contentHashOf({ title: 'a', url: 'u' }), contentHashOf({ title: 'a', url: 'u', noise: 1 })); assert.notEqual(contentHashOf({ title: 'a' }), contentHashOf({ title: 'b' }));
});
test('A07 Ablauf der Cache-Zeit bleibt eigener Grund (expired); Altzeilen ohne Hash lösen keinen Abruf-Sturm aus', () => {
  const { cur, row } = evaluate(); assert.equal(staleReason(row, cur, { now: T0 + 8 * DAY }), 'expired');
  const legacy = { state: 'completed', configHash: cur.rule, lastOkMs: T0, evalHash: null };
  assert.equal(isDue(legacy, rule, cur.rule, T0 + DAY, cur, 'c1'), false); assert.deepEqual(changedParts(legacy, cur), []);
  assert.equal(isDue({ ...legacy, configHash: 'alt' }, rule, cur.rule, T0, cur), true);
});
test('A08 Fehlschlag behält die zuletzt erfolgreiche Auswertung; Zustände abbildbar', () => {
  const { cur, row } = evaluate(); const f = nextRow(row, { status: 'failed', code: 'timeout' }, cur.rule, T0 + 1, { cur: currentParts(rule, def, () => '2') });
  assert.equal(f.evalHash, row.evalHash); assert.equal(f.state, 'retry_pending'); assert.equal(f.attemptMs, T0 + 1);
  assert.equal(lifecycleState(undefined), 'pending'); assert.equal(lifecycleState(row), 'complete'); assert.equal(lifecycleState(row, null, { partial: true }), 'partial');
  assert.equal(lifecycleState(row, 'stale_adapter'), 'stale_adapter'); assert.equal(lifecycleState({ state: 'failed' }), 'failed'); assert.equal(lifecycleState({ state: 'not_applicable' }), 'not_applicable');
});
test('A09 lokale Queue speichert und liest die Lifecycle-Felder (Migration 3) ', () => {
  const dir = mkdtempSync(join(tmpdir(), 'lc-')); const s = new LocalStore(join(dir, 'l.db'));
  try { const { row } = evaluate(); s.queuePut('c', [{ source: 's', extId: '1', rule: 'r1', ...row }], T0);
    const got = s.queueRows('c').get('s|1|r1'); assert.equal(got.evalHash, row.evalHash); assert.equal(got.contentHash, 'c1'); assert.equal(got.evaluatedMs, T0); assert.equal(got.parts, row.parts);
  } finally { /* Datei je Zugriff geschlossen */ }
});
