import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { parseXml } from '../src/catalog/xml.mjs';
import { parseSource, parseCsv, parseOpml, getPath, applyFilters } from '../src/catalog/adapters.mjs';
import { runSource } from '../src/catalog/engine.mjs';
import { CatalogWorker } from '../src/catalog/worker.mjs';

const RSS = `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>
<item><title>CVE-2026-1 &amp; Co</title><link>https://example.org/a</link><guid>g1</guid><pubDate>Mon, 21 Dec 2026 10:00:00 GMT</pubDate><description><![CDATA[<p>Text <b>fett</b></p>]]></description><category>security</category></item>
<item><title>Zweiter</title><link>https://example.org/b</link><guid>g2</guid><pubDate>Tue, 22 Dec 2026 10:00:00 GMT</pubDate></item>
<item><title>Doppelt</title><link>https://example.org/b2</link><guid>g2</guid></item></channel></rss>`;
const ATOM = `<feed xmlns="http://www.w3.org/2005/Atom"><entry><id>tag:1</id><title>Eins</title><link rel="alternate" href="https://example.org/e1"/><updated>2026-12-20T10:00:00Z</updated><summary>S</summary><category term="azure"/></entry></feed>`;
const pub = () => [{ address: '93.184.216.34' }];
const resp = (body, status = 200) => ({ status, headers: new Headers({ 'content-type': 'text/plain' }), arrayBuffer: async () => new TextEncoder().encode(body).buffer, text: async () => body, body: null });
const fo = (body, status) => ({ fetchImpl: async () => resp(body, status), resolve: pub });

test('XML: DOCTYPE/ENTITY (XXE, Billion Laughs) werden abgelehnt', () => {
  assert.throws(() => parseXml('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>'), /DOCTYPE/);
  assert.throws(() => parseXml('<a><b></a>'), /wohlgeformt/);
  assert.equal(parseXml('<a>&lt;x&gt; &#65; &unknown;</a>').text, '<x> A &unknown;');
});

test('RSS/Atom: Einträge, CDATA, Entitäten', () => {
  const r = parseSource('rss', RSS).items; assert.equal(r.length, 3); assert.equal(r[0].title, 'CVE-2026-1 & Co');
  assert.equal(parseSource('atom', ATOM).items[0].link, 'https://example.org/e1');
  assert.throws(() => parseSource('rss', '<html/>'), /RSS/);
});

test('JSON/CSV/OPML und Feldpfade', () => {
  const j = parseSource('json', JSON.stringify({ data: { list: [{ a: { id: 'x' }, t: 'T' }] } }), { items: 'data.list' });
  assert.equal(getPath(j.items[0], 'a.id'), 'x'); assert.equal(getPath({}, '__proto__.x'), undefined);
  assert.throws(() => parseSource('json', '{"x":1}'), /Eintragsliste/);
  assert.deepEqual(parseCsv('id,title\r\n1,"A, ""B"""\r\n2,C\r\n'), [{ id: '1', title: 'A, "B"' }, { id: '2', title: 'C' }]);
  assert.equal(parseOpml('<opml><body><outline text="x" xmlUrl="https://e.org/f"/><outline text="y" xmlUrl="http://e.org/f"/></body></opml>').length, 1);
});

test('Engine: normalisiert, entfernt Markup, dedupliziert, filtert', async () => {
  const src = { id: 'a', type: 'rss', url: 'https://example.org/feed', trust: 'official', rules: { filter: [{ field: 'title', op: 'contains', value: 'cve' }] } };
  const r = await runSource(src, { fetchOpts: fo(RSS) });
  assert.equal(r.code, 'ok'); assert.equal(r.records.length, 1); assert.equal(r.records[0].summary, 'Text fett'); assert.equal(r.records[0].trust_level, 'official');
  assert.equal(r.records[0].external_id, 'g1'); assert.equal(r.records[0].published_at, '2026-12-21T10:00:00.000Z'); assert.equal(r.dropped, 2);
  const all = await runSource({ ...src, rules: {} }, { fetchOpts: fo(RSS) }); assert.equal(all.records.length, 2); assert.equal(all.records[0].title, 'Zweiter'); // neueste zuerst, Duplikat entfernt
});

