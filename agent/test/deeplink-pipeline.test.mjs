// P0 Deep-Link-Pipeline (ADR-CATALOG-015): Kandidatenwahl, Richtlinie, Dry-Run-Stufe „deeplinks“, Quality-Gate, Cache-Invalidierung. GMM-600-Muster, Fixtures, keine KI, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalizeLink, policyCheck, selectLinks, linkPolicyHash, fetchReference } from '../src/catalog/deeplink.mjs';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate } from '../src/catalog/quality.mjs';

const POL = { enabled: true, hosts: ['docs.gmm.example'], paths: ['/docs'], types: ['html'], maxLinks: 2, maxBytes: 500000 };

test('Normalisierung: Fragment/Tracking entfernt, nur https ohne Zugangsdaten', () => {
  assert.equal(normalizeLink('https://Docs.GMM.example/docs/a?utm_source=x&id=1#top'), 'https://docs.gmm.example/docs/a?id=1');
  assert.equal(normalizeLink('http://docs.gmm.example/docs/a'), null);
  assert.equal(normalizeLink('https://user:pw@docs.gmm.example/docs/a'), null);
  assert.equal(normalizeLink('javascript:alert(1)'), null);
});

test('Richtlinie: Host exakt, Pfad als Präfix, leere Pfadliste erlaubt alle', () => {
  assert.equal(policyCheck(POL, 'https://docs.gmm.example/docs/x'), null);
  assert.equal(policyCheck(POL, 'https://docs.gmm.example/blog/x'), 'path_not_allowed');
  assert.equal(policyCheck(POL, 'https://sub.docs.gmm.example/docs/x'), 'host_not_allowed', 'keine Subdomain-Ausweitung');
  assert.equal(policyCheck({ ...POL, paths: [] }, 'https://docs.gmm.example/blog/x'), null);
  assert.equal(policyCheck({ ...POL, enabled: false }, 'https://docs.gmm.example/docs/x'), 'host_not_allowed');
});

test('Regression: unzulässige Seitenrahmen-Links verbrauchen maxLinks nicht mehr', () => {
  const urls = ['https://cdn.other.example/a', 'https://twitter.com/x', 'https://docs.gmm.example/blog/nope', 'https://docs.gmm.example/docs/a#s1', 'https://docs.gmm.example/docs/a', 'https://docs.gmm.example/docs/b', 'https://docs.gmm.example/docs/c'];
  const r = selectLinks(POL, urls);
  assert.deepEqual(r.eligible, ['https://docs.gmm.example/docs/a', 'https://docs.gmm.example/docs/b']);
  assert.deepEqual(r.skipped, { host_not_allowed: 2, path_not_allowed: 1, duplicate: 1, limit: 1 });
  assert.equal(r.candidates, 7);
});

test('Richtlinien-Hash ändert sich bei Host-, Pfad-, Typ- und Grenzänderung, nicht bei Reihenfolge', () => {
  const h = linkPolicyHash(POL);
  assert.equal(h, linkPolicyHash({ ...POL, hosts: [...POL.hosts] }));
  for (const p of [{ hosts: ['docs.gmm.example', 'x.example'] }, { paths: ['/docs', '/kb'] }, { types: ['html', 'json'] }, { maxLinks: 3 }, { enabled: false }]) assert.notEqual(linkPolicyHash({ ...POL, ...p }), h);
  assert.equal(linkPolicyHash({ ...POL, hosts: ['b.example', 'a.example'] }), linkPolicyHash({ ...POL, hosts: ['a.example', 'b.example'] }));
});

const FEED = `<?xml version="1.0"?><rss version="2.0"><channel><title>GMM</title>
<item><title>Release CVE-2099-1001</title><link>https://news.gmm.example/r1</link><guid>g1</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item>
<item><title>Release CVE-2099-1002</title><link>https://news.gmm.example/r2</link><guid>g2</guid><pubDate>Wed, 30 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>`;
const ART = (n) => ({ headers: { 'content-type': 'text/html' }, body: `<html><head><title>Release ${n}</title></head><body><main><p>Details zu ${n}. Siehe <a href="https://docs.gmm.example/docs/notes-${n}?utm_medium=x#v">Release Notes</a> und <a href="https://social.example/share">Teilen</a> und <a href="https://docs.gmm.example/blog/off-${n}">Blog</a>.</p></main></body></html>` });
const DOC = (n) => ({ headers: { 'content-type': 'text/html' }, body: `<html><head><title>Notes ${n}</title></head><body><main><h1>Release Notes ${n}</h1><p>Die Version behebt mehrere Fehler im Backup-Dienst und verbessert die Stabilität der Wiederherstellung deutlich.</p><h2>Bekannte Probleme</h2><p>Keine bekannten Einschränkungen in dieser Version des Produkts.</p></main></body></html>` });
const FX = { 'https://feeds.gmm.example/f': { headers: { 'content-type': 'application/rss+xml' }, body: FEED }, 'https://news.gmm.example/r1': ART(1), 'https://news.gmm.example/r2': ART(2), 'https://docs.gmm.example/docs/notes-1': DOC(1), 'https://docs.gmm.example/docs/notes-2': DOC(2) };
const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: ['news.gmm.example'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 }, limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, description: true, articleBody: true, references: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const cat = (linkPolicy) => ({ key: 'tst-gmm', visibility: 'public', definition: { schemaVersion: 2, id: 'tst-gmm', visibility: 'public', sources: [{ id: 'f', type: 'rss', url: 'https://feeds.gmm.example/f', enabled: true, rules: {} }], ...(linkPolicy ? { linkPolicy } : {}), enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules: [RULE] } } });
const st = (r, n) => r.stages.find((s) => s.stage === n);
const gate = (r, def) => evaluate(r, def).component.checks.find((c) => c.id === 'deeplink_documents');

