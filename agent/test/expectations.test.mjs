import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { expectationChecks } from '../src/catalog/quality.mjs';

const def = { expectations: { facts: { championship_standing: { min: 36, max: 36 }, rookie_standing: { min: 10 } }, documents: { min: 2, byClass: { 600: { min: 2 } }, byContentType: { pdf: { min: 1 } } } } };
const dl = (facts, docs) => ({ stage: 'deeplinks', status: 'ok', out: { facts: { byType: facts }, documents: docs } });
const v = (r, id) => r.find((c) => c.id === id).verdict;

test('Erwartungen ohne Catalog-Angabe: not_applicable', () => { assert.deepEqual(expectationChecks({}, null).map((c) => c.verdict), ['not_applicable', 'not_applicable']); });
test('ohne Deep-Link-Lauf bleibt alles unknown, nie pass', () => { assert.deepEqual(expectationChecks(def, null).map((c) => c.verdict), ['unknown', 'unknown']); });
test('36/10 Fakten und Dokumentabdeckung inkl. PDF: pass', () => {
  const r = expectationChecks(def, dl({ championship_standing: 36, rookie_standing: 10 }, [{ code: 'ok', docClass: '600', type: 'html' }, { code: 'ok', docClass: '600', type: 'pdf' }]));
  assert.equal(v(r, 'expectations_facts'), 'pass'); assert.equal(v(r, 'expectations_documents'), 'pass');
});
test('verfehlte Zahlen und fehlendes PDF: fail mit Nachweis', () => {
  const r = expectationChecks(def, dl({ championship_standing: 37, rookie_standing: 9 }, [{ code: 'ok', docClass: '600', type: 'html' }, { code: 'ok', docClass: '125', type: 'html' }]));
  assert.equal(v(r, 'expectations_facts'), 'fail'); assert.equal(r[0].evidence[0].values.length, 2); assert.equal(r[0].evidence[0].values.filter((x) => !x.ok).length, 2);
  assert.equal(v(r, 'expectations_documents'), 'fail'); assert.match(r[1].why, /byContentType:pdf/); assert.match(r[1].why, /byClass:600/);
});
test('Schema-Verzeichnis für den Agent liegt vor und weist application/pdf aus', () => {
  const s = JSON.parse(readFileSync(new URL('../src/catalog/structured-schemas.json', import.meta.url), 'utf8'));
  assert.ok(s.contentTypes.accepted.includes('application/pdf')); assert.ok(s.schemas.factSchema.properties.naturalKey);
});
