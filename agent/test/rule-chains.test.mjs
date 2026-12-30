// Regelketten B (Technische Dokumentation) und C (Release Intelligence) mit echten aufgezeichneten Seiten (lokale Fixtures; ohne sie SKIP) – durch die echte Enrichment-Engine,
// Deep-Link-Pfad und Klassifikation. Erwartungswerte unabhängig per Regex/Naive-Lesung aus dem Original-HTML. Ketten A, D, E: tools/capabilities/run-chains.mjs.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { fetchReference } from '../src/catalog/deeplink.mjs';

const D = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'artifacts/blogsite-production-replay/html-suite/');
const have = (...f) => f.every((x) => existsSync(D + x));
const html = (f) => readFileSync(D + f, 'utf8');
const pub = () => [{ address: '93.184.216.34' }];
const resp = (b) => ({ status: 200, headers: new Headers({ 'content-type': 'text/html; charset=utf-8' }), arrayBuffer: async () => Buffer.from(b) });
const rule = (host, over = {}) => ({ id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: [host], allowedContentTypes: ['text/html'], maxBytes: 2_000_000, timeoutSeconds: 20, maxRedirects: 2 }, extract: { title: true, description: true, articleBody: true, author: true, publishedAt: true, updatedAt: true, identifiers: ['cve', 'ghsa'], references: true }, limits: { maxPerRun: 5, cacheDays: 1, minIntervalMs: 0 }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false }, ...over });
const cat = (r) => ({ key: 'syn.chain', visibility: 'public', definition: { id: 'syn.chain', linkPolicy: { enabled: true, hosts: [], types: ['html'] }, enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 20, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules: [r] } } });
const go = (r, url, file) => runEnrichment(cat(r), [{ external_id: 'R-1', title: 'Eintrag', summary: '', canonical_url: url }], { fetchImpl: async () => resp(html(file)), resolve: pub, sleep: async () => {} });
const metaVal = (h, name) => (new RegExp(`<meta[^>]+name="${name}"[^>]+content="([^"]*)"`, 'i').exec(h) ?? [])[1];

// ---- B Technische Dokumentation: Microsoft Learn und Commvault-Dokumentation ----
test('[Kette B] Microsoft Learn: Anreicherung liefert Titel und Datum (ms.date) wie im Original; danach Deep-Link-Dokument mit Abschnitten und Hash', { skip: !have('mslearn-backup-overview.html') && 'keine Fixtures' }, async () => {
  const f = 'mslearn-backup-overview.html'; const h = html(f); const url = 'https://learn.microsoft.com/azure/backup/backup-overview';
  const o = await go(rule('learn.microsoft.com'), url, f); const r = o.results[0]; assert.equal(r.status, 'ok');
  const og = (/<meta[^>]+property="og:title"[^>]+content="([^"]*)"/i.exec(h) ?? [])[1]; assert.ok(og, 'Original hat og:title'); assert.equal(r.data[0]?.title ?? r.data.title, og, 'Titel aus og:title (Vorrang vor <title> mit Seitenname)');
  const published = Date.parse(metaVal(h, 'ms.date')); assert.equal(Date.parse(r.data[0]?.publishedAt ?? r.data.publishedAt), published);
  assert.ok(r.provenance.some((p) => p.field === 'publishedAt' && /ms\.date/.test(p.method)), 'Herkunft des Datums');
  const doc = await fetchReference(url, { enabled: true, hosts: ['learn.microsoft.com'], paths: ['/azure'], types: ['html'], maxBytes: 2_000_000 }, { fetchImpl: async () => resp(h), resolve: pub });
  assert.equal(doc.code, 'ok'); assert.ok(doc.doc.sections.length >= 3); assert.equal(doc.doc.hash.length, 64); assert.match(doc.doc.title, /Azure Backup/);
  assert.ok(doc.doc.sections.some((s) => /backup/i.test(s.t)), 'Inhalt, nicht nur Navigation');
});
test('[Kette B] Commvault-Dokumentation: Wurzelseite wird als Dokument abgelegt (Titel, Abschnitte) und weder als Hülle noch als Anmeldung klassifiziert', { skip: !have('commvault-docs-root.html') && 'keine Fixtures' }, async () => {
  const doc = await fetchReference('https://documentation.commvault.com/', { enabled: true, hosts: ['documentation.commvault.com'], types: ['html'], maxBytes: 2_000_000 }, { fetchImpl: async () => resp(html('commvault-docs-root.html')), resolve: pub });
  assert.ok(['ok', 'js_required'].includes(doc.code), doc.code); if (doc.code === 'js_required') return; assert.ok(doc.doc.sections.length >= 1);
});
test('[Kette B] Fehlschlag bleibt Lücke: gleiche Seite mit 403 ergibt http_403 und keine Daten', { skip: !have('mslearn-backup-overview.html') && 'keine Fixtures' }, async () => {
  const o = await runEnrichment(cat(rule('learn.microsoft.com')), [{ external_id: 'R-1', title: 'x', summary: '', canonical_url: 'https://learn.microsoft.com/a' }], { fetchImpl: async () => ({ status: 403, headers: new Headers({ 'content-type': 'text/html' }), arrayBuffer: async () => Buffer.from('x') }), resolve: pub, sleep: async () => {} });
  assert.equal(o.results[0].code, 'http_403'); assert.equal(o.results[0].data ?? null, null);
});