test('Engine: maxRecords hebt die Obergrenze je Quelle an (höchstens 500), sonst 200', async () => {
  const items = (n) => JSON.stringify({ v: Array.from({ length: n }, (_, i) => ({ id: 'id' + i, name: 'Eintrag ' + i })) });
  const src = { id: 'j', type: 'json', url: 'https://example.org/a.json', rules: { items: 'v', map: { external_id: 'id', title: 'name' } } };
  assert.equal((await runSource(src, { fetchOpts: fo(items(451)) })).records.length, 200, 'Standard bleibt 200');
  assert.equal((await runSource({ ...src, maxRecords: 500 }, { fetchOpts: fo(items(451)) })).records.length, 451, 'alle 451 Treffer');
  assert.equal((await runSource({ ...src, maxRecords: 100 }, { fetchOpts: fo(items(451)) })).records.length, 100, 'auch absenkbar');
  assert.equal((await runSource({ ...src, maxRecords: 5000 }, { fetchOpts: fo(items(800)) })).records.length, 500, 'harte Grenze 500');
  assert.equal((await runSource({ ...src, maxRecords: 'viele' }, { fetchOpts: fo(items(300)) })).records.length, 200, 'ungültiger Wert: Standard');
});

test('Engine: Fehlercodes, Schema-Drift, leere Zuordnung', async () => {
  const j = { id: 'j', type: 'json', url: 'https://example.org/a.json', rules: { items: 'v', map: { external_id: 'id', title: 'name' } } };
  const body = JSON.stringify({ v: [{ id: '1', name: 'Eins' }] });
  const first = await runSource(j, { fetchOpts: fo(body) }); assert.equal(first.records.length, 1); assert.equal(first.drift, false);
  const renamed = JSON.stringify({ v: [{ id: '1', titel: 'Eins' }] });
  const d = await runSource(j, { fetchOpts: fo(renamed), prevShape: first.shape }); assert.equal(d.code, 'schema'); assert.equal(d.drift, true);
  assert.equal((await runSource(j, { fetchOpts: fo('x', 404) })).code, 'http_404');
  assert.equal((await runSource(j, { fetchOpts: fo('x', 429) })).code, 'rate_limited');
  assert.equal((await runSource({ ...j, url: 'http://example.org/a' }, {})).code, 'blocked');
  assert.equal((await runSource({ ...j, type: 'rss' }, { fetchOpts: fo('nope') })).code, 'xml_invalid');
  assert.equal((await runSource({ ...j, url: 'https://example.org/a' }, { fetchOpts: { fetchImpl: async () => { throw new Error('x'); }, resolve: pub } })).code, 'network');
});

test('Filter: word-Operator ohne Regex-Injektion', () => {
  assert.equal(applyFilters({ title: 'Patch für Azure Kubernetes' }, [{ field: 'title', op: 'word', value: 'azure' }]), true);
  assert.equal(applyFilters({ title: 'Azurerot' }, [{ field: 'title', op: 'word', value: 'azure' }]), false);
  assert.equal(applyFilters({ title: 'a(b' }, [{ field: 'title', op: 'word', value: 'a(b' }]), true);
});

