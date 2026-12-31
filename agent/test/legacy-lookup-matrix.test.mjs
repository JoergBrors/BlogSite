// legacy_lookup-Typmatrix (CVE, GHSA, MS-ADV): nur simulierte Antworten (synthetisch, gekennzeichnet); Einzel-/Batch-Abruf, Zwischenspeicher, Fehler, mehrere Quellen.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const resp = (b, status = 200) => ({ status, headers: new Headers({ 'content-type': 'application/json' }), arrayBuffer: async () => new TextEncoder().encode(b).buffer });
const T = {
  cve: { ids: ['CVE-2026-1111', 'CVE-2026-2222', 'CVE-2026-3333'], bad: 'CVE-26-77' },
  ghsa: { ids: ['GHSA-jfh8-c2jp-5v3q', 'GHSA-2222-3333-4444', 'GHSA-cccc-ffff-gggg'], bad: 'GHSA-zzzz-zzzz-zzzz' },
  adv: { ids: ['ADV260003', 'ADV260004', 'ADV260005'], bad: 'ADV12' },
};
const source = (type, over = {}) => ({ id: 's-' + type, type: 'json', url: `https://api.example.org/${type}?k={key}`, trust: 'official', enabled: true, lookup: { keyType: type, batch: 1, maxPerRun: 10, minIntervalMs: 0, cacheDays: 7, ...over }, rules: { items: 'items', map: { external_id: 'id', title: 'id', summary: 'text', 'attr:score': 'score' } } });
const rule = (type, ids = [`s-${type}`]) => ({ id: 'lk', name: 'LK', type: 'legacy_lookup', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'identifiers.' + type }, lookupSources: ids.map((s) => ({ catalogId: 'syn.cat', sourceId: s })), limits: { maxPerRun: 10, cacheDays: 7, minIntervalMs: 0 }, output: { target: 'enrichment.lk', includeProvenance: true, persistRawBody: false } });
const cat = (r) => ({ key: 'syn.enrich', visibility: 'public', definition: { id: 'syn.enrich', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules: [r] } } });
const rec = (ids) => ({ external_id: 'R-1', title: 'Meldung ' + ids.join(' '), summary: ids.join(' '), canonical_url: 'https://example.org/r1' });
const answer = (u) => { const ks = new URL(u).searchParams.get('k').split(','); return resp(JSON.stringify({ items: ks.map((id) => ({ id, text: 'Text ' + id, score: 5 })) })); };
const go = (type, r, srcs, ids, f, extra = {}) => { const done = extra.done ?? {}; return runEnrichment(cat(r), [rec(ids)], { fetchImpl: f, resolve: pub, sleep: async () => {}, findSource: (c, s) => (srcs[s] ? { source: srcs[s], catalogEnabled: true } : null), lookupDone: (id) => (done[id] ??= {}), ...extra }); };

for (const type of ['cve', 'ghsa']) {
  const { ids, bad } = T[type];
  test(`[synthetisch] ${type}: Einzelabruf je Kennung, Ergebnis mit Kennung, Referenz-/Kennungsfelder und Herkunft`, async () => {
    const urls = []; const o = await go(type, rule(type), { ['s-' + type]: source(type) }, ids, async (u) => { urls.push(u); return answer(u); });
    assert.deepEqual(urls.map((u) => new URL(u).searchParams.get('k')).sort(), [...ids].sort());
    const r = o.results.find((x) => x.ruleId === 'lk'); assert.equal(r.status, 'ok'); assert.equal(r.data.filter((e) => e.status === 'ok').length, 3);
    assert.deepEqual([...r.identifiers[type]].sort(), [...ids].sort());
  });
  test(`[synthetisch] ${type}: Batch (3 Kennungen in einer Adresse, nur gültige), ungültige Kennung gelangt nie in die Adresse`, async () => {
    const urls = []; await go(type, rule(type), { ['s-' + type]: source(type, { batch: 3 }) }, [...ids, bad], async (u) => { urls.push(u); return answer(u); });
    assert.equal(urls.length, 1, 'ein Abruf'); assert.equal(decodeURIComponent(urls[0].split('k=')[1]).split(',').length, 3); assert.ok(!urls[0].includes(bad));
  });
  test(`[synthetisch] ${type}: Obergrenze maxPerRun und Zwischenspeicher für Fehlschläge (404 ruht, Erfolg wird für V2 erneut geholt)`, async () => {
    const urls = []; const done = {};
    await go(type, rule(type), { ['s-' + type]: source(type, { maxPerRun: 2 }) }, ids, async (u) => { urls.push(u); return answer(u); }, { done });
    assert.equal(urls.length, 2, 'maxPerRun');
    const n404 = []; const d2 = {};
    const o = await go(type, rule(type), { ['s-' + type]: source(type) }, ids, async (u) => { n404.push(u); return resp('{}', 404); }, { done: d2 });
    assert.equal(n404.length, 3); assert.ok(o.results.find((x) => x.ruleId === 'lk').data.every((e) => e.status !== 'ok'));
    const again = []; await go(type, rule(type), { ['s-' + type]: source(type) }, ids, async (u) => { again.push(u); return answer(u); }, { done: d2 });
    assert.equal(again.length, 0, '404 am selben Tag nicht erneut');
  });
}
test('[synthetisch] Schlüsseltyp passt nicht zur Quelle → keytype_mismatch, kein Abruf', async () => {
  const urls = []; const o = await go('cve', rule('cve', ['s-ghsa']), { 's-ghsa': source('ghsa') }, T.cve.ids, async (u) => { urls.push(u); return answer(u); });
  assert.equal(urls.length, 0); assert.equal(o.results.find((x) => x.ruleId === 'lk').data[0].status, 'keytype_mismatch');
});
test('[synthetisch] 429 bricht ab (rate_limited), kaputtes JSON liefert kein „ok“', async () => {
  const urls = []; const o = await go('cve', rule('cve'), { 's-cve': source('cve') }, T.cve.ids, async (u) => { urls.push(u); return resp('x', 429); });
  assert.equal(urls.length, 1); assert.equal(o.results.find((x) => x.ruleId === 'lk').code, 'rate_limited');
  const b = await go('cve', rule('cve'), { 's-cve': source('cve') }, T.cve.ids, async () => resp('{kaputt'));
  assert.notEqual(b.results.find((x) => x.ruleId === 'lk').status, 'ok');
});
test('[synthetisch] mehrere Lookup-Quellen für eine Kennung: jede wird befragt, „Stop-if-found“ gibt es nicht (F-22, dokumentiert)', async () => {
  const urls = []; const a = source('cve'), b = { ...source('cve'), id: 's-cve2', url: 'https://api2.example.org/cve?k={key}' };
  await go('cve', rule('cve', ['s-cve', 's-cve2']), { 's-cve': a, 's-cve2': b }, ['CVE-2026-1111'], async (u) => { urls.push(u); return answer(u); });
  assert.equal(urls.length, 2, 'beide Quellen werden abgerufen, auch wenn die erste schon fand');
});
test('[synthetisch] MS-ADV: als Katalog-Lookup-Schlüssel gültig (KEY_TYPES), aber KEIN Kennungstyp der Anreicherung V2 → legacy_lookup mit identifiers.adv ruft nichts ab (F-22, dokumentiert)', async () => {
  const urls = []; const o = await go('adv', rule('adv'), { 's-adv': source('adv') }, T.adv.ids, async (u) => { urls.push(u); return answer(u); });
  assert.equal(urls.length, 0); assert.ok(!o.results.some((x) => x.status === 'ok'));
});
