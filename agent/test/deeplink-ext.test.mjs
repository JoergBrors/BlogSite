// Deep-Link-Erweiterungen (ADR-CATALOG-031, M3): exakte Pfade, Ausschlüsse, relative Adressen/<base>, Relevanz, PDF, Budgets/Tiefe. GMM-Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { normalizeLink, policyCheck, selectLinks, linkPolicyHash, extractHtmlLinks, fetchReference } from '../src/catalog/deeplink.mjs';
import { CatalogWorker } from '../src/catalog/worker.mjs';

const fxb = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url)); const fx = (n) => fxb(n).toString('utf8');
const HOST = 'www.gmm.example'; const POL = { enabled: true, hosts: [HOST], paths: [], types: ['html', 'pdf'], maxLinks: 5, maxBytes: 500000 };
const pub = async () => [{ address: '93.184.216.34', family: 4 }];
const reply = (status, body, ct) => { const b = Buffer.isBuffer(body) ? body : Buffer.from(body); return { status, headers: new Headers({ 'content-type': ct }), arrayBuffer: async () => b.buffer.slice(b.byteOffset, b.byteOffset + b.length), text: async () => b.toString('utf8') }; };

test('D01 relative Adressen: <base href> gilt, Tracking/Fragment entfallen, Inhalt vor Seitenrahmen, PDF bevorzugt', () => {
  const l = extractHtmlLinks(fx('results-2026.html'), `https://${HOST}/seite`); const urls = l.map((x) => x.url);
  assert.ok(urls.includes(`https://${HOST}/ergebnisse/2026/lauf-01`), 'utm/#top entfernt, gegen <base> aufgelöst'); assert.ok(urls.includes(`https://${HOST}/ergebnisse/2026/lauf-01.pdf`));
  assert.equal(urls.length, new Set(urls).size, 'keine Duplikate'); assert.equal(l[0].score, 4, 'PDF-Link mit Text zuerst');
  const firstChrome = l.findIndex((x) => x.region === 'chrome'); assert.ok(firstChrome > 20 && l.slice(firstChrome).every((x) => x.region === 'chrome'), 'Navigation/Fußbereich zuletzt');
  assert.equal(normalizeLink('/a/b?x=1', 'https://h.example/q/'), 'https://h.example/a/b?x=1'); assert.equal(normalizeLink('/a/b'), null, 'ohne Basis bleibt relativ ungültig');
});
test('D02 exakte Pfade und Ausschlüsse: Ausschluss gewinnt, Schrägstrich am Ende egal, alte Richtlinien unverändert', () => {
  const p = { ...POL, exactPaths: ['/ergebnisse/2026'], exclude: ['/ergebnisse/2026/intern'] };
  assert.equal(policyCheck(p, `https://${HOST}/ergebnisse/2026/`), null); assert.equal(policyCheck(p, `https://${HOST}/ergebnisse/2026/lauf-01`), 'path_not_allowed', 'exakt, kein Präfix');
  assert.equal(policyCheck({ ...p, paths: ['/ergebnisse/'] }, `https://${HOST}/ergebnisse/2026/intern/x`), 'excluded'); assert.equal(policyCheck({ ...p, paths: ['/ergebnisse/'] }, `https://${HOST}/ergebnisse/2026/lauf-01`), null);
  assert.equal(policyCheck(POL, `https://${HOST}/egal`), null, 'leere Listen: alle Pfade wie bisher');
});
test('D03 Richtlinien-Hash: neue Felder ändern ihn, ohne sie bleibt er wie zuvor (keine Invalidierung alter Richtlinien)', () => {
  const old = { enabled: true, hosts: ['a.example'], paths: ['/x'], types: ['html'], maxLinks: 2, maxBytes: 500000 }; assert.equal(linkPolicyHash(old).length, 12);
  const h = linkPolicyHash(old); for (const e of [{ exactPaths: ['/y'] }, { exclude: ['/z'] }, { maxDepth: 2 }, { maxRequests: 5 }, { maxTotalBytes: 100000 }, { maxRunSeconds: 30 }]) assert.notEqual(linkPolicyHash({ ...old, ...e }), h, Object.keys(e)[0]);
  assert.equal(linkPolicyHash({ ...old, exclude: [], exactPaths: [] }), h, 'leere Listen = nicht gesetzt');
});
test('D04 selectLinks: Basis und Relevanz (Reihenfolge), Budget-Grenze maxLinks nach Filterung', () => {
  const cands = extractHtmlLinks(fx('results-2026.html'), `https://${HOST}/x`); const r = selectLinks({ ...POL, maxLinks: 3 }, cands);
  assert.equal(r.eligible.length, 3); assert.ok(r.eligible.every((u) => u.endsWith('.pdf')), 'PDF-Treffer zuerst'); assert.equal(r.skipped.limit, cands.length - 3 - (r.skipped.host_not_allowed ?? 0));
  assert.deepEqual(selectLinks(POL, ['/a'], { base: `https://${HOST}/q/` }).eligible, [`https://${HOST}/a`]);
});
test('D05 PDF über fetchReference: Text-PDF ok (Seiten als Abschnitte), nicht erlaubt ⇒ type_not_allowed, gescannt ⇒ not_extractable, zu groß ⇒ too_large', async () => {
  const mk = (buf) => ({ fetchImpl: async () => reply(200, buf, 'application/pdf'), resolve: pub });
  const ok = await fetchReference(`https://${HOST}/ergebnisse/2026/lauf-01.pdf`, POL, mk(fxb('text.pdf'))); assert.equal(ok.code, 'ok'); assert.equal(ok.doc.type, 'pdf'); assert.equal(ok.doc.title, 'Ergebnisliste Lauf 1'); assert.match(ok.doc.sections[0].t, /Alex Adler/); assert.equal(ok.doc.hash.length, 64);
  assert.equal((await fetchReference(`https://${HOST}/a.pdf`, { ...POL, types: ['html'] }, mk(fxb('text.pdf')))).code, 'type_not_allowed');
  assert.equal((await fetchReference(`https://${HOST}/a.pdf`, POL, mk(fxb('scanned.pdf')))).code, 'not_extractable');
  assert.equal((await fetchReference(`https://${HOST}/a.pdf`, { ...POL, maxBytes: 300 }, mk(fxb('text.pdf')))).code, 'too_large');
  assert.equal((await fetchReference(`https://${HOST}/a.pdf`, POL, mk(Buffer.from('<html>kein pdf</html>')))).code, 'format');
});
test('D06 HTML-Seite liefert ihre zulässigen Folge-Links (für Tiefe 2) mit', async () => {
  const r = await fetchReference(`https://${HOST}/ergebnisse/2026`, POL, { fetchImpl: async () => reply(200, fx('results-2026.html'), 'text/html'), resolve: pub }); assert.equal(r.code, 'ok'); assert.ok(r.links.length >= 20); assert.ok(r.bytes > 0);
});

