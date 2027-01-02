// ADR-CATALOG-030, AP6: Quality Gate. Prüft auch die Auswertung selbst mit synthetischen Fehlerfällen.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate, securityChecks, toFindings, PROFILE } from '../src/catalog/quality.mjs';

const NOW = Date.parse('2026-12-31T00:00:00Z');
const item = (n, d = 'Tue, 29 Dec 2026 10:00:00 GMT', extra = '') => `<item><title>Patch CVE-2099-000${n}${extra}</title><link>https://news.example/a${n}</link><guid>g${n}</guid>${d ? `<pubDate>${d}</pubDate>` : ''}</item>`;
const feed = (...items) => ({ headers: { 'content-type': 'application/rss+xml' }, body: `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${items.join('')}</channel></rss>` });
const PAGE = (c) => ({ headers: { 'content-type': 'text/html' }, body: `<html><head><title>M ${c}</title></head><body><main>${c}</main></body></html>` });
const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: ['news.example'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 }, limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, articleBody: true, references: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const mk = (sources, rules = [RULE]) => ({ key: 'tst-q', visibility: 'public', definition: { schemaVersion: 2, id: 'tst-q', visibility: 'public', sources, enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules } } });
const S = (id, url = `https://feeds.example/${id}`) => ({ id, type: 'rss', url, enabled: true, rules: {} });
const FX = (extra = {}) => ({ 'https://news.example/a1': PAGE('CVE-2099-0001'), 'https://news.example/a2': PAGE('CVE-2099-0002'), ...extra });
const run = async (cat, fx, o = {}) => { const d = await runDryRun(cat, { fixtures: fx, ...o }); return { d, q: evaluate(d, cat.definition, o.profile, { now: NOW }) }; };
const chk = (q, id, scope) => [...q.sources.flatMap((s) => s.checks), ...q.rules.flatMap((r) => r.checks), ...q.component.checks].find((c) => c.id === id && (!scope || c.scope === scope));

test('guter Fall: Berichte je Quelle, Regel und Komponente; Stichproben als Beleg; Kosten unbekannt statt 0', async () => {
  const { q } = await run(mk([S('f')]), FX({ 'https://feeds.example/f': feed(item(1), item(2)) }));
  assert.equal(q.sources[0].verdict, 'pass'); assert.equal(q.rules[0].verdict, 'pass');
  assert.equal(chk(q, 'url_coverage', 'f').value, 1); assert.ok(chk(q, 'freshness_days', 'f').evidence[0].url);
  assert.equal(q.cost.estimated, null); assert.notEqual(q.cost.estimated, 0);
  assert.ok(q.unknown.includes('component:mcp_availability'), 'MCP wurde nicht ausgeführt: unknown, nicht pass');
  assert.equal(q.verdict, 'unknown', 'nicht prüfbare Punkte verhindern ein glattes pass');
  assert.deepEqual(q.blocking, []);
});

test('Selbsttest: ein kritischer Befund wird nie durch viele gute Werte ausgeglichen', async () => {
  const cat = mk([S('f')]); cat.definition.sources[0].apiKey = 'geheim';
  const { q } = await run(cat, FX({ 'https://feeds.example/f': feed(item(1), item(2)) }));
  assert.equal(q.verdict, 'fail'); assert.ok(q.blocking.includes('security:no_credentials_in_config'));
  assert.ok(q.sources[0].verdict === 'pass', 'Quelle selbst ist gut – trotzdem fail insgesamt');
});

test('Selbsttest: unerreichbare Quelle, fehlende Daten, Dubletten, fehlende URLs werden erkannt', async () => {
  const down = await run(mk([S('f')]), {});
  assert.equal(chk(down.q, 'reachable', 'f').verdict, 'unknown', 'fehlender Fixture ist kein Netzwerkfehler'); assert.equal(chk(down.q, 'reachable', 'f').cause, 'fixture_missing'); assert.notEqual(down.q.verdict, 'pass'); assert.equal(chk(down.q, 'records', 'f').verdict, 'unknown');
  const old = await run(mk([S('f')], []), { 'https://feeds.example/f': feed(item(1, 'Mon, 01 Jan 2024 10:00:00 GMT')) });
  assert.equal(chk(old.q, 'freshness_days', 'f').verdict, 'fail');
  const nodate = await run(mk([S('f')], []), { 'https://feeds.example/f': feed(item(1, ''), item(2, '')) });
  assert.equal(chk(nodate.q, 'date_coverage', 'f').verdict, 'fail'); assert.equal(chk(nodate.q, 'freshness_days', 'f').verdict, 'unknown', 'ohne Datum bleibt Aktualität unbekannt');
  const dups = await run(mk([S('f')], []), { 'https://feeds.example/f': feed(item(1), item(1), item(1), item(2)) });
  assert.equal(chk(dups.q, 'duplicate_rate', 'f').verdict, 'fail');
});

