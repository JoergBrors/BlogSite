// Paritätstest: die Browser-Vorschau (public/assets/js/rules-sandbox.js) muss dieselben Datensätze erzeugen wie der Agent (ADR-CATALOG-019).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { normalizeItem, applyFilters } from '../src/catalog/adapters.mjs';

const sb = createRequire(import.meta.url)('../../public/assets/js/rules-sandbox.js');
const nvd = { cve: { id: 'CVE-2026-160641', published: '2026-12-27T23:18:03.560', lastModified: '2026-12-27T23:18:03.560', vulnStatus: 'Received', descriptions: [{ lang: 'en', value: 'Vim <b>editor</b> see https://example.org/x.' }],
  metrics: { cvssMetricV40: [{ cvssData: { baseScore: 5.7, baseSeverity: 'MEDIUM', vectorString: 'CVSS:4.0/AV:L' } }] }, weaknesses: [{ description: [{ value: 'CWE-78' }] }], references: [{ url: 'https://github.com/vim/vim/commit/e1' }, { url: 'http://insecure.example' }] } };
const v = (m) => `cve.metrics.cvssMetricV31[0].cvssData.${m}|cve.metrics.cvssMetricV40[0].cvssData.${m}`;
const map = { external_id: 'cve.id', title: 'cve.id', summary: 'cve.descriptions[0].value', canonical_url: 'cve.references[0].url', published_at: 'cve.published', updated_at: 'cve.lastModified', references: 'cve.references[].url', 'attr:cvss': v('baseScore'), 'attr:severity': v('baseSeverity'), 'attr:cwe': 'cve.weaknesses[0].description[0].value', 'attr:leer': 'cve.nichts' };

test('Sandbox und Agent: identische Datensätze (Pfade, Ersatzpfade, Kennzahlen, Verweise, Links im Text, Datum)', () => {
  const a = normalizeItem(nvd, { trust: 'official' }, map, { detectLinks: true }), b = sb.normalizeItem(nvd, { trust: 'official' }, map, { detectLinks: true });
  assert.deepEqual(JSON.parse(JSON.stringify(b)), JSON.parse(JSON.stringify(a)));
});

test('Sandbox und Agent: Filter verhalten sich gleich', () => {
  const rec = normalizeItem(nvd, { trust: 'official' }, map);
  for (const f of [[{ field: 'summary', op: 'contains', value: 'vim' }], [{ field: 'title', op: 'equals', value: 'cve-2026-160641' }], [{ field: 'summary', op: 'word', value: 'editor' }], [{ field: 'summary', op: 'not_contains', value: 'vim' }], [{ field: 'summary', op: 'word', value: 'edit' }]]) {
    assert.equal(sb.applyFilters(rec, f), applyFilters(rec, f), JSON.stringify(f));
  }
});

test('Sandbox run: Liste, Einzelobjekt, Diagnose bei falschem Pfad und ungültigem JSON', () => {
  const ok = sb.run(JSON.stringify({ vulnerabilities: [nvd] }), { items: 'vulnerabilities', map });
  assert.equal(ok.records.length, 1); assert.equal(ok.records[0].attributes.cvss, '5.7');
  assert.ok(ok.hints.some((h) => h.includes('attr:leer')), 'leeres Zielfeld wird gemeldet');
  assert.equal(sb.run(JSON.stringify(nvd), { map }, { single: true }).records.length, 1, 'Einzelobjekt bei Lookup');
  const bad = sb.run(JSON.stringify({ vulnerabilities: [nvd] }), { items: 'vulns', map });
  assert.match(bad.error, /keine Liste/); assert.deepEqual(bad.keys, ['vulnerabilities']);
  assert.match(sb.run('{kaputt', { map }).error, /Kein gültiges JSON/);
  assert.equal(sb.run(JSON.stringify([{ a: 1 }]), { map: { title: 'x' } }).records.length, 0);
  assert.equal(sb.getPath({ a: {} }, '__proto__.x'), undefined);
});

test('Sandbox und Agent: Datumsformate (TT.MM.JJJJ, ohne Zone, mehrdeutig) stimmen überein', () => {
  for (const d of ['01.12.2026', '31.12.2026 14:30', '31.02.2026', '12/01/2026', '2026-12-01 10:00:00', '2026-12-27T23:18:03.560', 'Tue, 01 Dec 2026 10:00:00 GMT', 'gestern', '']) {
    const m = { title: 't', published_at: 'd' }; assert.equal(sb.normalizeItem({ t: 'T', d }, { trust: 'official' }, m).published_at, normalizeItem({ t: 'T', d }, { trust: 'official' }, m).published_at, d);
  }
});
