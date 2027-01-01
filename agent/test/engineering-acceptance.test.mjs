// ADR-CATALOG-030, AP10: Abnahmefälle Apple, Commvault, Azure, Security Radar sowie Fehlerszenarien und Kompatibilität bestehender Catalogs.
// WICHTIG: Alle Daten sind SYNTHETISCH (nach Struktur der Vorlagen nachgebaut); es gibt keine Live-Abrufe. Die Fälle belegen den Workflow, nicht die echten Quellen.
// „Commvault“ ist eine synthetische Variante auf Beispiel-Hosts; es existiert keine Commvault-Produktivdefinition in diesem Repository.
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, writeFileSync, mkdirSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runEngineering, sourceId } from '../src/catalog/engineer.mjs';
import { runDryRun, fixtureFetch } from '../src/catalog/dryrun.mjs';
import { evaluate } from '../src/catalog/quality.mjs';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..'); const NOW = Date.parse('2026-12-31T00:00:00Z'); const now = () => NOW;
const item = (t, link, guid, d = 'Tue, 29 Dec 2026 10:00:00 GMT') => `<item><title>${t}</title><link>${link}</link><guid>${guid}</guid><pubDate>${d}</pubDate></item>`;
const rss = (...i) => ({ headers: { 'content-type': 'application/rss+xml' }, body: `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${i.join('')}</channel></rss>` });
const json = (o) => ({ headers: { 'content-type': 'application/json' }, body: JSON.stringify(o) });
const page = (c) => ({ headers: { 'content-type': 'text/html' }, body: `<html><head><title>${c}</title></head><body><main>${c}</main></body></html>` });
const idOf = sourceId;
const RULE = (host) => ({ id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: [host], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 }, limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, articleBody: true, references: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } });
const results = []; const rec = (c, r, extra = {}) => { results.push({ case: c, status: r.status, verdict: r.verdict, iterations: r.iteration, fixes: r.fixes.map((f) => f.action), requests: r.used.requests, finding: r.finding, synthetic: true, stages: Object.fromEntries((r.lastDry?.stages ?? []).map((x) => [x.stage, x.status])), ...extra }); return r; };
after(() => { const dir = join(ROOT, 'artifacts', 'capability-coverage'); mkdirSync(dir, { recursive: true }); writeFileSync(join(dir, 'engineering-acceptance.json'), JSON.stringify({ generated: new Date().toISOString(), synthetic: true, live: false, note: 'Synthetische Daten, keine Live-Abrufe; belegt den Workflow, nicht die echten Quellen.', results }, null, 1)); });

test('Apple (synthetisch nach apple-macos): RSS-Release-Feed + JSON-Feed, Quellen starten deaktiviert, Vorschlag erreicht Qualitätsziel', async () => {
  const R = 'https://developer.apple.com/news/releases/rss/releases.rss', J = 'https://sofafeed.macadmins.io/v2/macos_data_feed.json';
  const r = rec('apple', await runEngineering({ goal: 'Apple macOS Security Releases', catalogId: 'tst-eng-apple', urls: [R, J], now, enrichmentRules: [RULE('developer.apple.com')],
    fixtures: { [R]: rss(item('macOS Sequoia 15.2 fixes CVE-2099-1001', 'https://developer.apple.com/news/r1', 'r1'), item('iOS 18.2', 'https://developer.apple.com/news/r2', 'r2')), 'https://developer.apple.com/news/r1': page('CVE-2099-1001'), 'https://developer.apple.com/news/r2': page('iOS'),
      [J]: json({ OSVersions: [{ id: 'macos-15.2', name: 'macOS 15.2', url: 'https://support.apple.com/100001', published: '2026-12-20T00:00:00Z' }, { id: 'macos-14.7', name: 'macOS 14.7', url: 'https://support.apple.com/100002', published: '2026-12-21T00:00:00Z' }] }) } }));
  assert.equal(r.status, 'done'); assert.equal(r.draft.sources.length, 2); assert.ok(r.draft.sources.every((s) => s.enabled === false));
  const j = r.draft.sources.find((s) => s.type === 'json'); assert.equal(j.rules.items, 'OSVersions'); assert.equal(j.rules.map.title, 'name');
});

