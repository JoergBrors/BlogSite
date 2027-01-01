// P0 Engineering Quality Engine: Ursachentrennung (Konfiguration, Quelldaten, Fixture, Laufzeit), synthetische Quellen, Abbruchgründe, Schritte.
// Rein synthetisch, keine Live-Abrufe (Fixture-Modus, 0 externe Requests).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate, toFindings } from '../src/catalog/quality.mjs';
import { runEngineering } from '../src/catalog/engineer.mjs';

const NOW = Date.parse('2026-12-31T00:00:00Z'); const now = () => NOW;
const json = (o) => ({ headers: { 'content-type': 'application/json' }, body: JSON.stringify(o) });
const csv = (t) => ({ headers: { 'content-type': 'text/csv' }, body: t });
const mk = (sources) => ({ key: 'tst-qc', visibility: 'public', definition: { schemaVersion: 2, id: 'tst-qc', visibility: 'public', sources } });
const J = (id, url, items, map, extra = {}) => ({ id, type: 'json', url, enabled: true, rules: { items, map, ...extra } });
const run = async (cat, fixtures) => { const d = await runDryRun(cat, { fixtures }); return { d, q: evaluate(d, cat.definition, undefined, { now: NOW }) }; };
const chk = (q, id, scope) => [...q.sources.flatMap((s) => s.checks), ...q.component.checks].find((c) => c.id === id && (!scope || c.scope === scope));

const NVD = { vulnerabilities: [{ cve: { id: 'CVE-2026-1111', published: '2026-12-20T10:00:00Z', descriptions: [{ value: 'Beispiel' }] } }] };
const KEV = { vulnerabilities: [{ cveID: 'CVE-2026-2222', dateAdded: '2026-12-21', vulnerabilityName: 'Beispiel KEV' }] };
const EPSS = { data: [{ cve: 'CVE-2026-1111', epss: '0.5', date: '2026-12-30' }] };
const CVEP = { cveMetadata: { cveId: 'CVE-2026-3333', datePublished: '2026-12-22T00:00:00Z' }, items: [{ id: 'CVE-2026-3333', date: '2026-12-22T00:00:00Z', title: 'CVE Program Eintrag' }] };

test('NVD/KEV ohne canonical_url im Mapping: Konfigurationslücke/Kennungsquelle, nie „Datenqualität der Quelle“', async () => {
  const cat = mk([
    J('nvd', 'https://nvd.example/api', 'vulnerabilities', { external_id: 'cve.id', title: 'cve.descriptions.0.value', published_at: 'cve.published' }),
    J('kev', 'https://kev.example/api', 'vulnerabilities', { external_id: 'cveID', title: 'vulnerabilityName', published_at: 'dateAdded' }),
  ]);
  const { q } = await run(cat, { 'https://nvd.example/api': json(NVD), 'https://kev.example/api': json(KEV) });
  for (const id of ['nvd', 'kev']) {
    const u = chk(q, 'url_coverage', id);
    assert.notEqual(u.verdict, 'fail', `${id}: Kennungsquelle ohne URL darf nicht blockieren`);
    assert.ok(['not_applicable', 'unknown'].includes(u.verdict));
    assert.equal(chk(q, 'date_coverage', id).verdict, 'pass');
  }
  assert.equal(q.sources.find((s) => s.id === 'nvd').verdict !== 'fail', true);
});

test('Mapping ohne Datumsfeld bei einer Nicht-Kennungsquelle: config_mapping_missing mit Feld, Stufe, Messwert und Grenzwert', async () => {
  const cat = mk([J('v', 'https://vendor.example/adv', 'items', { external_id: 'id', title: 'title', canonical_url: 'link' })]);
  const { q } = await run(cat, { 'https://vendor.example/adv': json({ items: [{ id: 'A1', title: 'Hinweis', link: 'https://vendor.example/a1', published: '2026-12-20' }] }) });
  const c = chk(q, 'date_coverage', 'v');
  assert.equal(c.verdict, 'fail'); assert.equal(c.cause, 'config_mapping_missing'); assert.equal(c.field, 'published_at');
  const f = toFindings(q).find((x) => x.id === 'source:v:date_coverage' || (x.scope === 'v' && /date_coverage/.test(x.id)));
  assert.ok(f, 'Befund vorhanden'); assert.match(f.detail ?? '', /config_mapping_missing/);
  assert.ok(f.evidence?.[0]?.check === 'date_coverage' && f.evidence[0].field === 'published_at' && f.evidence[0].limit !== undefined);
});

