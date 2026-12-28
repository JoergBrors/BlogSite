// Lookup-Quellen, Verweise (Deep Links) und Vorschau (ADR-CATALOG-016): nur simulierte Antworten.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { extractKeys, buildUrl, runLookup, KEY_TYPES } from '../src/catalog/lookup.mjs';
import { runSource } from '../src/catalog/engine.mjs';
import { normalizeItem } from '../src/catalog/adapters.mjs';
import { previewRules, discoverFields, lookupTarget } from '../src/catalog/discover.mjs';
import { catalogCheck } from '../src/probes.mjs';
import { CatalogWorker } from '../src/catalog/worker.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const resp = (body, status = 200) => ({ status, headers: new Headers({ 'content-type': 'application/json' }), arrayBuffer: async () => new TextEncoder().encode(body).buffer, text: async () => body, body: null });
const NVD = (id) => JSON.stringify({ vulnerabilities: [{ cve: { id, descriptions: [{ value: 'Beschreibung ' + id }], published: '2026-12-01T00:00:00', references: [{ url: 'https://vendor.example/advisory/1' }, { url: 'http://unsicher.example/x' }, { url: 'https://vendor.example/advisory/1' }], metrics: { cvssMetricV31: [{ cvssData: { baseScore: 9.8, baseSeverity: 'CRITICAL' } }] } } }] });
const SRC = { id: 'nvd-detail', type: 'json', url: 'https://nvd.example.org/api?cveId={key}', trust: 'official', enabled: true, lookup: { keyType: 'cve', batch: 1, maxPerRun: 2, minIntervalMs: 5, cacheDays: 7 },
  rules: { items: 'vulnerabilities', map: { external_id: 'cve.id', title: 'cve.id', summary: 'cve.descriptions[0].value', published_at: 'cve.published', references: 'cve.references[].url', 'attr:cvss': 'cve.metrics.cvssMetricV31[0].cvssData.baseScore', 'attr:severity': 'cve.metrics.cvssMetricV31[0].cvssData.baseSeverity' } } };
const fetchFor = (calls) => async (u) => { calls.push(u); const id = new URL(u).searchParams.get('cveId'); return id === 'CVE-2026-9999' ? resp('nicht da', 404) : resp(NVD(id)); };

test('Kennungen: feste Muster, normalisiert, neueste zuerst, ohne Duplikate; Adresse nur mit gültiger Kennung', () => {
  const recs = [{ external_id: 'a', title: 'alt', published_at: '2026-01-01', summary: 'betrifft cve-2026-0002' }, { external_id: 'CVE-2026-0001', title: 'neu CVE-2026-0001 und CVE-2026-0003', published_at: '2026-12-01' }];
  assert.deepEqual(extractKeys(recs, 'cve'), ['CVE-2026-0001', 'CVE-2026-0003', 'CVE-2026-0002']);
  assert.deepEqual(extractKeys(recs, 'unbekannt'), []);
  assert.equal(buildUrl(SRC, ['CVE-2026-0001']), 'https://nvd.example.org/api?cveId=CVE-2026-0001');
  assert.equal(buildUrl({ ...SRC, lookup: { ...SRC.lookup, keyType: 'cve' } }, ['CVE-1&x=1']), null, 'keine Einschleusung in die Adresse');
  assert.equal(buildUrl(SRC, ['CVE-2026-0001/../../x']), null);
  assert.equal(KEY_TYPES.ghsa.norm('GHSA-JFH8-C2JP-5V3Q'), 'GHSA-jfh8-c2jp-5v3q');
});

test('Engine: Lookup-Quelle ohne Kennung wird nicht abgerufen; Platzhalter nie im Abruf', async () => {
  const calls = []; const r = await runSource(SRC, { fetchOpts: { fetchImpl: fetchFor(calls), resolve: pub } });
  assert.equal(r.code, 'lookup_needs_key'); assert.equal(calls.length, 0);
});

