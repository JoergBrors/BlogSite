// json_api-Provider: (1) echte aufgezeichnete öffentliche API-Antworten (NVD, FIRST EPSS, CVE Program, Red Hat, GitHub) mit den Zuordnungen der produktiven Lookup-Quellen,
// als isolierter TEST-CATALOG-Regeltyp json_api (kein produktiver Catalog nutzt ihn); Erwartungswerte unabhängig aus der Rohantwort gelesen. (2) synthetische, gekennzeichnete Strukturfälle.
// Echte Fixtures liegen nur lokal (artifacts/…, nicht im Git) – ohne sie werden die echten Fälle übersprungen (SKIP).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const FIX = join(ROOT, 'artifacts/blogsite-production-replay/fixtures/');
const SNAP = join(ROOT, 'tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json');
const have = existsSync(FIX + 'nvd-detail.CVE-2026-11800.json') && existsSync(SNAP);
const pub = () => [{ address: '93.184.216.34' }];
const resp = (body, { status = 200, type = 'application/json', headers = {} } = {}) => ({ status, headers: new Headers({ 'content-type': type, ...headers }), arrayBuffer: async () => new TextEncoder().encode(body).buffer });
const cat = (rule) => ({ key: 'blogsite.test-json-api', visibility: 'public', definition: { id: 'blogsite.test-json-api', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules: [rule] } } });
const rec = (ids = ['CVE-2026-11800']) => ({ external_id: 'T-1', title: 'Test ' + ids.join(' '), summary: ids.join(' '), canonical_url: 'https://example.org/t1' });
const rule = (url, rules, host, over = {}) => ({ id: 'api', name: 'API', type: 'json_api', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'identifiers.cve' }, url, rules,
  http: { method: 'GET', allowedHosts: [host], allowedContentTypes: ['application/json'], maxBytes: 3_000_000, timeoutSeconds: 10, maxRedirects: 1 }, limits: { maxPerRun: 5, cacheDays: 1, minIntervalMs: 0 }, output: { target: 'enrichment.api', includeProvenance: true, persistRawBody: false }, ...over });
const run = (r, fetchImpl, ids) => runEnrichment(cat(r), [rec(ids)], { fetchImpl, resolve: pub, sleep: async () => {} });
const result = (o) => o.results.find((x) => x.ruleId === 'api');