// ---- Worker: Budgets und Tiefe ----
const FEED = `<?xml version="1.0"?><rss version="2.0"><channel><title>GMM</title><item><title>Ergebnisse 2026</title><link>https://${HOST}/ergebnisse/2026</link><guid>g1</guid></item></channel></rss>`;
function world(policy) {
  const dir = mkdtempSync(join(tmpdir(), 'dl-')); const docs = []; const hits = []; let t = 10_000_000;
  const cat = { key: 'tst-dl', version: 1, visibility: 'public', definition: { schemaVersion: 2, linkPolicy: policy, sources: [{ id: 'a', type: 'rss', url: 'https://feed.example/a', enabled: true }] } };
  const fetchImpl = async (u) => { hits.push(u); if (u === 'https://feed.example/a') return reply(200, FEED, 'text/xml'); if (u.endsWith('/ergebnisse/2026')) return reply(200, fx('results-2026.html'), 'text/html'); if (u.endsWith('.pdf')) return reply(200, fxb('text.pdf'), 'application/pdf'); return reply(200, fx('race-01.html'), 'text/html'); };
  const api = async (_p, b) => { if (b.op === 'list') return { status: 200, body: { catalogs: [cat] } }; if (b.op === 'document') docs.push(b); return { status: 200, body: { result: {} } }; };
  const w = new CatalogWorker({ api, dir, now: () => t, fetchOpts: { fetchImpl, resolve: pub } });
  return { w, docs, hits, dir, clean: () => rmSync(dir, { recursive: true, force: true }) };
}
test('D07 Tiefe 2 + maxRequests: Übersichtsseite, dann nur zulässige Folge-Links, hart begrenzt; Ausschluss wirkt', async () => {
  const x = world({ enabled: true, hosts: [HOST], paths: ['/ergebnisse/'], exclude: ['/ergebnisse/2026/lauf-03'], types: ['html', 'pdf'], maxLinks: 5, maxBytes: 500000, maxDepth: 2, maxRequests: 6 }); try {
    await x.w.tick(); const fetched = x.hits.filter((u) => u.includes(HOST)); assert.equal(fetched.length, 6, 'Budget maxRequests'); assert.equal(fetched[0], `https://${HOST}/ergebnisse/2026`);
    assert.ok(!fetched.some((u) => u.includes('lauf-03')), 'ausgeschlossen'); assert.ok(fetched.some((u) => u.endsWith('.pdf')), 'PDF wurde abgerufen'); assert.ok(x.docs.some((d) => d.type === 'pdf' && d.status === 'ok'), 'PDF-Dokument an den Server übergeben');
    assert.ok(!fetched.some((u) => u.includes('unrelated') || u.includes('datenschutz')), 'Pfadfilter');
  } finally { x.clean(); }
});
test('D08 Tiefe 1 (Standard): keine Folge-Links; maxTotalBytes stoppt weitere Abrufe', async () => {
  const a = world({ enabled: true, hosts: [HOST], paths: ['/ergebnisse/'], types: ['html', 'pdf'], maxLinks: 5, maxBytes: 500000 }); try { await a.w.tick(); assert.equal(a.hits.filter((u) => u.includes(HOST)).length, 1, 'nur die Übersichtsseite'); } finally { a.clean(); }
  const b = world({ enabled: true, hosts: [HOST], paths: ['/ergebnisse/'], types: ['html', 'pdf'], maxLinks: 5, maxBytes: 500000, maxDepth: 2, maxTotalBytes: 2500 }); try { await b.w.tick(); const n = b.hits.filter((u) => u.includes(HOST)).length; assert.ok(n >= 2 && n <= 3, `Byte-Budget begrenzt (${n})`); } finally { b.clean(); }
});