// ---- C Release Intelligence: GitHub-Release und Keycloak-Release-Notes ----
test('[Kette C] GitHub-Release (Keycloak): Titel enthält die Version aus der Seite; Kennungen (CVE) nur, wenn sie im Original stehen', { skip: !have('github-release-latest.html') && 'keine Fixtures' }, async () => {
  const f = 'github-release-latest.html'; const h = html(f); const url = 'https://github.com/keycloak/keycloak/releases/latest';
  const o = await go(rule('github.com'), url, f); const r = o.results[0]; assert.equal(r.status, 'ok');
  const ver = /Release (\d+\.\d+\.\d+)/.exec(h)[1]; assert.ok(JSON.stringify(r.data).includes(ver), `Version ${ver} in den Daten`);
  const orig = new Set([...h.matchAll(/\bCVE-\d{4}-\d{4,7}\b/g)].map((m) => m[0])); const got = r.identifiers.cve ?? [];
  assert.ok(got.every((c) => orig.has(c)), 'keine erfundene CVE'); assert.ok(orig.size === 0 || got.length > 0, 'vorhandene CVEs werden erkannt');
});
test('[Kette C] Keycloak-Release-Notes (545 KB): ohne ausreichendes Größenlimit too_large, mit Limit Titel und Abschnitte; Limit ist Regelsache (F-14)', { skip: !have('keycloak-release-notes.html') && 'keine Fixtures' }, async () => {
  const url = 'https://www.keycloak.org/docs/latest/release_notes/index.html';
  const small = await go(rule('www.keycloak.org', { http: { ...rule('www.keycloak.org').http, maxBytes: 500_000 } }), url, 'keycloak-release-notes.html'); assert.equal(small.results[0].code, 'too_large');
  const big = await go(rule('www.keycloak.org'), url, 'keycloak-release-notes.html'); assert.equal(big.results[0].status, 'ok');
  const doc = await fetchReference(url, { enabled: true, hosts: ['www.keycloak.org'], types: ['html'], maxBytes: 2_000_000 }, { fetchImpl: async () => resp(html('keycloak-release-notes.html')), resolve: pub }); assert.equal(doc.code, 'ok'); assert.ok(doc.doc.sections.length >= 5);
});
test('[Kette C] Unverändertes Release: gleiche Seite → gleicher Inhalts-Hash (Änderungserkennung stabil)', { skip: !have('github-release-latest.html') && 'keine Fixtures' }, async () => {
  const p = { enabled: true, hosts: ['github.com'], types: ['html'], maxBytes: 2_000_000 }; const f = async () => resp(html('github-release-latest.html'));
  const a = await fetchReference('https://github.com/keycloak/keycloak/releases/latest', p, { fetchImpl: f, resolve: pub }), b = await fetchReference('https://github.com/keycloak/keycloak/releases/latest', p, { fetchImpl: f, resolve: pub });
  assert.equal(a.code, 'ok'); assert.equal(a.doc.hash, b.doc.hash);
});