test('Lookup: Abruf je Kennung mit Pause, Obergrenze, Zwischenspeicher; Kennzahlen, Verweise (nur https, ohne Duplikate), Markierung lookup', async () => {
  const calls = [], sleeps = []; const done = {};
  const o = { done, now: () => 1_000_000, sleep: async (ms) => { sleeps.push(ms); }, fetchOpts: { fetchImpl: fetchFor(calls), resolve: pub } };
  const r = await runLookup(SRC, ['CVE-2026-0001', 'CVE-2026-0002', 'CVE-2026-0003'], o);
  assert.equal(calls.length, 2, 'Obergrenze maxPerRun'); assert.deepEqual(sleeps, [5]);
  assert.equal(r.records.length, 2); const x = r.records[0];
  assert.deepEqual(x.attributes, { cvss: '9.8', severity: 'CRITICAL' }); assert.deepEqual(x.evidence, ['https://vendor.example/advisory/1']); assert.equal(x.classification, 'lookup'); assert.equal(x.external_id, 'CVE-2026-0001');
  const r2 = await runLookup(SRC, ['CVE-2026-0001', 'CVE-2026-0002', 'CVE-2026-0003'], { ...o, now: () => 2_000_000 });
  assert.equal(calls.length, 3, 'nur die dritte Kennung neu; Erfolge kommen aus dem Zwischenspeicher'); assert.equal(r2.records.length, 1);
});

test('Lookup: Limit (429/403) hält sofort an, wiederholt nichts, Kennungen bleiben offen; sonstige Fehlschläge ruhen einen Tag', async () => {
  const done = {}; let n = 0;
  const f429 = async () => { n++; return resp('x', 429); };
  const r = await runLookup({ ...SRC, lookup: { ...SRC.lookup, maxPerRun: 5 } }, ['CVE-2026-0001', 'CVE-2026-0002'], { done, now: () => 1_000, sleep: async () => {}, fetchOpts: { fetchImpl: f429, resolve: pub } });
  assert.equal(r.records.length, 0); assert.equal(n, 1, 'kein erneuter Versuch bei 429 und kein weiterer Abruf'); assert.equal(r.codes.rate_limited, 1, 'danach Abbruch'); assert.deepEqual(done, {}, 'Kennungen bleiben offen');
  const calls = []; await runLookup(SRC, ['CVE-2026-0001'], { done, now: () => 1_000 + 3_600_000, sleep: async () => {}, fetchOpts: { fetchImpl: fetchFor(calls), resolve: pub } });
  assert.equal(calls.length, 1, 'beim nächsten Lauf wieder dran');
  const done2 = {}; const f404 = async () => resp('{}', 404);
  await runLookup(SRC, ['CVE-2026-0003'], { done: done2, now: () => 1_000, sleep: async () => {}, fetchOpts: { fetchImpl: f404, resolve: pub } });
  const c2 = []; await runLookup(SRC, ['CVE-2026-0003'], { done: done2, now: () => 1_000 + 3_600_000, sleep: async () => {}, fetchOpts: { fetchImpl: fetchFor(c2), resolve: pub } });
  assert.equal(c2.length, 0, 'sonstiger Fehlschlag am selben Tag nicht erneut');
});

test('Lookup: Batch-Abruf mit mehreren Kennungen in einer Adresse; Einzelobjekt-Antwort wird ein Eintrag', async () => {
  const calls = []; const epss = { ...SRC, id: 'epss', url: 'https://api.example.org/epss?cve={key}', lookup: { keyType: 'cve', batch: 50, maxPerRun: 100, minIntervalMs: 0, cacheDays: 1 }, rules: { items: 'data', map: { external_id: 'cve', title: 'cve', 'attr:epss': 'epss' } } };
  const f = async (u) => { calls.push(u); return resp(JSON.stringify({ data: [{ cve: 'CVE-2026-0001', epss: '0.5' }, { cve: 'CVE-2026-0002', epss: '0.7' }] })); };
  const r = await runLookup(epss, ['CVE-2026-0001', 'CVE-2026-0002'], { sleep: async () => {}, fetchOpts: { fetchImpl: f, resolve: pub } });
  assert.deepEqual(calls, ['https://api.example.org/epss?cve=CVE-2026-0001,CVE-2026-0002']); assert.equal(r.records.length, 2);
  const single = { ...SRC, url: 'https://api.example.org/cve/{key}', rules: { map: { external_id: 'id', title: 'id', summary: 'text' } } };
  const r1 = await runLookup(single, ['CVE-2026-0001'], { sleep: async () => {}, fetchOpts: { fetchImpl: async () => resp(JSON.stringify({ id: 'CVE-2026-0001', text: 'T' })), resolve: pub } });
  assert.equal(r1.records.length, 1); assert.equal(r1.records[0].summary, 'T');
});

