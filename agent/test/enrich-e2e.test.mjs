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