test('Dry-Run: extrahierte Referenzen der Anreicherung werden als Deep Links abgerufen und mit Metriken je Dokument belegt', async () => {
  const c = cat({ ...POL, hosts: ['docs.gmm.example'], paths: ['/docs'] });
  const r = await runDryRun(c, { fixtures: FX });
  const s = st(r, 'deeplinks');
  assert.equal(s.status, 'ok'); assert.equal(s.out.ok, 2); assert.equal(s.out.failed, 0); assert.equal(s.out.requested, 2);
  assert.equal(s.out.fromReferences, 2, 'Kandidaten stammen aus den extrahierten Referenzen');
  assert.equal(s.out.skipped.host_not_allowed, 4, 'canonical_url und Teilen-Link je Datensatz'); assert.equal(s.out.skipped.path_not_allowed, 2);
  assert.equal(s.requests, 2); assert.equal(s.cacheHits, 0);
  assert.deepEqual(s.out.documents.map((d) => d.code), ['ok', 'ok']); assert.ok(s.out.documents.every((d) => d.bytes > 0 && d.sections >= 1 && d.hash.length === 12));
  assert.equal(r.usage.byUrl['https://docs.gmm.example/docs/notes-1'], 1, 'normalisierte Adresse ohne Tracking/Fragment');
  // Ohne belegten Server-Replay (Speicherung, MCP) ist das Gate unbekannt – kein PASS ohne Ausführungsnachweis
  const g = gate(r, c.definition); assert.equal(g.verdict, 'unknown');
});

test('Gate: Abruf + Replay (gespeichert, MCP lesbar) ⇒ pass; Replay-Fehler ⇒ fail', async () => {
  const c = cat(POL);
  const replay = (docs) => ({ kind: 'server-replay', simulated: false, replay: { stages: { documents: docs } }, store: async (recs) => ({ stored: recs.length, rejected: [] }) });
  const ok = await runDryRun(c, { fixtures: FX, sink: replay({ status: 'ok', stored: 2, sections: 6, rejected: {}, mcp: { status: 'ok', checked: 2, ok: 2 } }) });
  assert.equal(st(ok, 'deeplinks').status, 'ok'); assert.equal(gate(ok, c.definition).verdict, 'pass');
  const bad = await runDryRun(c, { fixtures: FX, sink: replay({ status: 'failed', stored: 1, rejected: { host_not_allowed: 1 }, mcp: { status: 'failed', checked: 1, ok: 0 } }) });
  assert.equal(st(bad, 'deeplinks').status, 'failed'); assert.ok(st(bad, 'deeplinks').errors.includes('deeplink_replay_failed'));
  const g = gate(bad, c.definition); assert.equal(g.verdict, 'fail'); assert.equal(g.critical, true);
});

test('Gate: Richtlinie aktiv, aber kein zulässiger Link ⇒ fail (nie stilles PASS); deaktiviert ⇒ nicht anwendbar', async () => {
  const mism = cat({ ...POL, hosts: ['andere.example'] });
  const r = await runDryRun(mism, { fixtures: FX }); const s = st(r, 'deeplinks');
  assert.equal(s.status, 'failed'); assert.ok(s.errors.includes('deeplink_no_eligible_links')); assert.ok(s.gaps.some((x) => x.startsWith('deeplink_skipped:host_not_allowed')));
  assert.equal(gate(r, mism.definition).verdict, 'fail');
  const off = await runDryRun(cat(null), { fixtures: FX });
  assert.equal(st(off, 'deeplinks').status, 'skipped'); assert.equal(gate(off, cat(null).definition).verdict, 'not_applicable');
  const noHosts = await runDryRun(cat({ ...POL, hosts: [] }), { fixtures: FX });
  assert.ok(st(noHosts, 'deeplinks').errors.includes('deeplink_no_hosts'));
});