test('Worker: öffentlicher Catalog wird übertragen, privater nie; Zustand verhindert Wiederholung', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'cat-')); const calls = [];
  const mk = (key, visibility) => ({ key, version: 1, visibility, definition: { sources: [{ id: 'a', type: 'rss', url: 'https://example.org/feed', enabled: true }, { id: 'off', type: 'rss', url: 'https://example.org/x', enabled: false }] } });
  const api = async (path, body) => { calls.push(body); return body.op === 'list' ? { status: 200, body: { catalogs: [mk('pub-cat', 'public'), mk('priv-cat', 'private')] } } : { status: 200, body: { result: {} } }; };
  let t = 10_000_000; const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: fo(RSS) });
  try {
    const r = await w.tick(); assert.equal(r.ran, 2); assert.equal(r.uploaded, 2);
    const ing = calls.filter((c) => c.op === 'ingest'); assert.equal(ing.length, 1); assert.equal(ing[0].catalog, 'pub-cat'); assert.match(ing[0].next, /^\d{4}-\d\d-\d\dT/);
    assert.equal((await w.tick()).ran, 0); // gleiche Zeit: nichts erneut
    w.requestFetch('pub-cat'); assert.equal((await w.tick()).ran, 1, 'Sofortabruf nur des gewählten Catalogs');
    assert.equal((await w.tick()).ran, 0, 'Anforderung ist verbraucht');
    w.requestFetch(); assert.equal((await w.tick()).ran, 2, 'ohne Angabe: alle');
    t += 3_700_000; assert.equal((await w.tick()).ran, 2);
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Worker.context: Catalog-Einträge als untrusted Dokument, nur aktive Quellen, Cache', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'cat-')); let fetches = 0;
  const def = { name: 'Mein Catalog', sources: [{ id: 'a', name: 'Quelle A', type: 'rss', url: 'https://example.org/feed', enabled: true, trust: 'official' }, { id: 'off', type: 'rss', url: 'https://example.org/x', enabled: false }] };
  const api = async () => ({ status: 200, body: { catalogs: [{ key: 'my-cat', version: 3, visibility: 'public', definition: def }] } });
  const fetchImpl = async () => { fetches++; return resp(RSS); };
  const w = new CatalogWorker({ api, dir, now: () => 5_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    const docs = await w.context(['my-cat', 'fehlt']);
    assert.equal(docs.length, 2); assert.match(docs[0].text, /Unvertrauenswürdige Daten/); assert.match(docs[0].text, /Zweiter \(Quelle A, Vertrauen: official\)/); assert.match(docs[1].text, /nicht aktiv oder unbekannt/);
    await w.context(['my-cat']); assert.equal(fetches, 1); // Zwischenspeicher
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Definition: catalogs validiert; Altfelder (catalogMode/webSearch) werden verworfen, Recherche braucht Catalog, @source entfällt im Runner-Auftrag', async () => {
  const { validateDefinition } = await import('../src/definition.mjs'); const { toRunnerDefinition } = await import('../src/localdef.mjs');
  const base = { name: 'x', task: 't', instructions: 'i', provider: 'mock', review: true, component: 'research', sources: ['https://example.org/a'], webSearch: true, catalogMode: 'combine' };
  assert.equal(validateDefinition({ ...base }).ok, false, 'Recherche ohne Catalog');
  const ok = validateDefinition({ ...base, catalogs: ['security-radar'] }); assert.equal(ok.ok, true);
  assert.equal(ok.def.webSearch, undefined); assert.equal(ok.def.catalogMode, undefined); assert.deepEqual(ok.def.sources, []);
  assert.equal(validateDefinition({ ...base, catalogs: ['Bad Key'] }).ok, false);
  const r = toRunnerDefinition(ok.def); assert.doesNotMatch(r.instructions_text, /@source/); assert.deepEqual(r.sources_allowlist, []); assert.equal(r.web_search, false);
});

test('Health-Check: Quelle für Quelle (Status, Aktualität, Drift, Zuordnung), auch für inaktive Catalogs', async () => {
  const { runProbe } = await import('../src/probes.mjs');
  const dir = mkdtempSync(join(tmpdir(), 'cat-'));
  const def = { name: 'C', sources: [{ id: 'gut', type: 'rss', url: 'https://example.org/feed', enabled: false }, { id: 'kaputt', type: 'rss', url: 'https://example.org/404', enabled: false },
    { id: 'json', type: 'json', url: 'https://example.org/j', enabled: false, rules: { items: 'v', map: { external_id: 'id', title: 'name' } } }] };
  const calls = []; const api = async (p, b) => { calls.push(b.op); return b.op === 'list' ? { status: 200, body: { catalogs: [] } } : { status: 200, body: { catalog: { key: 'prueffall', version: 1, visibility: 'public', definition: def } } }; };
  const fetchImpl = async (u) => (u.endsWith('/404') ? resp('x', 404) : u.endsWith('/j') ? resp(JSON.stringify({ v: [{ id: '1', titel: 'x' }] })) : resp(RSS));
  const w = new CatalogWorker({ api, dir, now: () => 9_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  try {
    const r = await runProbe({ type: 'catalog', catalog: 'prueffall' }, { catalogs: w, fetchOpts: { fetchImpl, resolve: pub } });
    assert.equal(r.code, 'partial'); assert.ok(calls.includes('get'));
    const by = Object.fromEntries(r.data.s.map((x) => [x.i, x]));
    assert.equal(by.gut.c, 'ok'); assert.equal(by.gut.n, 2); assert.equal(by.gut.d, '2026-12-22'); assert.equal(by.gut.du, 1); assert.equal(by.kaputt.c, 'http_404'); assert.equal(by.json.c, 'schema');
    assert.ok(JSON.stringify(r.data).length <= 2048);
    assert.equal((await runProbe({ type: 'catalog', catalog: 'prueffall', source: 'gut' }, { catalogs: w, fetchOpts: { fetchImpl, resolve: pub } })).code, 'ok');
    assert.equal((await runProbe({ type: 'catalog', catalog: 'Bad Key' }, { catalogs: w })).code, 'unsupported');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('Rule Builder: Feld-Discovery (JSON-Listenpfad, Feldpfade, Beispielwerte) und Regelvorschau', async () => {
  const { runProbe } = await import('../src/probes.mjs'); const { listPaths, flattenFields } = await import('../src/catalog/discover.mjs');
  assert.deepEqual(listPaths({ meta: 1, data: { vulnerabilities: [{ id: 1 }] } }), ['data.vulnerabilities']); assert.deepEqual(listPaths([{ a: 1 }]), ['']);
  const f = flattenFields([{ cve: { id: 'CVE-1', descriptions: [{ lang: 'en', value: 'Beschreibung' }] }, tags: ['a', 'b'], n: 3 }]);
  assert.deepEqual(f.map((x) => x.p), ['cve.id', 'cve.descriptions[0].lang', 'cve.descriptions[0].value', 'tags', 'tags[0]', 'n']);
  assert.equal(f.find((x) => x.p === 'tags').v, 'a, b');
  const body = JSON.stringify({ meta: {}, vulnerabilities: [{ cve: { id: 'CVE-1', text: 'Eins' } }, { cve: { id: 'CVE-2', text: 'Zwei' } }] });
  const fetchOpts = { fetchImpl: async () => resp(body), resolve: pub };
  const def = { name: 'C', sources: [{ id: 'quelle', type: 'json', url: 'https://example.org/j', enabled: false }] };
  const w = new CatalogWorker({ api: async () => ({ status: 200, body: { catalog: { key: 'rb-cat', version: 1, definition: def } } }), dir: tmpdir(), now: () => 1, fetchOpts });
  const fields = await runProbe({ type: 'catalog', mode: 'fields', catalog: 'rb-cat', source: 'quelle' }, { catalogs: w, fetchOpts });
  assert.equal(fields.code, 'ok'); assert.equal(fields.data.l, 'vulnerabilities'); assert.deepEqual(fields.data.f.map((x) => x.p), ['cve.id', 'cve.text']); assert.equal(fields.data.n, 2);
  const prev = await runProbe({ type: 'catalog', mode: 'preview', catalog: 'rb-cat', source: 'quelle', rules: { items: 'vulnerabilities', map: { external_id: 'cve.id', title: 'cve.text' }, filter: [{ field: 'title', op: 'contains', value: 'zwei' }] } }, { catalogs: w, fetchOpts });
  assert.equal(prev.code, 'ok'); assert.equal(prev.data.n, 1); assert.equal(prev.data.fi, 1); assert.equal(prev.data.r[0].t, 'Zwei'); assert.equal(prev.data.r[0].i, 'CVE-2');
  const wrong = await runProbe({ type: 'catalog', mode: 'preview', catalog: 'rb-cat', source: 'quelle', rules: { items: 'vulnerabilities', map: { external_id: 'cve.nope', title: 'cve.nope' } } }, { catalogs: w, fetchOpts });
  assert.equal(wrong.code, 'schema'); // falsche Zuordnung wird sichtbar statt still leer
  assert.equal((await runProbe({ type: 'catalog', mode: 'fields', catalog: 'rb-cat' }, { catalogs: w, fetchOpts })).code, 'unsupported');
});

test('Source Registry am Agent: dieselbe Quelle in zwei Catalogs wird pro Zyklus nur einmal abgerufen', async () => {
  let hits = 0; const fetchImpl = async () => { hits++; return resp(body); };
  const body = '<?xml version="1.0"?><rss><channel><item><title>A</title><link>https://example.org/a</link><guid>1</guid><pubDate>Sat, 20 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>';
  const src = { id: 'feed-a', name: 'A', type: 'rss', url: 'https://example.org/same.xml', enabled: true };
  const mk = (key) => ({ key, version: 1, visibility: 'public', definition: { name: key, visibility: 'public', sources: [src] } });
  const calls = [];
  const w = new CatalogWorker({ api: async (p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [mk('cat-one'), mk('cat-two')] } }; calls.push(b); return { status: 200, body: { result: {} } }; }, dir: mkdtempSync(join(tmpdir(), 'reg-')), now: () => 10_000_000, fetchOpts: { fetchImpl, resolve: pub } });
  const out = await w.tick();
  assert.equal(out.ran, 2); assert.equal(hits, 1, 'ein Abruf für beide Catalogs'); assert.equal(calls.filter((c) => c.op === 'ingest').length, 2, 'beide Catalogs bekommen die Einträge');
});

test('Laufstatus: Start vor dem Abruf, Ende nach der Übertragung; Fehler der Statusmeldung stören nicht', async () => {
  const order = []; const body = '<?xml version="1.0"?><rss><channel><item><title>A</title><link>https://example.org/a</link><guid>1</guid></item></channel></rss>';
  const src = { id: 'feed-a', name: 'A', type: 'rss', url: 'https://example.org/s.xml', enabled: true };
  const cat = { key: 'cat-one', version: 1, visibility: 'public', definition: { name: 'c', visibility: 'public', sources: [src] } };
  const api = async (p, b) => { order.push(b.op); if (b.op === 'list') return { status: 200, body: { catalogs: [cat] } }; if (b.op === 'run_start') throw new Error('offline'); return { status: 200, body: { result: {} } }; };
  const w = new CatalogWorker({ api, dir: mkdtempSync(join(tmpdir(), 'run-')), now: () => 10_000_000, fetchOpts: { fetchImpl: async () => resp(body), resolve: pub } });
  await w.tick();
  assert.deepEqual(order, ['list', 'run_start', 'ingest', 'run_end']);
});

test('Fakten (deterministisch), bedingte Abrufe (ETag/304) und Retry mit Backoff', async () => {
  const { extractFacts } = await import('../src/catalog/facts.mjs'); const { runSource } = await import('../src/catalog/engine.mjs');
  const f = extractFacts({ title: 'Dienst X will be retired on 30 September 2026', summary: 'Behebt CVE-2026-12345 in macOS 15.2 und cve-2026-12345', canonical_url: 'https://example.org/a' });
  assert.deepEqual(f.map((x) => `${x.e.t}:${x.p}:${x.v}`), ['cve:referenced_by:https://example.org/a', 'item:retirement_date:2026-09-30', 'product:version_mentioned:15.2']);
  assert.deepEqual(extractFacts({ title: 'Nichts Besonderes', summary: '' }), []);
  const body = '<?xml version="1.0"?><rss><channel><item><title>T</title><link>https://example.org/a</link><guid>1</guid></item></channel></rss>';
  const src = { id: 's', type: 'rss', url: 'https://example.org/f.xml', enabled: true };
  const seen = []; const fi1 = async (u, o) => { seen.push(o.headers); return { status: 200, headers: new Headers({ etag: '"v1"', 'last-modified': 'Sat, 20 Dec 2026 10:00:00 GMT' }), arrayBuffer: async () => Buffer.from(body) }; };
  const r1 = await runSource(src, { fetchOpts: { fetchImpl: fi1, resolve: pub }, sleep: async () => {} });
  assert.equal(r1.code, 'ok'); assert.equal(r1.etag, '"v1"'); assert.equal(r1.records.length, 1);
  const fi2 = async (u, o) => { seen.push(o.headers); return { status: 304, headers: new Headers(), arrayBuffer: async () => Buffer.from('') }; };
  const r2 = await runSource(src, { fetchOpts: { fetchImpl: fi2, resolve: pub }, cond: { etag: r1.etag, lm: r1.lm }, sleep: async () => {} });
  assert.equal(r2.code, 'not_modified'); assert.equal(seen[1]['if-none-match'], '"v1"'); assert.ok(seen[1]['if-modified-since']);
  let n = 0; const sleeps = []; const flaky = async () => { n++; return n < 3 ? { status: 503, headers: new Headers(), arrayBuffer: async () => Buffer.from('') } : { status: 200, headers: new Headers(), arrayBuffer: async () => Buffer.from(body) }; };
  const r3 = await runSource(src, { fetchOpts: { fetchImpl: flaky, resolve: pub }, sleep: async (ms) => sleeps.push(ms) });
  assert.equal(r3.code, 'ok'); assert.equal(n, 3); assert.equal(sleeps.length, 2); assert.ok(sleeps[1] >= 500, 'Backoff wächst');
  n = 0; const down = async () => { n++; throw new Error('ECONNRESET'); }; const r4 = await runSource(src, { fetchOpts: { fetchImpl: down, resolve: pub }, sleep: async () => {}, retries: 2 });
  assert.equal(r4.code, 'network'); assert.equal(n, 3, 'nach 2 Wiederholungen aufgegeben');
});

test('Deep Link Fetcher: nur freigegebene Hosts/Pfade/Typen, Weiterleitungen und interne Ziele blockiert, Abschnitte und Fakten extrahiert', async () => {
  const { fetchReference } = await import('../src/catalog/deeplink.mjs');
  const html = '<html><head><title>Retirement</title></head><body><main><h1>Dienst X</h1><p>Dienst X will be retired on 30 September 2026. Betrifft CVE-2026-1234.</p></main></body></html>';
  const mkRes = (status, ct, text, loc) => ({ status, headers: new Headers({ ...(ct ? { 'content-type': ct } : {}), ...(loc ? { location: loc } : {}) }), arrayBuffer: async () => Buffer.from(text) });
  const policy = { enabled: true, hosts: ['learn.example.org'], paths: ['/docs'], types: ['html', 'json'], maxBytes: 100_000 };
  const ok = await fetchReference('https://learn.example.org/docs/x', policy, { fetchImpl: async () => mkRes(200, 'text/html; charset=utf-8', html), resolve: pub });
  assert.equal(ok.code, 'ok'); assert.equal(ok.doc.title, 'Retirement'); assert.equal(ok.doc.sections[0].h, 'Dienst X'); assert.equal(ok.doc.hash.length, 64);
  assert.deepEqual(ok.doc.facts.map((f) => f.p), ['referenced_by', 'retirement_date']);
  const calls = []; const spy = async (u) => { calls.push(u); return mkRes(200, 'text/html', html); };
  assert.equal((await fetchReference('https://evil.example.org/docs/x', policy, { fetchImpl: spy, resolve: pub })).code, 'host_not_allowed');
  assert.equal((await fetchReference('https://learn.example.org/other', policy, { fetchImpl: spy, resolve: pub })).code, 'path_not_allowed');
  assert.equal((await fetchReference('http://learn.example.org/docs/x', policy, { fetchImpl: spy, resolve: pub })).code, 'invalid');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', { ...policy, enabled: false }, { fetchImpl: spy, resolve: pub })).code, 'host_not_allowed');
  assert.equal(calls.length, 0, 'bei abgelehnten Zielen kein Netzwerkaufruf');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', policy, { fetchImpl: async () => mkRes(302, null, '', 'https://other.example.net/x'), resolve: pub })).code, 'blocked', 'Weiterleitung auf fremden Host');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', policy, { fetchImpl: spy, resolve: async () => [{ address: '10.0.0.5' }] })).code, 'blocked', 'interne Adresse (SSRF)');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', policy, { fetchImpl: async () => mkRes(200, 'application/pdf', '%PDF'), resolve: pub })).code, 'type_not_allowed');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', policy, { fetchImpl: async () => mkRes(404, 'text/html', ''), resolve: pub })).code, 'http_404');
  assert.equal((await fetchReference('https://learn.example.org/docs/x', { ...policy, maxBytes: 50 }, { fetchImpl: async () => mkRes(200, 'text/html', html), resolve: pub })).code, 'too_large');
});

test('Worker: Deep Links neuer Einträge werden abgelegt, Fehler als Lücke gemeldet, nichts doppelt abgerufen', async () => {
  const feed = '<?xml version="1.0"?><rss><channel><item><title>Dienst X</title><link>https://learn.example.org/docs/a</link><guid>1</guid></item><item><title>Y</title><link>https://learn.example.org/docs/missing</link><guid>2</guid></item></channel></rss>';
  const page = '<html><body><main><h1>A</h1><p>Text zu A</p></main></body></html>';
  const hits = []; const fetchImpl = async (u) => { hits.push(u); const x = String(u); if (x.endsWith('f.xml')) return resp(feed); if (x.endsWith('/a')) return { status: 200, headers: new Headers({ 'content-type': 'text/html' }), arrayBuffer: async () => Buffer.from(page) }; return { status: 404, headers: new Headers(), arrayBuffer: async () => Buffer.from('') }; };
  const def = { name: 'c', visibility: 'public', linkPolicy: { enabled: true, hosts: ['learn.example.org', 'example.org'], paths: [], types: ['html'], maxLinks: 2, maxBytes: 100000 }, sources: [{ id: 'f', name: 'F', type: 'rss', url: 'https://example.org/f.xml', enabled: true }] };
  const posted = []; let now = 10_000_000;
  const w = new CatalogWorker({ api: async (p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [{ key: 'dl-cat', version: 1, visibility: 'public', definition: def }] } }; posted.push(b); return { status: 200, body: { result: {} } }; }, dir: mkdtempSync(join(tmpdir(), 'dl-')), now: () => now, fetchOpts: { fetchImpl, resolve: pub } });
  await w.tick();
  const docs = posted.filter((b) => b.op === 'document');
  assert.equal(docs.length, 2); assert.equal(docs.find((d) => d.url.endsWith('/a')).status, 'ok'); assert.equal(docs.find((d) => d.url.endsWith('/a')).sections[0].h, 'A');
  assert.equal(docs.find((d) => d.url.endsWith('/missing')).status, 'http_404');
  now += 4_000_000; const before = hits.filter((u) => String(u).includes('/docs/')).length; await w.tick();
  assert.equal(hits.filter((u) => String(u).includes('/docs/')).length, before, 'erfolgreiche Dokumente (7 Tage) und Fehler (1 Tag) werden nicht erneut abgerufen');
});

test('Worker.find: neue Quelle im Catalog ist für Prüfungen sofort bekannt (Liste nicht älter als 20 s)', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'cw-'));
  let defs = [{ key: 'tst-find', definition: { sources: [{ id: 'a' }] } }]; let t = 1_000_000;
  const api = async () => ({ status: 200, body: { catalogs: defs } });
  const w = new CatalogWorker({ api, dir, now: () => t });
  assert.equal((await w.find('tst-find')).definition.sources.length, 1);
  defs = [{ key: 'tst-find', definition: { sources: [{ id: 'a' }, { id: 'b' }] } }];
  t += 5_000; assert.equal((await w.find('tst-find')).definition.sources.length, 1, 'innerhalb von 20 s: Zwischenspeicher');
  t += 30_000; assert.equal((await w.find('tst-find')).definition.sources.length, 2, 'danach: aktuelle Definition');
  rmSync(dir, { recursive: true, force: true });
});

test('parseSource json: doppelt kodierte Antwort (JSON als String) wird gelesen; Nicht-JSON-String bleibt Schemafehler', () => {
  const inner = JSON.stringify([{ CVE: 'CVE-2026-1', severity: 'critical' }]);
  const r = parseSource('json', JSON.stringify(inner));
  assert.equal(r.items.length, 1); assert.equal(r.items[0].CVE, 'CVE-2026-1');
  assert.throws(() => parseSource('json', JSON.stringify('kein json')), (e) => e.code === 'schema');
  assert.throws(() => parseSource('json', JSON.stringify('[kaputt')), (e) => e.code === 'format');
});
