// Enrichment End-to-End (ADR-CATALOG-029): Agent-Teil. Nur synthetische Daten, injizierte fetch/DNS-Funktionen – keine Live-Abrufe.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { CatalogWorker } from '../src/catalog/worker.mjs';
import { LocalStore, sourceHash } from '../src/catalog/local-store.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const rss = (n) => `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${Array.from({ length: n }, (_, i) => `<item><title>Eintrag ${i + 1}</title><link>https://example.org/e${i + 1}</link><guid>g${i + 1}</guid></item>`).join('')}</channel></rss>`;
const reply = (status, body = '', headers = {}) => ({ status, headers: new Headers(headers), arrayBuffer: async () => new TextEncoder().encode(body).buffer, text: async () => body, body: null });
const SRC = { id: 'a', type: 'rss', url: 'https://example.org/feed', enabled: true };
const catalog = (extra = {}) => ({ key: 'tst-e2e', version: 1, visibility: 'public', definition: { sources: [{ ...SRC, ...extra }] } });
const mkApi = (cats, calls = []) => async (_p, body) => { calls.push(body); return body.op === 'list' ? { status: 200, body: { catalogs: cats } } : { status: 200, body: { result: {} } }; };

/** Server mit ETag: 200 beim ersten Abruf, danach 304 bei passendem If-None-Match; `mode` steuert Sonderfälle. */
function feed() {
  const s = { mode: 'ok', body: rss(3), etag: '"v1"', hits: [], conditional: 0 };
  s.fetchImpl = async (_u, o) => {
    s.hits.push(o?.headers?.['if-none-match'] ?? null);
    if (s.mode === 'down') return reply(503);
    if (s.mode === 'bad') return reply(200, '<html>kaputt</html>', { etag: '"bad"' });
    if (o?.headers?.['if-none-match'] === s.etag) { s.conditional++; return reply(304); }
    return reply(200, s.body, { etag: s.etag });
  };
  return s;
}

