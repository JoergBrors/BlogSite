// F-21: kontrollierte JSON-API-Pagination (Seiten-, Ergebnis-, Request- und Größenlimits). Nur simulierte Antworten (synthetisch, gekennzeichnet); kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { pageUrl } from '../src/catalog/enrich/providers.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const resp = (o, status = 200) => ({ status, headers: new Headers({ 'content-type': 'application/json' }), arrayBuffer: async () => new TextEncoder().encode(typeof o === 'string' ? o : JSON.stringify(o)).buffer });
const PG = { mode: 'page', param: 'page', start: 1, maxPages: 5, maxResults: 50, maxTotalBytes: 1_000_000 };
const rule = (pagination, over = {}) => ({ id: 'api', name: 'API', type: 'json_api', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'identifiers.cve' }, url: 'https://api.example.org/v1/cve/{key}/refs', rules: { items: 'data', map: { external_id: 'id', title: 'name', summary: 'info' } },
  http: { method: 'GET', allowedHosts: ['api.example.org'], allowedContentTypes: ['application/json'], maxBytes: 3_000_000, timeoutSeconds: 10, maxRedirects: 1 }, limits: { maxPerRun: 5, cacheDays: 1, minIntervalMs: 0 }, output: { target: 'enrichment.api', includeProvenance: true, persistRawBody: false }, ...(pagination ? { pagination } : {}), ...over });
const cat = (r) => ({ key: 'blogsite.test-page', visibility: 'public', definition: { id: 'blogsite.test-page', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules: [r] } } });
const REC = { external_id: 'T-1', title: 'Test CVE-2026-11800', summary: '', canonical_url: 'https://example.org/t1' };
const run = (r, fetchImpl, sleeps = []) => runEnrichment(cat(r), [REC], { fetchImpl, resolve: pub, sleep: async (ms) => { sleeps.push(ms); } });
const res = (o) => { const r = o.results.find((x) => x.ruleId === 'api'); return r && Array.isArray(r.data) ? { ...r, data: r.data[0] } : r; }; // Daten je Kennung: Liste [{key, items, …}] – hier der erste Eintrag
const mk = (from, n) => Array.from({ length: n }, (_, i) => ({ id: `i${from + i}`, name: `Eintrag ${from + i}`, info: `Info ${from + i}` }));
const q = (u) => new URL(u).searchParams;
/** API mit `total` Einträgen, Seitengröße `size`, Parameter page (ab 1) */
const paged = (total, size = 10, calls = []) => async (u) => { calls.push(u); const p = Number(q(u).get('page') ?? 1); const all = mk(0, total); return resp({ data: all.slice((p - 1) * size, p * size) }); };