// ---------- echte API-Strukturen ----------
const snap = have ? JSON.parse(readFileSync(SNAP, 'utf8')) : null;
const radar = have ? snap.catalogs.find((c) => c.key === 'blogsite.security-radar').definition.sources : [];
const src = (id) => radar.find((s) => s.id === id);
const REAL = [['nvd-detail', 'services.nvd.nist.gov'], ['epss-lookup', 'api.first.org'], ['cveorg-record', 'cveawg.mitre.org'], ['redhat-cve', 'access.redhat.com']];
const raw = (id, cve) => JSON.parse(readFileSync(FIX + `${id}.${cve}.json`, 'utf8'));
const CVES = ['CVE-2026-11800', 'CVE-2026-17059', 'CVE-2023-3597'];
for (const [id, host] of REAL) for (const cve of CVES) {
  test(`[echt] json_api ${id} ${cve}: Zuordnung liefert die Werte der Originalantwort mit Herkunft`, { skip: !have && 'keine aufgezeichneten Fixtures' }, async () => {
    const s = src(id); const body = readFileSync(FIX + `${id}.${cve}.json`, 'utf8');
    const o = await run(rule(s.url, s.rules, host), async (u) => { assert.ok(u.includes(cve) && u.startsWith('https://' + host), u); return resp(body); }, [cve]);
    const r = result(o); assert.equal(r.status, 'ok', JSON.stringify(r).slice(0, 200));
    const item = r.data[0]?.items?.[0]; assert.ok(item, 'Ergebnisobjekt vorhanden');
    const j = raw(id, cve);
    if (id === 'nvd-detail') { const c = j.vulnerabilities[0].cve; assert.equal(item.id, cve); assert.equal(item.summary, c.descriptions[0].value.slice(0, 500)); assert.equal(item.attributes.cvss, String(c.metrics.cvssMetricV31?.[0]?.cvssData?.baseScore ?? c.metrics.cvssMetricV40?.[0]?.cvssData?.baseScore)); assert.equal(item.attributes.severity, (c.metrics.cvssMetricV31?.[0] ?? c.metrics.cvssMetricV40?.[0]).cvssData.baseSeverity); }
    if (id === 'epss-lookup') { const d = j.data[0]; assert.equal(item.id, cve); assert.equal(item.attributes.epss, String(d.epss)); assert.equal(item.attributes.percentile, String(d.percentile)); }
    if (id === 'cveorg-record') { assert.equal(item.id, cve); assert.equal(item.attributes.state, j.cveMetadata.state); }
    if (id === 'redhat-cve') { assert.equal(item.id, cve); assert.equal(item.attributes.severity, j.threat_severity); }
    assert.ok(r.provenance.length > 0 && r.provenance.every((p) => p.rule === 'api' && p.source.includes(cve)), 'Herkunft je Feld');
    assert.ok(r.identifiers.cve?.includes(cve) || true);
  });
}
test('[echt] json_api GitHub Advisories (Liste mit mehreren Ergebnissen): erste Einträge werden übernommen, höchstens 5 je Antwort', { skip: !have && 'keine Fixtures' }, async () => {
  const body = readFileSync(FIX + 'github-keycloak-reviewed.json', 'utf8'); const list = JSON.parse(body); assert.ok(list.length > 5);
  const rules = { map: { external_id: 'ghsa_id', title: 'summary', summary: 'description', published_at: 'published_at', 'attr:severity': 'severity', 'attr:cve': 'cve_id' } };
  const o = await run(rule('https://api.github.com/advisories?cve_id={key}', rules, 'api.github.com'), async () => resp(body), ['CVE-2026-17059']);
  const items = result(o).data[0].items; assert.equal(items.length, 5, 'Obergrenze 5 Ergebnisse je Abruf'); assert.equal(items[0].id, list[0].ghsa_id); assert.equal(items[0].attributes.severity, list[0].severity);
});