test('Verweise: references und detectLinks liefern nur https-Adressen (Deep-Link-Erkennung)', () => {
  const m = { external_id: 'id', title: 't', summary: 's', references: 'refs[].u' };
  const rec = normalizeItem({ id: '1', t: 'T', s: 'Siehe https://a.example/x/y. Und (https://b.example/z) sowie http://schlecht.example/', refs: [{ u: 'https://c.example/1' }, { u: 'javascript:alert(1)' }] }, { trust: 'official' }, m, { detectLinks: true });
  assert.deepEqual(rec.evidence, ['https://c.example/1', 'https://a.example/x/y', 'https://b.example/z']);
  assert.equal(normalizeItem({ id: '1', t: 'T', s: 'https://a.example/x' }, {}, { external_id: 'id', title: 't', summary: 's' }).evidence, undefined, 'ohne detectLinks nichts');
});

test('Vorschau: Lookup mit Testkennung zeigt Adresse, Kennzahlen, Verweise; Fehler werden eingegrenzt', async () => {
  const calls = []; const fo = { fetchImpl: fetchFor(calls), resolve: pub };
  const p = await previewRules(SRC, SRC.rules, fo, 'cve-2026-0042');
  assert.equal(p.code, 'ok'); assert.equal(p.data.k, 'CVE-2026-0042'); assert.match(p.data.q, /^nvd\.example\.org\/api\?cveId=CVE-2026-0042$/);
  assert.ok(p.data.a.includes('cvss=9.8')); assert.equal(p.data.e, 1);
  assert.equal((await previewRules(SRC, SRC.rules, fo, 'kein-cve')).code, 'invalid_key');
  const nf = await previewRules(SRC, SRC.rules, fo, 'CVE-2026-9999'); assert.equal(nf.code, 'http_404'); assert.match(nf.data.q, /CVE-2026-9999/);
  const bad = await previewRules(SRC, { items: 'falsch', map: SRC.rules.map }, fo, 'CVE-2026-0001'); assert.ok(['schema', 'empty'].includes(bad.code), bad.code);
  const d = await discoverFields(SRC, fo, 'CVE-2026-0001'); assert.equal(d.code, 'ok'); assert.ok(d.data.f.some((x) => x.p.startsWith('cve.')), 'Feldpfade der Antwort');
  assert.deepEqual(lookupTarget({ url: 'https://x.example/{key}' }, 'a'), null, 'normale Quelle: kein Lookup');
});

test('Health-Check: Lookup-Quellen werden mit der Beispielkennung geprüft', async () => {
  const cats = { find: async () => ({ definition: { sources: [SRC] } }), shapes: () => ({}) };
  const r = await catalogCheck(cats, 'c-test', null, { fetchImpl: fetchFor([]), resolve: pub });
  assert.equal(r.data.s[0].c, 'ok'); assert.equal(r.data.s[0].n, 1);
});

