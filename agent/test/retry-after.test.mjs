// F-19: Retry-After (429/503) – Auswertung, Grenzen, gespeicherte Wiederholung (Queue), Enrichment-Engine. Ohne Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseRetryAfter, retryAfterOf, withJitter, MAX_PERSIST_WAIT_MS, MAX_INLINE_WAIT_MS } from '../src/gateway/retry-after.mjs';
import { fetchPolicy } from '../src/catalog/enrich/policy.mjs';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { nextRow, retryDelayMs, backoffMs } from '../src/catalog/enrich/queue.mjs';

const NOW = Date.parse('2026-12-31T10:00:00Z');
test('parseRetryAfter: Sekunden, HTTP-Datum, Grenzen, ungültig', () => {
  assert.equal(parseRetryAfter('120', NOW), 120_000); assert.equal(parseRetryAfter(' 0 ', NOW), 0);
  assert.equal(parseRetryAfter('Thu, 31 Dec 2026 10:05:00 GMT', NOW), 300_000); assert.equal(parseRetryAfter('Thu, 31 Dec 2026 09:00:00 GMT', NOW), 0, 'Vergangenheit = sofort');
  assert.equal(parseRetryAfter('999999999', NOW), MAX_PERSIST_WAIT_MS, 'Obergrenze 24 h'); assert.equal(parseRetryAfter('Fri, 31 Dec 2100 10:00:00 GMT', NOW), MAX_PERSIST_WAIT_MS);
  for (const bad of [null, undefined, '', 'abc', '-5', '1.5', '12abc', '1e3', '0x10', '   ', '2026-12-31']) assert.equal(parseRetryAfter(bad, NOW), null, JSON.stringify(bad));
});
test('retryAfterOf: nur 429/503; Header fehlt/wirft → null', () => {
  const h = (v) => ({ get: () => v });
  assert.equal(retryAfterOf({ status: 429, headers: h('7') }, NOW), 7000); assert.equal(retryAfterOf({ status: 503, headers: h('7') }, NOW), 7000);
  for (const st of [200, 301, 404, 500, 502]) assert.equal(retryAfterOf({ status: st, headers: h('7') }, NOW), null, 'Status ' + st);
  assert.equal(retryAfterOf({ status: 429, headers: { get: () => { throw new Error('x'); } } }, NOW), null); assert.equal(retryAfterOf({ status: 429 }, NOW), null); assert.equal(retryAfterOf(null, NOW), null);
});
test('Jitter: 0–10 % Aufschlag, nie darunter', () => { assert.equal(withJitter(1000, () => 0), 1000); assert.equal(withJitter(1000, () => 1), 1100); assert.ok(MAX_INLINE_WAIT_MS <= 60_000); });

const resp = (status, headers = {}) => ({ status, headers: new Headers({ 'content-type': 'text/html', ...headers }), arrayBuffer: async () => new TextEncoder().encode('x').buffer });
const pub = () => [{ address: '93.184.216.34' }];
const HTTP = { allowedHosts: ['www.heise.de'], allowedContentTypes: ['text/html'], maxBytes: 20_000, timeoutSeconds: 5, maxRedirects: 2 };
test('fetchPolicy: Retry-After bei 429 und 503, nie bei anderen Codes', async () => {
  const p = (st, h) => fetchPolicy('https://www.heise.de/a', HTTP, { fetchImpl: async () => resp(st, h), resolve: pub });
  assert.deepEqual([(await p(429, { 'retry-after': '45' })).retryAfterMs, (await p(503, { 'retry-after': '45' })).retryAfterMs], [45_000, 45_000]);
  assert.equal((await p(500, { 'retry-after': '45' })).retryAfterMs, undefined); assert.equal((await p(404, { 'retry-after': '45' })).retryAfterMs, undefined); assert.equal((await p(429, {})).retryAfterMs, undefined);
});