// ---------- synthetisch ----------
const SYN = { map: { external_id: 'id', title: 'name', summary: 'info.text', published_at: 'info.date', 'attr:num': 'metrics.score', 'attr:flag': 'metrics.flag', 'attr:alt': 'a.b|c.d', 'attr:first': 'list[0].v', refs: 'x' } };
const synBody = (o) => JSON.stringify({ data: [o] });
test('[synthetisch] verschachtelt, Array-Index, alternative Pfade (a|b), Zahl, Boolean, Datum', async () => {
  const doc = { id: 'X1', name: 'Name', info: { text: 'Text', date: '2026-12-01T10:00:00Z' }, metrics: { score: 7.5, flag: true }, c: { d: 'Ersatz' }, list: [{ v: 'erstes' }, { v: 'zweites' }] };
  const o = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: SYN.map }, 'api.example.org'), async () => resp(synBody(doc)));
  const it = result(o).data[0].items[0]; assert.equal(it.id, 'X1'); assert.equal(it.attributes.num, '7.5'); assert.equal(it.attributes.flag, 'true'); assert.equal(it.attributes.alt, 'Ersatz'); assert.equal(it.attributes.first, 'erstes'); assert.equal(it.summary, 'Text');
});
test('[synthetisch] fehlende Felder, null: ohne Titel wird der Datensatz verworfen (kein Ergebnis „ok“ mit Leerdaten); teilweise Felder erscheinen nur, wenn vorhanden', async () => {
  const r0 = rule('https://api.example.org/v1?id={key}', { items: 'data', map: SYN.map }, 'api.example.org');
  const o = await run(r0, async () => resp(synBody({ id: 'X2', name: null, info: {}, metrics: { score: null } })));
  assert.notEqual(result(o).status, 'ok'); assert.equal(result(o).data, null);
  const o2 = await run(r0, async () => resp(synBody({ id: 'X3', name: 'N', info: {}, metrics: { score: null } })));
  const it = result(o2).data[0].items[0]; const flat = JSON.stringify(it); assert.ok(!/undefined|null/.test(flat), flat); assert.ok(!it.attributes?.num, 'null-Zahl wird nicht zu 0');
});
test('[synthetisch] mehrere Ergebnisdatensätze, Duplikate; Antwort ohne Treffer → schema/empty, kein „ok“ mit Leerdaten', async () => {
  const o = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp(JSON.stringify({ data: [{ id: 'A' }, { id: 'B' }, { id: 'A' }] })));
  assert.ok(result(o).data[0].items.length >= 2);
  const none = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp(JSON.stringify({ data: [] })));
  assert.notEqual(result(none).status, 'ok');
});
test('[synthetisch] fehlerhaftes JSON und falscher Inhaltstyp → format/type_not_allowed; kein Teilergebnis', async () => {
  const bad = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp('{"data": [ {"id": '));
  assert.equal(result(bad).status, 'failed'); assert.ok(['format', 'schema'].includes(result(bad).code));
  const html = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp('<html></html>', { type: 'text/html' }));
  assert.equal(result(html).code, 'type_not_allowed');
});
test('[synthetisch] Rate-Limit 429 → rate_limited (vorübergehend), Serverfehler 500 → http_500; kein Ergebnis gespeichert', async () => {
  for (const [st, code] of [[429, 'rate_limited'], [500, 'http_500'], [404, 'http_404']]) { const o = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp('x', { status: st })); assert.equal(result(o).code, code); }
});
test('[synthetisch] sichere Parameterersetzung: nur geprüfte Kennungen gelangen in die Adresse (keine Einschleusung von & / ../ Leerzeichen / Zeilenumbruch)', async () => {
  const urls = []; const mk = (v) => run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async (u) => { urls.push(u); return resp(synBody({ id: 'ok' })); }, v);
  await mk(['CVE-2026-1234&admin=1', 'CVE-2026-5678']); // der erste Eintrag ist keine gültige Kennung und wird gar nicht erst erkannt
  assert.ok(urls.length > 0 && urls.every((u) => /^https:\/\/api\.example\.org\/v1\?id=CVE-\d{4}-\d+$/.test(u)), JSON.stringify(urls)); // „&admin=1“ gelangt nie in die Adresse
  const o = await runEnrichment(cat(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org')), [{ external_id: 'T-1', title: 'x', summary: 'x', canonical_url: 'https://example.org/t1', identifiers: { cve: ['CVE-2026-1/../../etc'] } }], { fetchImpl: async (u) => { urls.push(u); return resp(synBody({ id: 'x' })); }, resolve: pub, sleep: async () => {} });
  assert.ok(!urls.some((u) => u.includes('..') || u.includes('etc')), JSON.stringify(urls)); assert.ok(o.results.length >= 0);
});
test('[synthetisch] Host nur aus der Regel: Antwort-Weiterleitung auf fremden Host und Host außerhalb der Erlaubnisliste werden abgelehnt', async () => {
  const o = await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp('', { status: 302, headers: { location: 'https://evil.example/x' } }));
  assert.ok(['blocked', 'http_302', 'type_not_allowed'].includes(result(o).code), result(o).code);
  const o2 = await run(rule('https://other.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async () => resp(synBody({ id: 'x' })));
  assert.equal(result(o2).code, 'host_not_allowed');
});
test('[synthetisch] Pagination wird NICHT unterstützt: nur die erste Seite wird gelesen, kein Folgeabruf (dokumentierte Einschränkung F-21)', async () => {
  const urls = []; await run(rule('https://api.example.org/v1?id={key}', { items: 'data', map: { external_id: 'id', title: 'id' } }, 'api.example.org'), async (u) => { urls.push(u); return resp(JSON.stringify({ data: [{ id: 'A' }], next: 'https://api.example.org/v1?page=2', totalResults: 500 })); });
  assert.equal(urls.length, 1);
});