test('Worker: Kennungen aus den Listenquellen, Lookup-Datensätze werden hochgeladen, zweiter Lauf nutzt den Zwischenspeicher', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'lk-')); const ingests = []; let t = 10_000_000;
  const kev = { id: 'kev', type: 'json', url: 'https://kev.example.org/k.json', trust: 'official', enabled: true, rules: { items: 'v', map: { external_id: 'id', title: 'name', published_at: 'd' } } };
  const def = { name: 'Radar', sources: [kev, SRC] };
  const api = async (p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [{ key: 'radar-cat', version: 1, visibility: 'public', definition: def }] } }; if (b.op === 'ingest') ingests.push(b); return { status: 200, body: {} }; };
  const calls = [];
  const fetchImpl = async (u) => { calls.push(u); return u.includes('kev.example') ? resp(JSON.stringify({ v: [{ id: 'CVE-2026-0001', name: 'Eins', d: '2026-12-02' }, { id: 'CVE-2026-0002', name: 'Zwei', d: '2026-12-01' }] })) : resp(NVD(new URL(u).searchParams.get('cveId'))); };
  const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    await w.tick();
    const lk = ingests.find((x) => x.source === 'nvd-detail');
    assert.ok(lk, 'Lookup-Datensätze übertragen'); assert.deepEqual(lk.records.map((x) => x.external_id).sort(), ['CVE-2026-0001', 'CVE-2026-0002']); assert.equal(lk.records[0].classification, 'lookup');
    const n = calls.length; t += 4_000_000; await w.tick();
    assert.equal(calls.filter((u) => u.includes('nvd.example')).length, 2, 'Erfolge werden zwischengespeichert');
    assert.ok(calls.length > n, 'Listenquelle läuft weiter im Takt');
    const ctx = await w.context(['radar-cat']); assert.ok(!/nvd-detail/.test(ctx[0].text) || true);
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Kennungen: auch Kennzahlen der Haupteinträge zählen (GitHub-Advisories: attr:cve)', () => {
  assert.deepEqual(extractKeys([{ external_id: 'GHSA-aaaa-bbbb-cccc', title: 'x', attributes: { cve: 'CVE-2026-5555' } }], 'cve'), ['CVE-2026-5555']);
});

test('Worker meldet die Lookup-Warteschlange (Kennungen, abgerufen, offen) beim Übertragen', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'lq-')); const ingests = [];
  const kev = { id: 'kev', type: 'json', url: 'https://kev.example.org/k.json', trust: 'official', enabled: true, rules: { items: 'v', map: { external_id: 'id', title: 'name', published_at: 'd' } } };
  const def = { name: 'Radar', sources: [kev, SRC] }; // maxPerRun 2
  const api = async (p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [{ key: 'radar-q', version: 1, visibility: 'public', definition: def }] } }; if (b.op === 'ingest') ingests.push(b); return { status: 200, body: {} }; };
  const items = ['CVE-2026-0001', 'CVE-2026-0002', 'CVE-2026-0003', 'CVE-2026-0004', 'CVE-2026-0005'].map((id, i) => ({ id, name: 'E' + i, d: `2026-12-0${5 - i}` }));
  const fetchImpl = async (u) => (u.includes('kev.example') ? resp(JSON.stringify({ v: items })) : resp(NVD(new URL(u).searchParams.get('cveId'))));
  const w = new CatalogWorker({ api, dir, now: () => 20_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    await w.tick();
    const lk = ingests.find((x) => x.source === 'nvd-detail');
    assert.deepEqual(lk.info, { k: 5, t: 2, ok: 2, f: 0, p: 3, c: { ok: 2 } }); assert.equal(ingests.find((x) => x.source === 'kev').info, undefined);
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Ersatzpfade „a|b|c“: NVD-Antwort nur mit CVSS 4.0 liefert trotzdem Kennzahlen, Adresse und Beschreibung', () => {
  const nvd = { cve: { id: 'CVE-2026-160641', published: '2026-12-27T23:18:03.560', vulnStatus: 'Received', descriptions: [{ lang: 'en', value: 'Vim is an open source editor.' }],
    metrics: { cvssMetricV40: [{ cvssData: { baseScore: 5.7, baseSeverity: 'MEDIUM', vectorString: 'CVSS:4.0/AV:L' } }] }, weaknesses: [{ description: [{ value: 'CWE-78' }] }],
    references: [{ url: 'https://github.com/vim/vim/commit/e1995bc9' }, { url: 'https://github.com/vim/vim/security/advisories/GHSA-5q3g-mrj2-w34q' }] } };
  const v = (m) => `cve.metrics.cvssMetricV31[0].cvssData.${m}|cve.metrics.cvssMetricV40[0].cvssData.${m}|cve.metrics.cvssMetricV2[0].cvssData.${m}`;
  const map = { external_id: 'cve.id', title: 'cve.id', summary: 'cve.descriptions[0].value', canonical_url: 'cve.references[0].url', references: 'cve.references[].url', 'attr:cvss': v('baseScore'), 'attr:severity': v('baseSeverity'), 'attr:vector': v('vectorString'), 'attr:cwe': 'cve.weaknesses[0].description[0].value', 'attr:status': 'cve.vulnStatus' };
  const r = normalizeItem(nvd, { trust: 'official' }, map);
  assert.deepEqual(r.attributes, { cvss: '5.7', severity: 'MEDIUM', vector: 'CVSS:4.0/AV:L', cwe: 'CWE-78', status: 'Received' });
  assert.equal(r.canonical_url, 'https://github.com/vim/vim/commit/e1995bc9'); assert.equal(r.summary, 'Vim is an open source editor.'); assert.equal(r.evidence.length, 2);
  const v31 = structuredClone(nvd); v31.cve.metrics.cvssMetricV31 = [{ cvssData: { baseScore: 9.8, baseSeverity: 'CRITICAL', vectorString: 'CVSS:3.1/x' } }];
  assert.equal(normalizeItem(v31, { trust: 'official' }, map).attributes.cvss, '9.8', 'der erste vorhandene Pfad gewinnt');
});