test('Queue: Retry-After hat Vorrang vor dem Backoff, ist auf 24 h begrenzt, ohne Header bleibt der Backoff', () => {
  assert.equal(retryDelayMs(1, undefined), backoffMs(1)); assert.equal(retryDelayMs(3, null), backoffMs(3));
  assert.equal(retryDelayMs(1, 60_000, () => 0), 60_000); assert.equal(retryDelayMs(1, 60_000, () => 1), 66_000);
  assert.equal(retryDelayMs(1, 10 * 24 * 3_600_000, () => 0), 24 * 3_600_000, 'Obergrenze'); assert.equal(retryDelayMs(1, 0, () => 0), 0);
  const row = nextRow(undefined, { status: 'failed', code: 'rate_limited', retryAfterMs: 600_000 }, 'h', 1_000_000); assert.equal(row.state, 'retry_pending'); assert.ok(row.nextMs >= 1_600_000 && row.nextMs <= 1_660_000, String(row.nextMs));
  const plain = nextRow(undefined, { status: 'failed', code: 'rate_limited' }, 'h', 1_000_000); assert.equal(plain.nextMs, 1_000_000 + backoffMs(1));
  const perm = nextRow(undefined, { status: 'failed', code: 'http_404', retryAfterMs: 5000 }, 'h', 1_000_000); assert.equal(perm.state, 'failed', 'dauerhafte Fehler bleiben dauerhaft');
});

const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: HTTP, limits: { maxPerRun: 5, cacheDays: 7, minIntervalMs: 0, maxRequests: 5 },
  extract: { title: true }, output: { target: 'enrichment.article', includeProvenance: true } };
test('Engine: das Ergebnis der Regel trägt retryAfterMs bis in den Queue-Zustand', async () => {
  const cat = { key: 'blogsite.ra', visibility: 'public', definition: { id: 'blogsite.ra', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 1, maxRunSeconds: 60 }, rules: [RULE] } } };
  const out = await runEnrichment(cat, [{ external_id: 'urn:ra:1', title: 'T', summary: '', canonical_url: 'https://www.heise.de/a-1.html' }], { fetchImpl: async () => resp(429, { 'retry-after': '900' }), resolve: pub, sleep: async () => {} });
  const r = out.results.find((x) => x.ruleId === 'art'); assert.equal(r.status, 'failed'); assert.equal(r.code, 'rate_limited'); assert.equal(r.retryAfterMs, 900_000);
  const row = nextRow(undefined, r, 'h', 0); assert.ok(row.nextMs >= 900_000 && row.nextMs <= 990_000);
});

import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { CatalogWorker } from '../src/catalog/worker.mjs';
test('Worker: Retry-After sperrt die Quelle persistent (überlebt Neustart), Sofortabruf umgeht die Sperre bewusst, Erfolg hebt sie auf', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'ra-')); let mode = '429'; let hits = 0;
  const fetchImpl = async () => { hits++; return mode === '429' ? { status: 429, headers: new Headers({ 'retry-after': '7200' }), arrayBuffer: async () => new ArrayBuffer(0) } : { status: 200, headers: new Headers({ 'content-type': 'application/rss+xml' }), arrayBuffer: async () => new TextEncoder().encode('<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>Eins</title><link>https://example.org/1</link><guid>g1</guid></item></channel></rss>').buffer }; };
  const def = { key: 'pub-ra', version: 1, visibility: 'public', definition: { sources: [{ id: 'a', type: 'rss', url: 'https://example.org/feed', enabled: true }] } };
  const api = async (p, body) => (body.op === 'list' ? { status: 200, body: { catalogs: [def] } } : { status: 200, body: { result: {} } });
  let t = 50_000_000; const mkw = () => new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub, retries: 0 } });
  try {
    let w = mkw(); assert.equal((await w.tick()).ran, 1); const first = hits; assert.ok(first >= 1);
    t += 3_700_000; assert.equal((await w.tick()).ran, 0, 'Intervall abgelaufen, aber Retry-After (2 h) gilt noch'); assert.equal(hits, first);
    w = mkw(); assert.equal((await w.tick()).ran, 0, 'nach Neustart weiter gesperrt (gespeichert)');
    w.requestFetch('pub-ra'); mode = '200'; assert.equal((await w.tick()).ran, 1, 'Sofortabruf durch den Betreiber umgeht die Sperre');
    t += 3_700_000; assert.equal((await w.tick()).ran, 1, 'Erfolg hat die Sperre aufgehoben');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});
