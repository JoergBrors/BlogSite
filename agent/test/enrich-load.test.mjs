// Lastverhalten der Agent-Seite (SYNTHETISCH): 100 / 1.000 / 10.000 Datensätze durch die echte Engine mit Anfragebudget; Regressionsgrenzen, keine Leistungsversprechen.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const resp = (body) => ({ status: 200, headers: new Headers({ 'content-type': 'text/html' }), arrayBuffer: async () => new TextEncoder().encode(body).buffer });
const RULE = { id: 'art', name: 'A', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' },
  http: { method: 'GET', allowedHosts: ['www.heise.de'], allowedContentTypes: ['text/html'], maxBytes: 20_000, timeoutSeconds: 5, maxRedirects: 2 }, limits: { maxPerRun: 500, cacheDays: 7, minIntervalMs: 0 },
  extract: { title: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const cat = () => ({ key: 'blogsite.load', visibility: 'public', definition: { id: 'blogsite.load', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules: [RULE] } } });

for (const N of [100, 1000, 10000]) {
  test(`Last ${N} synthetische Datensätze: Budget hält (60 Anfragen), Rest aufgeschoben, nichts verloren, Laufzeit begrenzt`, async () => {
    const recs = Array.from({ length: N }, (_v, i) => ({ external_id: `SYN-${i}`, title: 'S' + i, summary: '', canonical_url: `https://www.heise.de/syn/${i}.html` }));
    let calls = 0; const t0 = Date.now();
    const r = await runEnrichment(cat(), recs, { fetchImpl: async () => { calls++; return resp('<html><head><title>S</title></head><body><main>CVE-2099-1</main></body></html>'); }, resolve: pub, sleep: async () => {} });
    const by = (s) => r.results.filter((x) => x.status === s).length;
    assert.equal(calls, 60, 'Anfragebudget je Lauf'); assert.equal(by('ok'), 60); assert.equal(by('deferred'), N - 60, 'jeder übrige Datensatz ist aufgeschoben gemeldet');
    assert.equal(r.results.length, N, 'kein Datensatz geht verloren');
    assert.equal(new Set(r.results.map((x) => x.recordKey ?? x.externalId ?? x.external_id)).size, N, 'keine doppelten Ergebnisse');
    assert.ok(Date.now() - t0 < 15_000, `Laufzeit ${Date.now() - t0} ms`);
  });
}
