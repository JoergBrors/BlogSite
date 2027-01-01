// Adapter-Rahmen für Extraktion (ADR-CATALOG-031, M4): Registry-Einträge, Discovery und die Fixture-Suite über den echten Runner. Kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runSuite, validateSuite } from '../src/adapters/runner.mjs';
import { getAdapter, listAdapters, health, adapterVersionOf } from '../src/adapters/registry.mjs';

const suite = JSON.parse(readFileSync(new URL('../suites/extraction-gmm.suite.json', import.meta.url), 'utf8'));

test('M4-01 Discovery: neue Adapter mit Version, Capabilities, Testarten, Health; OCR ausdrücklich nicht unterstützt', () => {
  for (const id of ['html.table', 'pdf.text', 'pdf.table', 'reference.links']) { const a = getAdapter(id); assert.ok(a, id); assert.equal(a.supported, true); assert.ok(a.version); assert.ok(a.capabilities.length); assert.equal(health(id).status, 'ready'); assert.ok(!a.testKinds.includes('live')); }
  assert.equal(getAdapter('pdf.table').dependencies[0], 'pdf.text'); assert.equal(getAdapter('document.ocr').supported, false); assert.equal(getAdapter('document.pdf'), null);
  assert.ok(listAdapters().length >= 12); assert.equal(adapterVersionOf('html.table'), null, 'Regel-/Providertyp-Version nur für enrichment.*');
});
test('M4-02 Suite extraction-gmm ist gültig und läuft vollständig durch (PASS nur mit Ausführungsnachweis)', async () => {
  assert.deepEqual(validateSuite(suite), []); const r = await runSuite(suite);
  const bad = r.results.filter((x) => x.status !== 'PASS').map((x) => `${x.testId}:${x.status}:${x.code}:${JSON.stringify(x.deviations ?? x.actual)?.slice(0, 200)}`); assert.deepEqual(bad, []);
  assert.equal(r.overall ?? r.status, 'PASS'); assert.equal(r.results.length, 10); assert.ok(r.executionId && r.results.every((x) => x.executionId === r.executionId && x.adapterVersion));
});
test('M4-03 eine verfälschte Erwartung wird als FAIL erkannt (kein Schein-PASS)', async () => {
  const s = structuredClone(suite); s.tests = s.tests.filter((t) => t.id === 'pdf-text-layer'); s.tests[0].expect.pages = 7; const r = await runSuite(s);
  assert.equal(r.results[0].status, 'FAIL'); assert.equal(r.results[0].code, 'expectation_mismatch');
});