test('Fehlende Fixture und HTTP-Fehler werden je Dokument gemeldet, nicht als Erfolg', async () => {
  const fx = { ...FX }; delete fx['https://docs.gmm.example/docs/notes-2'];
  const r = await runDryRun(cat(POL), { fixtures: fx }); const s = st(r, 'deeplinks');
  assert.equal(s.out.ok, 1); assert.equal(s.out.failed, 1); assert.equal(s.out.byCode.fixture_missing, 1);
  assert.ok(s.gaps.includes('deeplink_failed:fixture_missing:1'));
  const f404 = await fetchReference('https://docs.gmm.example/docs/x', POL, { fetchImpl: async () => ({ status: 404, headers: new Headers(), text: async () => '', arrayBuffer: async () => new ArrayBuffer(0) }), resolve: async () => [{ address: '93.184.216.34', family: 4 }] });
  assert.equal(f404.code, 'http_404');
});

test('SSRF-Schutz bleibt: private Ziele und fremde Weiterleitungen werden nicht abgerufen', async () => {
  const priv = await fetchReference('https://docs.gmm.example/docs/x', POL, { fetchImpl: async () => { throw new Error('darf nicht abgerufen werden'); }, resolve: async () => [{ address: '10.0.0.5', family: 4 }] });
  assert.ok(['blocked', 'network'].includes(priv.code), `privates Ziel: ${priv.code}`);
  assert.equal((await fetchReference('https://169.254.169.254/docs/x', POL, {})).code, 'host_not_allowed');
  assert.equal((await fetchReference('http://docs.gmm.example/docs/x', POL, {})).code, 'invalid');
});

// ---- Produktiver Worker-Pfad -------------------------------------------------------------------------------------------------------------
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { CatalogWorker } from '../src/catalog/worker.mjs';

const pub = async () => [{ address: '93.184.216.34', family: 4 }];
const wres = (body, ct) => ({ status: 200, headers: new Headers({ 'content-type': ct }), arrayBuffer: async () => Buffer.from(body), text: async () => body });

function workerEnv(def) {
  const hits = []; const posted = []; let now = 10_000_000; let cur = def;
  const fetchImpl = async (u) => { const x = String(u); hits.push(x); const f = FX[x]; if (!f) return { status: 404, headers: new Headers(), arrayBuffer: async () => new ArrayBuffer(0), text: async () => '' }; return wres(f.body, f.headers['content-type']); };
  const w = new CatalogWorker({ api: async (p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [{ key: 'gmm-cat', version: 1, visibility: 'public', definition: cur }] } }; posted.push(b); return { status: 200, body: { result: {} } }; }, dir: mkdtempSync(join(tmpdir(), 'dlp-')), now: () => now, fetchOpts: { fetchImpl, resolve: pub } });
  return { w, hits, posted, tick: async (dt = 0) => { now += dt; await w.tick(); }, set: (d) => { cur = d; } };
}
const wdef = (lp, enrich = true) => ({ name: 'gmm', schemaVersion: 2, visibility: 'public', linkPolicy: lp, sources: [{ id: 'f', name: 'F', type: 'rss', url: 'https://feeds.gmm.example/f', enabled: true }], ...(enrich ? { enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules: [RULE] } } : {}) });

test('Worker: Referenzen der Anreicherung werden als Deep Links abgerufen und mit Metriken abgelegt (Regression P0)', async () => {
  const e = workerEnv(wdef({ ...POL, hosts: ['docs.gmm.example', 'news.gmm.example'], paths: [], maxLinks: 3 }));
  await e.tick();
  const docs = e.posted.filter((b) => b.op === 'document' && b.status === 'ok').map((b) => b.url);
  assert.ok(docs.includes('https://docs.gmm.example/docs/notes-1') && docs.includes('https://docs.gmm.example/docs/notes-2'), `Referenzdokumente abgelegt: ${docs.join(', ')}`);
  assert.ok(e.hits.includes('https://docs.gmm.example/docs/notes-1'), 'tatsächlich abgerufen (normalisierte Adresse ohne Tracking/Fragment)');
});

test('Worker: geänderte Link-Richtlinie macht gespeicherte Abrufergebnisse ungültig (Cache-Invalidierung), unveränderte nicht', async () => {
  const lp = { ...POL, hosts: ['docs.gmm.example', 'news.gmm.example'], paths: [], maxLinks: 3 };
  const e = workerEnv(wdef(lp)); await e.tick();
  const n0 = e.hits.filter((u) => u.includes('/docs/notes-')).length; assert.ok(n0 >= 2);
  await e.tick(4_000_000); assert.equal(e.hits.filter((u) => u.includes('/docs/notes-')).length, n0, 'gleiche Richtlinie: kein erneuter Abruf');
  e.set(wdef({ ...lp, maxBytes: 400000 })); await e.tick(4_000_000);
  assert.ok(e.hits.filter((u) => u.includes('/docs/notes-')).length > n0, 'geänderte Richtlinie: Dokumente werden neu abgerufen');
});