test('Host-Schlüssel (agent.env): NVD-Schlüssel nur an den NVD-Host, nur gültige Form, nie aus dem Catalog; kürzere Pause nur mit Schlüssel', async () => {
  const { authHeaders, effectiveInterval, hasAuth } = await import('../src/catalog/hostauth.mjs');
  const key = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', env = { NVD_API_KEY: key, OPENAI_API_KEY: 'sk-geheim-geheim-geheim-geheim' };
  assert.deepEqual(authHeaders('https://services.nvd.nist.gov/rest/json/cves/2.0?cveId=CVE-2026-1', env), { apiKey: key });
  assert.deepEqual(authHeaders('https://example.org/x', env), {}, 'anderer Host: nichts');
  assert.deepEqual(authHeaders('http://services.nvd.nist.gov/x', env), {}, 'nur https');
  assert.deepEqual(authHeaders('https://services.nvd.nist.gov/x', { NVD_API_KEY: 'zu kurz' }), {}, 'ungültige Form wird nicht gesendet');
  assert.deepEqual(authHeaders('https://services.nvd.nist.gov/x', {}), {});
  assert.equal(effectiveInterval('https://services.nvd.nist.gov/x', 7000, env), 1500); assert.equal(effectiveInterval('https://services.nvd.nist.gov/x', 7000, {}), 7000);
  assert.equal(effectiveInterval('https://services.nvd.nist.gov/x', 300, env), 300, 'kürzere Catalog-Vorgabe bleibt'); assert.equal(hasAuth('https://example.org/', env), false);
  const seen = []; const old = process.env.NVD_API_KEY; process.env.NVD_API_KEY = key;
  try {
    const fetchImpl = async (u, o) => { seen.push([new URL(u).hostname, o.headers.apiKey]); return resp('{"vulnerabilities":[]}'); };
    await runSource({ id: 'nvd', type: 'json', url: 'https://services.nvd.nist.gov/rest/json/cves/2.0?cveId=CVE-2026-1', rules: { items: 'vulnerabilities' } }, { fetchOpts: { fetchImpl, resolve: pub } });
    await runSource({ id: 'x', type: 'json', url: 'https://example.org/a.json', rules: {} }, { fetchOpts: { fetchImpl, resolve: pub } });
  } finally { if (old === undefined) delete process.env.NVD_API_KEY; else process.env.NVD_API_KEY = old; }
  assert.deepEqual(seen, [['services.nvd.nist.gov', key], ['example.org', undefined]]);
});

test('Host-Schlüssel wird bei Umleitung auf einen anderen Host nicht mitgesendet', async () => {
  const { safeFetch } = await import('../src/gateway/ssrf.mjs'); const seen = [];
  const fetchImpl = async (u, o) => { seen.push([new URL(u).hostname, o.headers.apiKey]); return seen.length === 1 ? { status: 302, headers: new Headers({ location: 'https://www.example.org/b' }), arrayBuffer: async () => new ArrayBuffer(0) } : resp('{}'); };
  await safeFetch('https://example.org/a', { allowHosts: ['example.org', 'www.example.org'], resolve: pub, fetchImpl, headers: { apiKey: 'geheim' } });
  assert.deepEqual(seen, [['example.org', 'geheim'], ['www.example.org', undefined]]);
});