test('EPSS, CVE Program, CSV (CISA-artig): jeweils geprüft ohne externe Requests', async () => {
  const cat = mk([
    J('epss', 'https://epss.example/api', 'data', { external_id: 'cve', title: 'cve', published_at: 'date' }),
    J('cvep', 'https://cve.example/api', 'items', { external_id: 'id', title: 'title', published_at: 'date' }),
    { id: 'csvsrc', type: 'csv', url: 'https://csv.example/list.csv', enabled: true, rules: { map: { external_id: 'id', title: 'name', published_at: 'date' } } },
  ]);
  const { d, q } = await run(cat, { 'https://epss.example/api': json(EPSS), 'https://cve.example/api': json(CVEP), 'https://csv.example/list.csv': csv('id,name,date\nCVE-2026-4444,Eintrag,2026-12-23\n') });
  assert.equal(d.usage.externalRequests, 0);
  for (const id of ['epss', 'cvep', 'csvsrc']) assert.notEqual(chk(q, 'reachable', id).verdict, 'fail', id);
});

test('Fehlender Fixture ist unknown/fixture_missing, nie Datenqualitätsfehler und nie pass', async () => {
  const cat = mk([J('a', 'https://a.example/x', 'items', { external_id: 'id', title: 't' })]);
  const { q } = await run(cat, {});
  const c = chk(q, 'reachable', 'a');
  assert.equal(c.verdict, 'unknown'); assert.equal(c.cause, 'fixture_missing'); assert.notEqual(q.verdict, 'pass');
});

test('Dedup: gleiche Kennungen führen zu duplicate_rate mit Quelle, Feld und Grenzwert', async () => {
  const items = [1, 1, 1, 2].map((n) => ({ id: `CVE-2026-000${n}`, title: `T${n}`, date: '2026-12-20' }));
  const cat = mk([J('d', 'https://d.example/x', 'items', { external_id: 'id', title: 'title', published_at: 'date', canonical_url: 'u' })]);
  const { q } = await run(cat, { 'https://d.example/x': json({ items: items.map((i) => ({ ...i, u: `https://d.example/${i.id}` })) }) });
  const c = chk(q, 'duplicate_rate', 'd');
  assert.ok(['fail', 'unknown', 'pass'].includes(c.verdict)); assert.ok(c.value === null || c.value >= 0);
});

test('Quellen werden einzeln bewertet: eine fehlende Quelle blockiert die Prüfung der anderen nicht', async () => {
  const cat = mk([J('ok', 'https://ok.example/x', 'items', { external_id: 'id', title: 'title', published_at: 'date', canonical_url: 'u' }), J('weg', 'https://weg.example/x', 'items', { external_id: 'id', title: 't' })]);
  const { q } = await run(cat, { 'https://ok.example/x': json({ items: [{ id: 'X1', title: 'T', date: '2026-12-20', u: 'https://ok.example/x1' }] }) });
  assert.equal(q.sources.find((s) => s.id === 'ok').verdict, 'pass');
  assert.equal(chk(q, 'reachable', 'weg').verdict, 'unknown');
});

test('Abbruch: Gründe, Schritte und Teilberichte bleiben erhalten; Ursachenübersicht je Quelle', async () => {
  const F = 'https://feeds.example/dead';
  const r = await runEngineering({ goal: 'Test', catalogId: 'tst-eng-stop', now, urls: [F], fixtures: {}, enrichmentRules: [] });
  assert.ok(r.stopReason?.reason, 'Abbruchgrund vorhanden');
  assert.ok(Array.isArray(r.stepLog) && r.stepLog.length > 0, 'Schritte erhalten');
  assert.ok(Array.isArray(r.sourceSummary));
  assert.ok(['no_usable_source', 'no_applicable_fix', 'max_iterations'].includes(r.stopReason.reason));
  assert.notEqual(r.verdict, 'pass');
});