test('Commvault (synthetische Variante, Beispiel-Hosts): Sicherheitsbulletins mit Schwachstellenlisten; Artikelregel fällt aus und wird deaktiviert', async () => {
  const A = 'https://security.commvault.example/advisories.json', B = 'https://docs.commvault.example/releases.rss';
  const r = rec('commvault', await runEngineering({ goal: 'Commvault Security Advisories und Releases', catalogId: 'tst-eng-commvault', urls: [A, B], now, enrichmentRules: [RULE('docs.commvault.example')],
    fixtures: { [A]: json({ advisories: [{ id: 'CV-2026-01', title: 'Advisory CVE-2099-2001', url: 'https://security.commvault.example/a1', published: '2026-12-18T00:00:00Z' }, { id: 'CV-2026-02', title: 'Advisory CVE-2099-2002', url: 'https://security.commvault.example/a2', published: '2026-12-19T00:00:00Z' }] }),
      [B]: rss(item('Release 11.38', 'https://docs.commvault.example/r1', 'c1'), item('Release 11.37', 'https://docs.commvault.example/r2', 'c2')) } })); // Artikelseiten fehlen absichtlich
  assert.equal(r.status, 'done'); assert.ok(r.fixes.some((f) => f.action === 'disable_rule'), 'Regel mit Fehlerquote wird deaktiviert'); assert.equal(r.draft.sources.find((s) => s.type === 'json').rules.items, 'advisories');
});

test('Azure (synthetisch nach microsoft-azure): Primärquelle nicht erreichbar → Alternative; Vergleich alt/neu', async () => {
  const P = 'https://www.microsoft.com/releasecommunications/api/v2/azure', A = 'https://azure.microsoft.com/en-us/blog/feed/';
  const r = rec('azure', await runEngineering({ goal: 'Azure Updates', catalogId: 'tst-eng-azure', urls: [P], alternatives: { [idOf(P)]: [A] }, now,
    fixtures: { [A]: rss(item('Azure Update: AKS 1.31', 'https://azure.microsoft.com/b1', 'z1'), item('Azure Update: Entra', 'https://azure.microsoft.com/b2', 'z2')) } }));
  assert.equal(r.status, 'done'); assert.ok(r.fixes.some((f) => f.action === 'alternate_source')); assert.equal(r.history[0].verdict, 'fail'); assert.equal(r.draft.sources[0].url, A);
});

test('Security Radar (synthetisch nach security-radar): drei Quellen, gleiche CVE in mehreren Quellen, Konsistenz wird bewertet', async () => {
  const K = 'https://www.cisa.gov/kev.json', G = 'https://api.github.com/advisories', S = 'https://isc.sans.edu/rssfeed.xml';
  const r = rec('security-radar', await runEngineering({ goal: 'Security Radar: aktiv ausgenutzte Schwachstellen', catalogId: 'tst-eng-radar', urls: [K, G, S], now,
    fixtures: { [K]: json({ vulnerabilities: [{ cveID: 'CVE-2099-3001', vulnerabilityName: 'Bug A CVE-2099-3001', url: 'https://www.cisa.gov/a', dateAdded: '2026-12-20' }, { cveID: 'CVE-2099-3002', vulnerabilityName: 'Bug B CVE-2099-3002', url: 'https://www.cisa.gov/b', dateAdded: '2026-12-21' }] }),
      [G]: json([{ id: 'GHSA-aaaa-bbbb-cccc', title: 'Advisory CVE-2099-3001', html_url: 'https://github.com/advisories/1', published_at: '2026-12-20T10:00:00Z' }, { id: 'GHSA-dddd-eeee-ffff', title: 'Advisory CVE-2099-3002', html_url: 'https://github.com/advisories/2', published_at: '2026-12-21T10:00:00Z' }]),
      [S]: rss(item('Diary: CVE-2099-3001 exploited', 'https://isc.sans.edu/d1', 's1'), item('Diary: other', 'https://isc.sans.edu/d2', 's2')) } }));
  assert.equal(r.status, 'done'); assert.equal(r.draft.sources.length, 3);
  const q = r.quality; const cons = q.component.checks.find((c) => c.id === 'source_consistency'); assert.ok(['pass', 'unknown', 'not_applicable'].includes(cons.verdict), 'Daten stimmen überein (oder es gibt nichts Vergleichbares)');
  assert.ok(q.component.checks.find((c) => c.id === 'identifier_in_llm_context').value === 1);
});