test('Selbsttest: Regelfehler (fehlende Seiten) und Budgetüberschreitung', async () => {
  const miss = await run(mk([S('f')]), { 'https://feeds.example/f': feed(item(1), item(2)) });
  assert.equal(chk(miss.q, 'failed_rate', 'art').verdict, 'fail'); assert.ok(chk(miss.q, 'failed_rate', 'art').evidence.length);
  assert.equal(miss.q.verdict, 'fail');
  const tight = await run(mk([S('f')]), FX({ 'https://feeds.example/f': feed(item(1), item(2)) }), { profile: { component: { maxRequests: 1 } } });
  assert.equal(chk(tight.q, 'requests_within_budget').verdict, 'pass', 'Fixture-Zugriffe sind keine externen Requests');
  assert.ok(tight.d.usage.fixtureHits > 1 && tight.d.usage.externalRequests === 0);
  const live = evaluate({ ...tight.d, usage: { ...tight.d.usage, externalRequests: 5 } }, mk([S('f')]).definition, { component: { maxRequests: 1 } }, { now: NOW });
  assert.equal(chk(live, 'requests_within_budget').verdict, 'fail');
});

test('Konfigurierbar: strengeres Profil ändert das Urteil, Standardprofil bleibt unverändert', async () => {
  const fx = FX({ 'https://feeds.example/f': feed(item(1, 'Mon, 01 Dec 2026 10:00:00 GMT'), item(2, 'Mon, 01 Dec 2026 10:00:00 GMT')) });
  assert.notEqual(chk((await run(mk([S('f')]), fx)).q, 'freshness_days', 'f').verdict, 'fail');
  assert.equal(chk((await run(mk([S('f')]), fx, { profile: { freshness: { maxAgeDays: 5 } } })).q, 'freshness_days', 'f').verdict, 'fail');
  assert.equal(PROFILE.freshness.maxAgeDays, 30);
});

test('Konsistenz zwischen Quellen: gleiche eigene Kennung mit stark abweichendem Datum; bloße Erwähnungen zählen nicht', async () => {
  const js = (d) => ({ headers: { 'content-type': 'application/json' }, body: JSON.stringify([{ id: 'CVE-2099-0001', title: 'Eintrag', url: 'https://news.example/a1', published: d }]) });
  const J = (id) => ({ id, type: 'json', url: `https://feeds.example/${id}`, enabled: true, rules: { map: { external_id: 'id', title: 'title', canonical_url: 'url', published_at: 'published' } } });
  const bad = await run(mk([J('a'), J('b')], []), { 'https://feeds.example/a': js('2026-12-01T10:00:00Z'), 'https://feeds.example/b': js('2026-12-15T10:00:00Z') });
  const c = chk(bad.q, 'source_consistency'); assert.equal(c.verdict, 'fail'); assert.equal(c.evidence[0].identifier, 'CVE-2099-0001');
  const same = await run(mk([J('a'), J('b')], []), { 'https://feeds.example/a': js('2026-12-01T10:00:00Z'), 'https://feeds.example/b': js('2026-12-01T20:00:00Z') });
  assert.equal(chk(same.q, 'source_consistency').verdict, 'pass');
  const mention = await run(mk([S('a'), S('b')], []), { 'https://feeds.example/a': feed(item(1, 'Mon, 01 Dec 2026 10:00:00 GMT')), 'https://feeds.example/b': feed(item(1, 'Mon, 15 Dec 2026 10:00:00 GMT')) });
  assert.equal(chk(mention.q, 'source_consistency').verdict, 'not_applicable', 'Titel-Erwähnungen sind keine vergleichbaren Datensätze: nichts zu vergleichen'); assert.match(chk(mention.q, 'source_consistency').why, /nichts zu vergleichen/);
});