test('[synthetisch] ohne Pagination: erste Seite, höchstens 5 Ergebnisse, Ergebnisform unverändert (kompatibel)', async () => {
  const calls = []; const o = await run(rule(null), paged(30, 10, calls)); const d = res(o).data;
  assert.equal(calls.length, 1); assert.equal(d.items.length, 5); assert.deepEqual(Object.keys(d).sort(), ['items', 'key']);
});
test('[synthetisch] page-Modus: Seiten bis zur letzten (kürzere Seite), Gesamtzahl, vollständig', async () => {
  const calls = []; const o = await run(rule({ ...PG, size: 10, sizeParam: 'per_page' }), paged(25, 10, calls)); const r = res(o), d = r.data;
  assert.equal(r.status, 'ok'); assert.equal(calls.length, 3); assert.deepEqual(calls.map((u) => q(u).get('page')), ['1', '2', '3']); assert.ok(calls.every((u) => q(u).get('per_page') === '10'));
  assert.equal(d.items.length, 25); assert.equal(d.total, 25); assert.equal(d.pages, 3); assert.equal(d.complete, 'vollständig'); assert.equal(d.stoppedBy, undefined); assert.equal(r.requests, 3, 'jede Seite zählt als Anfrage');
});
test('[synthetisch] maxPages: bricht ab und kennzeichnet ausdrücklich unvollständig', async () => {
  const calls = []; const d = res(await run(rule({ ...PG, maxPages: 2, size: 10 }), paged(100, 10, calls))).data;
  assert.equal(calls.length, 2); assert.equal(d.items.length, 20); assert.equal(d.complete, 'unvollständig (maxPages)'); assert.equal(d.stoppedBy, 'maxPages');
});
test('[synthetisch] maxResults: nie mehr Ergebnisse als erlaubt, unvollständig gekennzeichnet', async () => {
  const d = res(await run(rule({ ...PG, maxResults: 15, size: 10 }), paged(100))).data;
  assert.equal(d.items.length, 15); assert.equal(d.complete, 'unvollständig (maxResults)'); assert.equal(d.stoppedBy, 'maxResults');
});
test('[synthetisch] offset-Modus: Offset = Start + Seite·Größe', async () => {
  const calls = []; const f = async (u) => { calls.push(u); const off = Number(q(u).get('offset')); return resp({ data: mk(0, 25).slice(off, off + 10) }); };
  const d = res(await run(rule({ mode: 'offset', param: 'offset', start: 0, size: 10, sizeParam: 'limit', maxPages: 5, maxResults: 50, maxTotalBytes: 1_000_000 }), f)).data;
  assert.deepEqual(calls.map((u) => q(u).get('offset')), ['0', '10', '20']); assert.equal(d.items.length, 25); assert.equal(d.complete, 'vollständig');
});
test('[synthetisch] cursor-Modus: nächster Cursor aus dem Antwortpfad; Ende ohne Cursor; wiederholter/ungültiger Cursor bricht ab', async () => {
  const pages = { '': { data: mk(0, 3), next: 'abc' }, abc: { data: mk(3, 3), next: 'def' }, def: { data: mk(6, 2), next: null } };
  const calls = []; const f = async (u) => { calls.push(u); return resp(pages[q(u).get('cursor') ?? '']); };
  const cur = { mode: 'cursor', param: 'cursor', cursorPath: 'next', maxPages: 5, maxResults: 50, maxTotalBytes: 1_000_000 };
  const d = res(await run(rule(cur), f)).data; assert.equal(calls.length, 3); assert.equal(d.items.length, 8); assert.equal(d.complete, 'vollständig');
  const loop = async () => resp({ data: mk(0, 3), next: 'same' }); // gleicher Cursor → Endlosschleife verhindert
  const l = res(await run(rule(cur), (() => { let n = 0; return async () => resp({ data: mk(n * 3, 3), next: 'same' + (n++ > 0 ? '' : '') }); })())).data; assert.equal(l.stoppedBy, 'cursor_repeat'); assert.match(l.complete, /^unvollständig/);
  const bad = res(await run(rule(cur), async () => resp({ data: mk(0, 3), next: 'a b<script>' }))).data; assert.equal(bad.stoppedBy, 'cursor_invalid'); void loop;
});
test('[synthetisch] wiederholte Seite (API ignoriert den Parameter) wird erkannt: keine Endlosschleife, keine Duplikate', async () => {
  const calls = []; const d = res(await run(rule({ ...PG, size: 10 }), async (u) => { calls.push(u); return resp({ data: mk(0, 10) }); })).data;
  assert.equal(calls.length, 2, 'zweite Seite bringt nichts Neues'); assert.equal(d.items.length, 10); assert.equal(d.complete, 'vollständig'); void d;
});
test('[synthetisch] Fehler auf Folgeseite: bisherige Seiten bleiben, ausdrücklich unvollständig; Fehler auf Seite 1: kein Ergebnis', async () => {
  let n = 0; const f = async () => (++n === 3 ? resp('x', 500) : resp({ data: mk((n - 1) * 10, 10) }));
  const r = res(await run(rule({ ...PG, size: 10 }), f)); assert.equal(r.status, 'ok'); assert.equal(r.data.items.length, 20); assert.equal(r.data.stoppedBy, 'error:http_500'); assert.match(r.data.complete, /^unvollständig/);
  const first = res(await run(rule({ ...PG, size: 10 }), async () => resp('x', 500))); assert.equal(first.status, 'failed'); assert.equal(first.code, 'http_500');
  const bad = res(await run(rule({ ...PG, size: 10 }), (() => { let k = 0; return async () => (++k === 2 ? resp('{kaputt') : resp({ data: mk(0, 10) })); })())); assert.equal(bad.data.stoppedBy, 'error:format');
});
test('[synthetisch] Gesamtgröße und Datengröße sind begrenzt (maxTotalBytes, 60 KB Ergebnis)', async () => {
  const big = (i) => ({ id: `b${i}`, name: 'N'.repeat(100), info: 'x'.repeat(450) });
  const f = (() => { let p = 0; return async () => resp({ data: Array.from({ length: 20 }, (_, i) => big(p++ * 20 + i)) }); })();
  const d = res(await run(rule({ ...PG, maxPages: 10, maxResults: 200, size: 20, maxTotalBytes: 20_000 }), f)).data; assert.equal(d.stoppedBy, 'maxTotalBytes'); assert.match(d.complete, /^unvollständig/);
  const f2 = (() => { let p = 0; return async () => resp({ data: Array.from({ length: 20 }, (_, i) => big(p++ * 20 + i)) }); })();
  const e = res(await run(rule({ ...PG, maxPages: 10, maxResults: 200, size: 20, maxTotalBytes: 2_000_000 }), f2)).data; assert.ok(JSON.stringify(e).length <= 61_000, 'Ergebnis unter dem Serverlimit (64 KB)'); assert.equal(e.stoppedBy, 'maxSize');
});
test('[synthetisch] Budget und Wartezeit: jede Seite zählt gegen maxRequestsPerRun; zwischen Seiten wird minIntervalMs gewartet', async () => {
  const sleeps = []; const o = await run(rule({ ...PG, size: 10 }, { limits: { maxPerRun: 5, cacheDays: 1, minIntervalMs: 700 } }), paged(25), sleeps); assert.equal(o.metrics.requests, 3);
  assert.equal(sleeps.filter((x) => x === 700).length >= 2, true, JSON.stringify(sleeps));
});
test('Adressbau: nur der Parameter ändert sich; Host/Pfad/übrige Abfrage bleiben; Zahlen/Cursor werden gesetzt', () => {
  const base = 'https://api.example.org/v1/cve/CVE-2026-11800/refs?lang=de';
  assert.equal(pageUrl(base, { mode: 'page', param: 'page', start: 1 }, 2), 'https://api.example.org/v1/cve/CVE-2026-11800/refs?lang=de&page=3');
  assert.equal(pageUrl(base, { mode: 'offset', param: 'o', start: 0, size: 25, sizeParam: 'limit' }, 3), 'https://api.example.org/v1/cve/CVE-2026-11800/refs?lang=de&o=75&limit=25');
  assert.equal(pageUrl(base, { mode: 'cursor', param: 'c' }, 1, 'tok_1'), 'https://api.example.org/v1/cve/CVE-2026-11800/refs?lang=de&c=tok_1');
  assert.equal(new URL(pageUrl(base, { mode: 'cursor', param: 'c' }, 1, 'a&host=evil')).host, 'api.example.org', 'ein Wert kann den Host nie ändern');
});