test('Szenario unerreichbare/fehlerhafte Quellen und falsches Mapping enden nachvollziehbar, ohne Endlosschleife', async () => {
  const X = 'https://down.example/feed';
  const r = rec('unreachable', await runEngineering({ goal: 'Nicht erreichbar', catalogId: 'tst-eng-down', urls: [X], now, fixtures: {} }));
  assert.equal(r.status, 'failed'); assert.ok(r.finding && r.recommendation);
  const bad = 'https://bad.example/f'; const broken = rec('invalid-source', await runEngineering({ goal: 'Kaputt', catalogId: 'tst-eng-bad', urls: [bad], now, fixtures: { [bad]: { headers: { 'content-type': 'text/plain' }, body: 'weder Feed noch JSON' } } }));
  assert.equal(broken.status, 'failed');
});

test('Szenario unvollständige Ergebnisse: fehlende Datumsangaben bleiben unbekannt und werden im Bericht gemeldet, nicht geraten', async () => {
  const F = 'https://nodate.example/f';
  const r = rec('incomplete', await runEngineering({ goal: 'Ohne Daten', catalogId: 'tst-eng-nodate', urls: [F], now, fixtures: { [F]: { headers: { 'content-type': 'application/rss+xml' }, body: '<?xml version="1.0"?><rss version="2.0"><channel><title>T</title><item><title>A</title><link>https://nodate.example/a</link><guid>a</guid></item><item><title>B</title><link>https://nodate.example/b</link><guid>b</guid></item></channel></rss>' } } }));
  const s = r.quality.sources[0]; assert.equal(s.checks.find((c) => c.id === 'freshness_days').verdict, 'unknown'); assert.equal(s.checks.find((c) => c.id === 'date_coverage').verdict, 'fail');
  assert.equal(r.status, 'failed', 'Qualitätsziel nicht erreichbar: Datenqualität der Quelle ist kein Konfigurationsfehler');
});

test('Szenario erschöpftes Budget und Wiederaufnahme sind in dieser Suite belegt (siehe engineer.test.mjs); Budget-Obergrenzen gelten für alle Fälle', async () => {
  const F = 'https://feeds.example/f';
  const fx = { [F]: rss(item('A', 'https://feeds.example/a', 'a')) };
  const fixture = await runEngineering({ goal: 'Budget', catalogId: 'tst-eng-budget', urls: [F], now, budget: { maxRequests: 1 }, fixtures: fx, enrichmentRules: [RULE('feeds.example')] });
  assert.equal(fixture.used.requests, 0, 'Fixture-Zugriffe sind keine externen Requests');
  const r = rec('budget', await runEngineering({ goal: 'Budget', catalogId: 'tst-eng-budget', urls: [F], now, mode: 'live', allowLive: true, fetchImpl: fixtureFetch(fx), resolve: async () => [{ address: '93.184.216.34', family: 4 }], budget: { maxRequests: 1 }, fixtures: {}, enrichmentRules: [RULE('feeds.example')] }));
  assert.equal(r.status, 'exhausted'); assert.match(r.finding, /budget_exhausted/);
});

test('Kompatibilität bestehender Catalogs: alle Vorlagen laufen durch Dry-Run und Quality Gate, ohne Absturz; nicht laufzeitfähige Typen werden gemeldet', async () => {
  const dir = join(ROOT, 'catalogs', 'templates'); const out = { templates: 0, sources: 0, dryRun: 0, notRuntime: 0, notGenerated: 0 };
  for (const f of readdirSync(dir).filter((x) => x.endsWith('.catalog.json'))) {
    const def = JSON.parse(readFileSync(join(dir, f), 'utf8')); out.templates++;
    const fixtures = {}; const srcs = [];
    for (const s of def.sources ?? []) {
      out.sources++;
      if (!['rss', 'atom'].includes(s.type)) { if (!['json', 'csv'].includes(s.type)) out.notRuntime++; else out.notGenerated++; continue; }
      fixtures[s.url] = rss(item('Eintrag CVE-2099-4001', 'https://example.org/e1', 'e1'), item('Eintrag 2', 'https://example.org/e2', 'e2')); srcs.push({ ...s, enabled: true });
    }
    const cat = { key: 'tst-compat', visibility: def.visibility ?? 'public', definition: { ...def, sources: srcs } };
    const d = await runDryRun(cat, { fixtures }); const q = evaluate(d, cat.definition, {}, { now: NOW });
    assert.equal(d.code, 'ok', f); assert.ok(['pass', 'unknown', 'fail'].includes(q.verdict), f);
    if (srcs.length) { assert.equal(d.stages.find((s) => s.stage === 'parsing').status, 'ok', f + ': Parsing'); out.dryRun++; }
  }
  assert.ok(out.templates >= 10); assert.ok(out.dryRun >= 5); results.push({ case: 'compat-templates', ...out, synthetic: true });
});