test('HTTP 304 löscht die Datenbasis nicht; Neustart (neue Instanz, leerer Arbeitsspeicher) findet die Datensätze wieder', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const f = feed(); let t = 10_000_000;
  const mk = () => new CatalogWorker({ api: mkApi([catalog()]), dir, now: () => t, fetchOpts: { fetchImpl: f.fetchImpl, resolve: pub } });
  try {
    const w1 = mk(); await w1.tick();
    assert.equal(w1.store.records('tst-e2e', 'a').length, 3);
    t += 3_700_000; await w1.tick(); // zweiter Abruf: 304
    assert.equal(f.conditional, 1, 'bedingter Abruf wurde gesendet und mit 304 beantwortet');
    assert.equal(w1.store.records('tst-e2e', 'a').length, 3, '304 ersetzt die Datensätze nicht durch eine leere Liste');
    assert.equal(w1.cache.get('tst-e2e/a').records.length, 3, 'auch der Arbeitsspeicher behält sie');
    const w2 = mk(); // Neustart: nur die Datei bleibt
    assert.equal(w2.cache.size, 0);
    t += 3_700_000; await w2.tick(); // 304 gegen die Datenbasis
    assert.equal(f.conditional, 2); assert.equal(w2.cache.get('tst-e2e/a').records.length, 3, 'nach Neustart und 304 sind die Datensätze für Lookup/Anreicherung verfügbar');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Ohne lokale Datenbasis wird kein bedingter Abruf gesendet (kontrollierte Wiederherstellung)', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const f = feed(); let t = 10_000_000;
  try {
    const w1 = new CatalogWorker({ api: mkApi([catalog()]), dir, now: () => t, fetchOpts: { fetchImpl: f.fetchImpl, resolve: pub } }); await w1.tick();
    w1.store.wipe('tst-e2e', 'a'); // Datenbasis weg, ETag im Zustand noch vorhanden
    t += 3_700_000; await w1.tick();
    assert.equal(f.hits.at(-1), null, 'ohne Datenbasis kein If-None-Match');
    assert.equal(w1.store.records('tst-e2e', 'a').length, 3, 'Datenbasis wiederhergestellt');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Temporäre Fehler (503, Parserfehler) verdrängen den erfolgreichen Bestand nicht', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const f = feed(); let t = 10_000_000;
  try {
    const w = new CatalogWorker({ api: mkApi([catalog()]), dir, now: () => t, fetchOpts: { fetchImpl: f.fetchImpl, resolve: pub } }); await w.tick();
    for (const mode of ['down', 'bad']) { f.mode = mode; t += 3_700_000; await w.tick(); assert.equal(w.store.records('tst-e2e', 'a').length, 3, `Fehlerfall ${mode}`); assert.equal(w.cache.get('tst-e2e/a').records.length, 3); }
    assert.equal(w.store.state('tst-e2e', 'a').state, 'error', 'Zustand benennt den Fehler');
    f.mode = 'ok'; t += 3_700_000; await w.tick(); assert.equal(w.store.state('tst-e2e', 'a').state, 'not_modified' , 'danach wieder normal (304 gegen vorhandene Basis)');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Erfolgreich leere Quelle ist etwas anderes als 304 oder Fehler', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const f = feed(); let t = 10_000_000;
  try {
    const w = new CatalogWorker({ api: mkApi([catalog()]), dir, now: () => t, fetchOpts: { fetchImpl: f.fetchImpl, resolve: pub } }); await w.tick();
    f.body = rss(0); f.etag = '"v2"'; t += 3_700_000; await w.tick();
    assert.equal(w.store.state('tst-e2e', 'a').state, 'empty'); assert.equal(w.store.records('tst-e2e', 'a').length, 0, 'wirklich leere Quelle leert die Basis');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Geänderte Quellendefinition verwirft Datenbasis und Bedingungen', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const f = feed(); let t = 10_000_000; let cat = catalog();
  try {
    const w = new CatalogWorker({ api: async (_p, b) => (b.op === 'list' ? { status: 200, body: { catalogs: [cat] } } : { status: 200, body: { result: {} } }), dir, now: () => t, fetchOpts: { fetchImpl: f.fetchImpl, resolve: pub } }); await w.tick();
    cat = catalog({ url: 'https://example.org/feed2' }); w.requestFetch('*'); t += 1000; await w.tick();
    assert.equal(f.hits.at(-1), null, 'neue URL: kein bedingter Abruf mit altem ETag');
    assert.notEqual(sourceHash(SRC), sourceHash({ ...SRC, url: 'https://example.org/feed2' }));
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('LocalStore: atomares Ersetzen, Datei überlebt Instanzwechsel, höhere Schemaversion wird abgelehnt', () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-'));
  try {
    const a = new LocalStore(join(dir, 'x.db')); a.replace('c', 's', [{ external_id: '1', title: 'A' }, { external_id: '2', title: 'B' }], { now: 5 });
    const b = new LocalStore(join(dir, 'x.db')); assert.deepEqual(b.records('c', 's').map((r) => r.title), ['A', 'B']); assert.equal(b.state('c', 's').n, 2);
    b.replace('c', 's', [{ external_id: '3', title: 'C' }], { now: 6 }); assert.deepEqual(b.records('c', 's').map((r) => r.title), ['C']);
    b.touch('c', 's', 'error', { now: 7 }); assert.equal(b.records('c', 's').length, 1); assert.equal(b.state('c', 's').okMs, 6, 'Fehler lässt den Zeitpunkt des letzten Erfolgs stehen');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

// ---------------------------------------------------------------------------------------------------------------------------------
// Warteschlange, Identität, Ausgang mit Quittung (ADR-CATALOG-029)
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { isDue, nextRow, isTransient, backoffMs, rankOf, DAY } from '../src/catalog/enrich/queue.mjs';

const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' },
  http: { method: 'GET', allowedHosts: ['news.example'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 },
  limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, description: true, articleBody: true, author: true, publishedAt: true, updatedAt: true, references: true, identifiers: ['cve'] },
  output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const ENR = (rules = [RULE], extra = {}) => ({ enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules, ...extra });
const PAGE = (cve) => `<html><head><title>Meldung ${cve}</title><meta name="description" content="Zu ${cve}"></head><body><main>${cve}</main></body></html>`;
const html = (b) => reply(200, b, { 'content-type': 'text/html' });
const twoSources = () => ({ key: 'tst-q', version: 1, visibility: 'public', definition: { schemaVersion: 2, enrichment: ENR(), sources: [{ ...SRC, id: 'a', url: 'https://example.org/a' }, { ...SRC, id: 'b', url: 'https://example.org/b' }] } });
// beide Quellen liefern dieselbe Kennung g1 mit unterschiedlicher Adresse
const sameIdFeeds = (urlA, urlB) => async (u) => {
  const item = (x) => `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>CVE-2099-0001</title><link>${x}</link><guid>g1</guid></item></channel></rss>`;
  if (u === 'https://example.org/a') return reply(200, item(urlA), { 'content-type': 'text/xml' });
  if (u === 'https://example.org/b') return reply(200, item(urlB), { 'content-type': 'text/xml' });
  return html(PAGE('CVE-2099-0001'));
};

test('Identität: dieselbe Kennung aus zwei Quellen ergibt zwei getrennte Ergebnisse (Engine, Upload, Zustand)', async () => {
  const rec = (src) => ({ external_id: 'g1', title: 'CVE-2099-0001', summary: '', canonical_url: `https://news.example/${src}`, _src: src });
  const r = await runEnrichment({ key: 'tst-q', visibility: 'public', definition: { enrichment: ENR() } }, [rec('a'), rec('b')], { fetchImpl: async () => html(PAGE('CVE-2099-0001')), resolve: pub, sleep: async () => {} });
  assert.deepEqual(r.results.map((x) => x.recordKey).sort(), ['a|g1', 'b|g1']);
  assert.deepEqual(r.results.map((x) => [x.source, x.externalId]).sort(), [['a', 'g1'], ['b', 'g1']]);
  assert.ok(r.enriched['a|g1'] && r.enriched['b|g1'], 'Ergebnisstruktur je Quelldatensatz');
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); const calls = [];
  try {
    const w = new CatalogWorker({ api: async (_p, b) => { calls.push(b); return b.op === 'list' ? { status: 200, body: { catalogs: [twoSources()] } } : b.op === 'enrich' ? { status: 200, body: { result: { stored: b.results.length, rejected: 0, runs: 0, acks: b.results.map((x) => ({ k: x.key, s: 'stored' })) } } } : { status: 200, body: { result: {} } }; }, dir, now: () => 10_000_000, fetchOpts: { fetchImpl: sameIdFeeds('https://news.example/a', 'https://news.example/b'), resolve: pub } });
    await w.tick();
    const up = calls.filter((c) => c.op === 'enrich').flatMap((c) => c.results);
    assert.deepEqual(up.map((x) => `${x.source}|${x.external_id}|${x.rule}|${x.schema}`).sort(), ['a|g1|art|2', 'b|g1|art|2']);
    assert.equal(new Set(up.map((x) => x.key)).size, 2, 'eigener Quittungsschlüssel je Ergebnis');
    assert.equal(w.store.queueRows('tst-q').size, 2); assert.equal(w.store.outboxCount('tst-q'), 0, 'quittiert ⇒ Ausgang leer');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Zustandsautomat: fällig, Wiederholung mit Wartezeit, dauerhaft, aufgeschoben, abgelaufen, Konfigurationswechsel', () => {
  const rule = { limits: { cacheDays: 7 } }; const t = 1_000_000_000;
  assert.equal(isDue(undefined, rule, 'h', t), true);
  const ok = nextRow(undefined, { status: 'ok', code: 'ok' }, 'h', t); assert.equal(ok.state, 'completed');
  assert.equal(isDue(ok, rule, 'h', t + DAY), false, 'gültiges Ergebnis wird nicht erneut abgerufen');
  assert.equal(isDue(ok, rule, 'h', t + 8 * DAY), true, 'abgelaufen (stale)'); assert.equal(isDue(ok, rule, 'neu', t), true, 'Regel geändert');
  const r1 = nextRow(ok, { status: 'failed', code: 'rate_limited' }, 'h', t); assert.deepEqual([r1.state, r1.attempts, r1.lastOkMs], ['retry_pending', 1, t], 'letzter Erfolg bleibt vermerkt');
  assert.equal(isDue(r1, rule, 'h', t + 1000), false); assert.equal(isDue(r1, rule, 'h', t + backoffMs(1)), true);
  const r2 = nextRow(r1, { status: 'failed', code: 'timeout' }, 'h', t); assert.ok(r2.nextMs - t > r1.nextMs - t, 'Wartezeit wächst'); assert.ok(backoffMs(30) <= 6 * 3_600_000);
  const dead = nextRow(undefined, { status: 'failed', code: 'http_404' }, 'h', t, { negativeHours: 6 }); assert.equal(dead.state, 'failed'); assert.equal(dead.nextMs, t + 6 * 3_600_000);
  assert.equal(nextRow(undefined, { status: 'deferred', code: 'limit' }, 'h', t).state, 'deferred');
  assert.equal(nextRow(undefined, { status: 'skipped', code: 'no_input' }, 'h', t).state, 'not_applicable');
  assert.ok(isTransient('network') && isTransient('http_503') && !isTransient('http_404') && !isTransient('host_not_allowed'));
  assert.ok(rankOf(undefined) < rankOf(r1) && rankOf(r1) < rankOf(ok), 'nie Versuchtes vor Rückstand vor Abgelaufenem');
});

test('Warteschlange: Rückstand (Limit) wird in Folgeläufen abgearbeitet, abgeschlossene Paare nicht erneut abgerufen', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); let t = 10_000_000; const pages = []; const calls = [];
  const rss5 = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${[1, 2, 3, 4, 5].map((i) => `<item><title>CVE-2099-000${i}</title><link>https://news.example/p${i}</link><guid>g${i}</guid></item>`).join('')}</channel></rss>`;
  const cat = () => ({ key: 'tst-q', version: 1, visibility: 'public', definition: { schemaVersion: 2, enrichment: ENR([{ ...RULE, limits: { maxPerRun: 2, cacheDays: 7, minIntervalMs: 0 } }]), sources: [{ ...SRC, id: 'a', url: 'https://example.org/a' }] } });
  const fetchImpl = async (u) => { if (u === 'https://example.org/a') return reply(200, rss5, { 'content-type': 'text/xml' }); pages.push(u); return html(PAGE('CVE-2099-0001')); };
  const api = async (_p, b) => { calls.push(b); return b.op === 'list' ? { status: 200, body: { catalogs: [cat()] } } : b.op === 'enrich' ? { status: 200, body: { result: { stored: b.results.length, rejected: 0, runs: 0, acks: b.results.map((x) => ({ k: x.key, s: 'stored' })) } } } : { status: 200, body: { result: {} } }; };
  try {
    const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub } });
    for (let i = 0; i < 6; i++) { t += 130_000; await w.tick(); } // Rückstand: Takt höchstens 2 Minuten, 2 Seiten je Lauf
    assert.equal(new Set(pages).size, 5, 'alle fünf Seiten wurden nach und nach abgerufen'); assert.equal(pages.length, 5, 'keine Seite doppelt');
    assert.equal(w.store.queueStats('tst-q').completed, 5);
    const before = pages.length; t += 130_000; await w.tick(); assert.equal(pages.length, before, 'alles abgeschlossen: kein weiterer Abruf');
    const uploaded = calls.filter((c) => c.op === 'enrich').flatMap((c) => c.results);
    assert.ok(uploaded.every((x) => x.status === 'ok'), 'Aufgeschobenes (deferred) wird nicht übertragen');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Ausgang: Serverfehler, Teilerfolg, dauerhafte Ablehnung und Neustart – nichts geht still verloren, nichts wird doppelt gezählt', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); let t = 10_000_000; const logs = []; let mode = 'down'; const seen = [];
  const cat = () => ({ key: 'tst-q', version: 1, visibility: 'public', definition: { schemaVersion: 2, enrichment: ENR(), sources: [{ ...SRC, id: 'a', url: 'https://example.org/a' }] } });
  const rss3 = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${[1, 2, 3].map((i) => `<item><title>CVE-2099-000${i}</title><link>https://news.example/p${i}</link><guid>g${i}</guid></item>`).join('')}</channel></rss>`;
  const fetchImpl = async (u) => (u === 'https://example.org/a' ? reply(200, rss3, { 'content-type': 'text/xml' }) : html(PAGE('CVE-2099-0001')));
  const api = async (_p, b) => {
    if (b.op === 'list') return { status: 200, body: { catalogs: [cat()] } };
    if (b.op !== 'enrich') return { status: 200, body: { result: {} } };
    seen.push(b.results.map((x) => x.external_id));
    if (mode === 'down') return { status: 503, body: {} };
    if (mode === 'partial') { const acks = b.results.map((x, i) => ({ k: x.key, s: i === 0 ? 'stored' : (i === 1 ? 'rejected' : 'rejected'), ...(i === 0 ? {} : { r: i === 1 ? 'record_not_found' : 'storage_error' }) })); return { status: 200, body: { result: { stored: 1, rejected: 2, acks } } }; }
    return { status: 200, body: { result: { stored: b.results.length, rejected: 0, acks: b.results.map((x) => ({ k: x.key, s: 'stored' })) } } };
  };
  const mk = () => new CatalogWorker({ api, dir, now: () => t, log: (m) => logs.push(m), logger: { info: (e, d) => logs.push([e, d]), debug() {} }, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    let w = mk(); await w.tick(); assert.equal(w.store.outboxCount('tst-q'), 3, 'Server nicht erreichbar: alle drei bleiben im Ausgang');
    w = mk(); // Neustart: Ausgang ist dauerhaft
    mode = 'partial'; t += 3_700_000; await w.tick();
    assert.equal(w.store.outboxCount('tst-q'), 1, '1 gespeichert, 1 dauerhaft abgelehnt (verworfen), 1 vorübergehend (storage_error) bleibt');
    const up = logs.filter((l) => Array.isArray(l) && l[0] === 'catalog.enrich.upload').map((l) => l[1]); const last = up.at(-1);
    assert.deepEqual([last.stored, last.rejected], [1, 1]); assert.deepEqual(last.reasons, { record_not_found: 1 });
    mode = 'ok'; t += 3_700_000; await w.tick(); assert.equal(w.store.outboxCount('tst-q'), 0, 'danach vollständig quittiert');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Ältere Server ohne Quittungen: Zähler entscheiden, nicht allein HTTP 200', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-')); let t = 10_000_000; let rejected = 1;
  const cat = { key: 'tst-q', version: 1, visibility: 'public', definition: { schemaVersion: 2, enrichment: ENR(), sources: [{ ...SRC, id: 'a', url: 'https://example.org/a' }] } };
  const rss1 = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>CVE-2099-0001</title><link>https://news.example/p1</link><guid>g1</guid></item></channel></rss>`;
  const fetchImpl = async (u) => (u === 'https://example.org/a' ? reply(200, rss1, { 'content-type': 'text/xml' }) : html(PAGE('CVE-2099-0001')));
  const api = async (_p, b) => (b.op === 'list' ? { status: 200, body: { catalogs: [cat] } } : b.op === 'enrich' ? { status: 200, body: { result: { stored: 0, rejected, runs: 0 } } } : { status: 200, body: { result: {} } });
  try {
    const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub } }); await w.tick();
    assert.equal(w.store.outboxCount('tst-q'), 1, 'abgelehnt gemeldet: bleibt für eine Wiederholung');
    for (let i = 0; i < 4; i++) { t += 3_600_000; await w.tick(); }
    assert.equal(w.store.outboxCount('tst-q'), 0, 'nach begrenzten Wiederholungen verworfen (kein Dauerläufer)');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Neustart nimmt unterbrochene Läufe (running) wieder auf; private Catalogs haben keinen Ausgang', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'e2e-'));
  try {
    const s = new LocalStore(join(dir, 'catalogs-local.db')); s.queuePut('c', [{ source: 'a', extId: '1', rule: 'r', state: 'running', configHash: 'h' }], 1);
    const w = new CatalogWorker({ api: async () => ({ status: 200, body: {} }), dir, now: () => 1 }); assert.equal(w.store.queueRows('c').get('a|1|r').state, 'pending');
    const calls = []; const priv = { key: 'tst-p', version: 1, visibility: 'private', definition: { schemaVersion: 2, enrichment: ENR(), sources: [{ ...SRC, id: 'a', url: 'https://example.org/a' }] } };
    const rss1 = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>X</title><link>https://news.example/p1</link><guid>g1</guid></item></channel></rss>`;
    const w2 = new CatalogWorker({ api: async (_p, b) => { calls.push(b.op); return b.op === 'list' ? { status: 200, body: { catalogs: [priv] } } : { status: 200, body: { result: {} } }; }, dir, now: () => 10_000_000, fetchOpts: { fetchImpl: async (u) => (u === 'https://example.org/a' ? reply(200, rss1, { 'content-type': 'text/xml' }) : html(PAGE('CVE-2099-0001'))), resolve: pub } });
    await w2.tick(); assert.ok(!calls.includes('enrich') && !calls.includes('ingest'), 'privat: nichts wird übertragen'); assert.equal(w2.store.outboxCount('tst-p'), 0); assert.ok(w2.store.queueRows('tst-p').size >= 1, 'Zustand bleibt lokal');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Backfill: Obergrenze begrenzt den Lauf, enrichPending zählt offene Arbeit', async () => {
  const w = new CatalogWorker({ api: async () => ({ status: 200, body: {} }), dir: mkdtempSync(join(tmpdir(), 'bf-')), now: () => 1, log: () => {} });
  w.requestBackfill('x-cat', 5000);
  assert.equal(w.backfill.get('x-cat'), 500, 'auf MAX_DUE_RECORDS begrenzt');
  w.requestBackfill('x-cat', 'abc'); assert.equal(w.backfill.get('x-cat'), 100);
  assert.equal(w.enrichPending(['x-cat']), 0);
  w.store.queuePut('x-cat', [{ source: 's', extId: '1', rule: 'r', state: 'pending', attempts: 0, nextMs: 0 }], 1);
  assert.equal(w.enrichPending(['x-cat']), 1);
});