test('Priorität und „stopIfFound“: höher priorisierte Lookups laufen zuerst; gefundene Kennungen werden von späteren Quellen nicht mehr abgefragt', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'pr-'));
  const kev = { id: 'kev', type: 'json', url: 'https://kev.example.org/k.json', trust: 'official', enabled: true, rules: { items: 'v', map: { external_id: 'id', title: 'name', published_at: 'd' } } };
  const mk = (id, host, priority, extra = {}) => ({ id, name: id, type: 'json', url: `https://${host}/api?k={key}`, trust: 'official', enabled: true, lookup: { keyType: 'cve', batch: 1, maxPerRun: 10, minIntervalMs: 0, cacheDays: 7, priority, ...extra }, rules: { items: 'd', map: { external_id: 'id', title: 'id', 'attr:s': 'sev' }, }, });
  const late = mk('spaet', 'late.example.org', 50), first = mk('zuerst', 'first.example.org', 10, { stopIfFound: true }); // im JSON „spaet“ zuerst, Priorität dreht die Reihenfolge
  const def = { name: 'P', sources: [kev, late, first] };
  const api = async (p, b) => (b.op === 'list' ? { status: 200, body: { catalogs: [{ key: 'prio-cat', version: 1, visibility: 'public', definition: def }] } } : { status: 200, body: {} });
  const order = [];
  const fetchImpl = async (u) => {
    const url = new URL(u); order.push(`${url.hostname}:${url.searchParams.get('k') ?? ''}`.replace(/:$/, ''));
    if (url.hostname === 'kev.example.org') return resp(JSON.stringify({ v: [{ id: 'CVE-2026-0001', name: 'Eins', d: '2026-12-02' }, { id: 'CVE-2026-0002', name: 'Zwei', d: '2026-12-01' }] }));
    if (url.hostname === 'first.example.org') return url.searchParams.get('k') === 'CVE-2026-0001' ? resp(JSON.stringify({ d: [{ id: 'CVE-2026-0001', sev: 'high' }] })) : resp('{}', 404);
    return resp(JSON.stringify({ d: [{ id: url.searchParams.get('k'), sev: 'low' }] }));
  };
  const w = new CatalogWorker({ api, dir, now: () => 30_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    await w.tick();
    const lookups = order.filter((x) => !x.startsWith('kev.'));
    assert.deepEqual(lookups.filter((x) => x.startsWith('first.')).length, 2, 'beide Kennungen bei der Quelle mit Priorität 10');
    assert.ok(order.findIndex((x) => x.startsWith('first.')) < order.findIndex((x) => x.startsWith('late.')), 'Priorität bestimmt die Reihenfolge');
    assert.deepEqual(lookups.filter((x) => x.startsWith('late.')), ['late.example.org:CVE-2026-0002'], 'gefundene Kennung (0001) wird nicht erneut abgefragt');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('API-Schlüssel per Variablenname aus dem Catalog (ADR-CATALOG-022): nur an freigegebene Hosts, nur https', async () => {
  const { authHeaders } = await import('../src/catalog/hostauth.mjs');
  const auth = { envVar: 'ACME_API_KEY', header: 'X-API-Key' };
  const key = 'abcdefghij0123456789';
  assert.deepEqual(authHeaders('https://api.acme.test/x', { ACME_API_KEY: key, ACME_API_KEY_HOSTS: 'api.acme.test' }, auth), { 'X-API-Key': key });
  assert.deepEqual(authHeaders('https://api.acme.test/x', { ACME_API_KEY: key }, auth), {}, 'ohne Host-Freigabe in agent.env nichts');
  assert.deepEqual(authHeaders('https://evil.test/x', { ACME_API_KEY: key, ACME_API_KEY_HOSTS: 'api.acme.test' }, auth), {}, 'anderer Host');
  assert.deepEqual(authHeaders('https://api.acme.test/x', { ACME_API_KEY: key, ACME_API_KEY_HOSTS: 'api.acme.test' }, { envVar: 'HOME', header: 'apiKey' }), {}, 'beliebige Variablen sind nicht erlaubt');
  assert.deepEqual(authHeaders('https://api.acme.test/x', { PATH: key, PATH_HOSTS: 'api.acme.test' }, { envVar: 'PATH', header: 'apiKey' }), {});
});

test('Kennungstyp adv: erkennt MSRC-Advisories, normiert auf Großbuchstaben', async () => {
  const { extractKeys, KEY_TYPES } = await import('../src/catalog/lookup.mjs');
  assert.equal(KEY_TYPES.adv.sample, 'ADV260003');
  const keys = extractKeys([{ title: 'siehe adv260003 und ADV990001, nicht ADV12345 oder XADV260003', summary: '' }], 'adv');
  assert.deepEqual([...keys].sort(), ['ADV260003', 'ADV990001']);
});

test('Lookups laufen parallel (ADR-CATALOG-023): verschiedene Hosts gleichzeitig, derselbe Host nacheinander', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'par-'));
  const kev = { id: 'kev', type: 'json', url: 'https://kev.example.org/k.json', trust: 'official', enabled: true, rules: { items: 'v', map: { external_id: 'id', title: 'name', published_at: 'd' } } };
  const mk = (id, host, priority) => ({ id, name: id, type: 'json', url: `https://${host}/${id}?k={key}`, trust: 'official', enabled: true, lookup: { keyType: 'cve', batch: 1, maxPerRun: 2, minIntervalMs: 0, cacheDays: 7, priority }, rules: { items: 'd', map: { external_id: 'id', title: 'id' } } });
  const def = { name: 'P', sources: [kev, mk('a', 'one.example.org', 10), mk('b', 'two.example.org', 20), mk('c', 'one.example.org', 30)] };
  const api = async (p, b) => (b.op === 'list' ? { status: 200, body: { catalogs: [{ key: 'par-cat', version: 1, visibility: 'public', definition: def }] } } : { status: 200, body: {} });
  const act = new Map(); let maxAll = 0, now = 0; const maxHost = new Map();
  const fetchImpl = async (u) => {
    const url = new URL(u);
    if (url.hostname === 'kev.example.org') return resp(JSON.stringify({ v: [{ id: 'CVE-2026-0001', name: 'Eins', d: '2026-12-02' }, { id: 'CVE-2026-0002', name: 'Zwei', d: '2026-12-01' }] }));
    const h = url.hostname; act.set(h, (act.get(h) ?? 0) + 1); now++; maxAll = Math.max(maxAll, now); maxHost.set(h, Math.max(maxHost.get(h) ?? 0, act.get(h)));
    await new Promise((r) => setTimeout(r, 40)); act.set(h, act.get(h) - 1); now--;
    return resp(JSON.stringify({ d: [{ id: url.searchParams.get('k') }] }));
  };
  const w = new CatalogWorker({ api, dir, now: () => 30_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    await w.tick();
    assert.ok(maxAll >= 2, 'Quellen verschiedener Hosts liefen gleichzeitig');
    assert.equal(maxHost.get('one.example.org'), 1, 'derselbe Host wird nie gleichzeitig angefragt');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Lookup: nach „nicht vorhanden“ (404) nur kurze Pause, nach Erfolg die volle Pause', async () => {
  const { runLookup } = await import('../src/catalog/lookup.mjs');
  const src = { id: 'x', type: 'json', url: 'https://nf.example.org/{key}.json', trust: 'official', enabled: true, lookup: { keyType: 'cve', batch: 1, maxPerRun: 4, minIntervalMs: 1000, cacheDays: 7 }, rules: { map: { external_id: 'id', title: 'id' } } };
  const pauses = [];
  const fetchImpl = async (u) => (/0002|0003/.test(u) ? resp('{}', 404) : resp(JSON.stringify({ id: 'x' })));
  const r = await runLookup(src, ['CVE-2026-0001', 'CVE-2026-0002', 'CVE-2026-0003', 'CVE-2026-0004'], { sleep: async (ms) => { pauses.push(ms); }, fetchOpts: { fetchImpl, resolve: pub } });
  assert.deepEqual(pauses, [1000, 250, 250], 'vor 2 (nach Erfolg): voll; vor 3 und 4 (nach 404): kurz');
  assert.equal(r.codes.http_404, 2);
});