test('Sicherheitsprüfung: private Hosts, IPs, Platzhalter, http, Zugangsdaten in der Adresse', () => {
  const bad = securityChecks({ sources: [{ id: 'a', url: 'http://example.org/x' }, { id: 'b', url: 'https://10.0.0.5/x' }, { id: 'c', url: 'https://u:p@example.org/' }, { id: 'd', url: 'https://intranet.corp/' }], enrichment: { rules: [{ id: 'r', http: { allowedHosts: ['*.example.org'] } }] } });
  const c = bad.find((x) => x.id === 'only_public_https_hosts'); assert.equal(c.verdict, 'fail'); assert.equal(c.value, 5);
  assert.equal(securityChecks({ sources: [{ id: 'a', url: 'https://example.org/f' }] }).every((x) => x.verdict === 'pass'), true);
  assert.equal(securityChecks({ publish: true }).find((x) => x.id === 'no_automatic_publication').verdict, 'fail');
});

test('toFindings: schlechteste zuerst; critical nur bei tatsächlichem Fehler', async () => {
  const { q } = await run(mk([S('f')]), {});
  const f = toFindings(q); assert.equal(f[0].verdict, 'fail'); assert.ok(f.every((x) => !x.critical || x.verdict === 'fail'));
  const g = await run(mk([S('f')]), FX({ 'https://feeds.example/f': feed(item(1), item(2)) }));
  assert.ok(toFindings(g.q).every((x) => !x.critical), 'gute Prüfungen tragen kein critical-Flag');
});


test('Security Radar: Deferred durch Abrufbudget sind kein Fetch-Fehler, bleiben aber sichtbar', async () => {
  const rule = { ...RULE, limits: { ...RULE.limits, maxPerRun: 1 } };
  const cat = mk([S('f')], [rule]);
  const { d, q } = await run(cat, FX({ 'https://feeds.example/f': feed(item(1), item(2)) }));
  assert.equal(d.rules.art.ok, 1);
  assert.equal(d.rules.art.failed, 0);
  assert.equal(d.rules.art.deferred, 1);
  assert.equal(chk(q, 'failed_rate', 'art').value, 0);
  assert.match(chk(q, 'failed_rate', 'art').why, /aufgeschoben: 1/);
  const none = evaluate({ ...d, rules: { art: { ok: 0, failed: 0, deferred: 2, skipped: 0, codes: { limit: 2 } } } }, cat.definition, undefined, { now: NOW });
  assert.equal(chk(none, 'failed_rate', 'art').verdict, 'unknown', 'kein tatsächlicher Versuch ist kein PASS');
  const error = evaluate({ ...d, rules: { art: { ok: 1, failed: 1, deferred: 8, skipped: 1, codes: { ok: 1, http_500: 1, limit: 8, no_input: 1 }, statusCodes: { ok: { ok: 1 }, failed: { http_500: 1 }, deferred: { limit: 8 }, skipped: { no_input: 1 } } } } }, cat.definition, undefined, { now: NOW });
  assert.equal(chk(error, 'failed_rate', 'art').value, 0.5);
  assert.equal(chk(error, 'failed_rate', 'art').verdict, 'fail');
  assert.match(chk(error, 'failed_rate', 'art').why, /ohne Eingangsdaten: 1/);
});

test('CERT-EU RFC822: CET/CEST sind explizite UTC-Abweichungen', async () => {
  const fx = { 'https://feeds.example/f': feed(item(1, 'Mon, 21 Dec 2026 16:48:57 CET'), item(2, 'Fri, 21 Aug 2026 16:48:57 CEST')) };
  const { d, q } = await run(mk([S('f')], []), fx);
  assert.equal(chk(q, 'date_coverage', 'f').value, 1);
  assert.equal(d.recordsOut[0].published, '2026-12-21T15:48:57.000Z');
  assert.equal(d.recordsOut[1].published, '2026-08-21T14:48:57.000Z');
});
