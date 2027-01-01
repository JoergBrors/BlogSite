// Administratives Reenrichment (ADR-CATALOG-031, M2), Agent-Teil: Auswahl je Scope/Modus, Ausführung über den Worker. Nur synthetische Daten, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { CatalogWorker } from '../src/catalog/worker.mjs';
import { validSpec, selectPairs, MODES } from '../src/catalog/enrich/reenrich.mjs';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { adapterVersionOf } from '../src/adapters/registry.mjs';
import { currentParts } from '../src/catalog/enrich/lifecycle.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const reply = (status, body = '', headers = {}) => ({ status, headers: new Headers(headers), arrayBuffer: async () => new TextEncoder().encode(body).buffer, text: async () => body, body: null });
const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' },
  http: { method: 'GET', allowedHosts: ['news.example'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 },
  limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, description: true, articleBody: true, author: true, publishedAt: true, updatedAt: true, references: true, identifiers: ['cve'] },
  output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const ENR = () => ({ enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules: [RULE] });
const RSS = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${[1, 2, 3].map((i) => `<item><title>CVE-2099-000${i}</title><link>https://news.example/p${i}</link><guid>g${i}</guid></item>`).join('')}</channel></rss>`;
const ULID = '01HZZZZZZZZZZZZZZZZZZZZZZZ'.slice(0, 26);
const run = (mode, extra = {}) => ({ runId: ULID, catalog: 'tst-re', mode, scope: {}, limit: 100, ...extra });

function harness() {
  const dir = mkdtempSync(join(tmpdir(), 're-')); let t = 10_000_000; const state = { pages: 0, reports: [], policy: null };
  const cat = () => ({ key: 'tst-re', version: 1, visibility: 'public', definition: { schemaVersion: 2, enrichment: ENR(), ...(state.policy ? { linkPolicy: state.policy } : {}), sources: [{ id: 'a', type: 'rss', url: 'https://example.org/a', enabled: true }] } });
  const fetchImpl = async (u) => { if (u === 'https://example.org/a') return reply(200, RSS, { 'content-type': 'text/xml' }); state.pages++; return reply(200, '<html><head><title>CVE-2099-0001</title></head><body><main>x</main></body></html>', { 'content-type': 'text/html' }); };
  const api = async (_p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [cat()] } }; if (b.op === 'enrich_run') state.reports.push(b); if (b.op === 'enrich') return { status: 200, body: { result: { stored: b.results.length, rejected: 0, acks: b.results.map((x) => ({ k: x.key, s: 'stored' })) } } }; return { status: 200, body: { result: {} } }; };
  const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub } });
  return { w, state, dir, tick: async (dt = 3_700_000) => { t += dt; await w.tick(); }, clean: () => rmSync(dir, { recursive: true, force: true }) };
}

test('A10 Befehlsparameter: nur gültige Läufe; Scope, Modus und Budget strikt begrenzt', () => {
  assert.ok(validSpec(run('dry_run'))); for (const m of MODES) assert.equal(validSpec(run(m)).mode, m);
  assert.equal(validSpec(run('alles')), null); assert.equal(validSpec({ ...run('full'), runId: 'x' }), null); assert.equal(validSpec({ ...run('full'), catalog: '../x' }), null);
  assert.equal(validSpec(run('full', { scope: { rule: 'Bad Rule!' } })), null); assert.equal(validSpec(run('full', { scope: { source: 5 } })), null);
  assert.equal(validSpec(run('full', { limit: 99999 })).limit, 500); assert.equal(validSpec(run('full', { limit: -4 })).limit, 1); assert.equal(validSpec(run('full', { scope: { evaluatedConfigHash: 'zz' } })), null);
});

test('A11 dry_run ändert nichts und ruft nichts ab; zählt Gründe je Regel', async () => {
  const h = harness(); try {
    await h.tick(); const pages0 = h.state.pages; assert.equal(pages0, 3);
    h.state.policy = { enabled: true, hosts: ['other.example'], paths: [], maxLinks: 2 }; // Link-Richtlinie geändert ⇒ stale_config
    h.w.requestReenrich(validSpec(run('dry_run'))); await h.tick(60_000);
    const rep = h.state.reports.at(-1); assert.equal(rep.state, 'completed'); assert.equal(rep.counters.dryRun, true); assert.equal(rep.counters.selected, 3); assert.deepEqual(rep.counters.byReason, { stale_config: 3 });
    assert.equal(h.state.pages, pages0, 'dry_run ruft nichts ab');
    const rows = h.w.store.queueRows('tst-re'); assert.ok([...rows.values()].every((r) => r.state === 'completed'), 'Zustand unverändert');
  } finally { h.clean(); }
});

test('A12 stale_only wertet genau die betroffenen Paare neu aus (Cache-Treffer, kein Abruf) und stempelt die neue Konfiguration', async () => {
  const h = harness(); try {
    await h.tick(); const p0 = h.state.pages;
    h.state.policy = { enabled: true, hosts: ['other.example'], paths: [], maxLinks: 2 };
    h.w.requestReenrich(validSpec(run('stale_only'))); await h.tick(60_000);
    const rep = h.state.reports.at(-1); assert.equal(rep.counters.selected, 3); assert.equal(rep.counters.processed, 3); assert.equal(rep.counters.requests, 0); assert.equal(rep.counters.cacheHits, 3); assert.equal(h.state.pages, p0);
    const cur = currentParts(RULE, { linkPolicy: h.state.policy }, adapterVersionOf); for (const r of h.w.store.queueRows('tst-re').values()) assert.equal(r.evalHash, cur.eval);
    h.w.requestReenrich(validSpec(run('stale_only'))); await h.tick(60_000); assert.equal(h.state.reports.at(-1).counters.selected, 0, 'danach nichts mehr veraltet');
  } finally { h.clean(); }
});

test('A13 force_fetch umgeht den Cache (echte Abrufe); from_cache ohne Cache ruft nichts ab und lässt Paare fällig', async () => {
  const h = harness(); try {
    await h.tick(); const p0 = h.state.pages;
    h.w.requestReenrich(validSpec(run('force_fetch'))); await h.tick(60_000); assert.equal(h.state.reports.at(-1).counters.requests, 3); assert.equal(h.state.pages, p0 + 3);
    h.w.requestReenrich(validSpec(run('from_cache'))); await h.tick(60_000); const rc = h.state.reports.at(-1).counters; assert.equal(rc.requests, 0); assert.equal(rc.cacheHits, 3, 'frischer Cache liefert alles ohne Netz'); assert.equal(h.state.pages, p0 + 3);
  } finally { h.clean(); }
});

test('A14 Scope: Quelle/Regel/Datensatz/Adapter/Konfigurationsstand grenzen die Auswahl ein', () => {
  const recs = [1, 2, 3].map((i) => ({ _src: i === 3 ? 'b' : 'a', external_id: `g${i}` })); const cp = () => currentParts(RULE, {}); const rows = new Map();
  const sel = (scope, mode = 'full') => selectPairs(recs, [RULE], rows, cp, { mode, scope, limit: 100 }, 1).counts;
  assert.equal(sel({}).selected, 3); assert.equal(sel({ source: 'a' }).selected, 2); assert.equal(sel({ record: 'g3' }).selected, 1); assert.equal(sel({ rule: 'nope' }).selected, 0);
  assert.equal(sel({ adapter: 'article_url' }).selected, 3); assert.equal(sel({ adapter: 'other' }).selected, 0); assert.equal(sel({ evaluatedConfigHash: '0123456789abcdef' }).selected, 0);
  assert.equal(selectPairs(recs, [RULE], rows, cp, { mode: 'full', scope: {}, limit: 2 }, 1).counts.overBudget, 1, 'Budget begrenzt die Auswahl');
  assert.equal(sel({}, 'retry_failed').selected, 0, 'ohne fehlgeschlagene Paare nichts');
});

test('A15 cacheOnly: ohne Cache kein Abruf, Ergebnis bleibt aufgeschoben (deferred, cache_miss) statt fehlgeschlagen', async () => {
  let hits = 0; const rec = { external_id: 'g1', _src: 'a', canonical_url: 'https://news.example/p1', title: 't' };
  const r = await runEnrichment({ key: 'tst-re', visibility: 'public', definition: { enrichment: ENR() } }, [rec], { fetchImpl: async () => { hits++; return reply(200, '<html></html>', { 'content-type': 'text/html' }); }, resolve: pub, sleep: async () => {}, cacheOnly: true, cacheStore: {} });
  assert.equal(hits, 0); assert.equal(r.results[0].status, 'deferred'); assert.equal(r.results[0].code, 'cache_miss');
});
