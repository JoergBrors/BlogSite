// GMM-Regressionskorrektur (DEV): verlustfreie Abschnitte, Klassen-/Saisonpriorisierung, PDF-Kette, Klassifikation, dokumentbezogene Gates. Synthetische Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { selectLinks, policyCheck, linkPolicyHash, classifyDoc, extractHtmlLinks, fetchReference } from '../src/catalog/deeplink.mjs';
import { chunkText, packSections, htmlToDoc } from '../src/catalog/extract.mjs';
import { docChecks } from '../src/catalog/quality.mjs';
import { extractFacts } from '../src/catalog/facts-engine.mjs';

const ROOT = new URL('../../', import.meta.url); const real = JSON.parse(readFileSync(new URL('catalogs/examples/german-moto-masters-600.v2.catalog.json', ROOT), 'utf8'));
const fxb = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url)); const fx = (n) => fxb(n).toString('utf8');
const H = 'https://www.german-moto-masters.de'; const LP = real.linkPolicy;
const pub = async () => [{ address: '93.184.216.34', family: 4 }];
const reply = (body, ct) => { const b = Buffer.isBuffer(body) ? body : Buffer.from(body); return { status: 200, headers: new Headers({ 'content-type': ct }), arrayBuffer: async () => b.buffer.slice(b.byteOffset, b.byteOffset + b.length), text: async () => b.toString('utf8') }; };

test('G01 P0: langer Abschnitt wird an Satzgrenzen geteilt, nichts geht verloren, nie mitten im Satz; Kürzung nur ausdrücklich', () => {
  const sent = 'Der Lauf wurde in der letzten Runde entschieden. '; const text = sent.repeat(200).trim(); // ≈ 9800 Zeichen
  const parts = chunkText(text, 3500); assert.ok(parts.length >= 3); assert.ok(parts.every((p) => p.length <= 3500 && p.endsWith('entschieden.')));
  assert.equal(parts.join(' ').replace(/\s+/g, ' '), text, 'verlustfrei');
  const p = packSections([{ h: 'Bericht', t: text }]); assert.equal(p.truncation.truncated, false); assert.equal(p.truncation.originalChars, text.length); assert.equal(p.truncation.storedChars, p.sections.reduce((n, s) => n + s.t.length, 0)); assert.match(p.sections[1].h, /^Bericht \(Teil 2\/\d\)$/);
  const big = packSections(Array.from({ length: 250 }, (_, i) => ({ h: `K${i}`, t: 'Text. '.repeat(10) })), { maxSections: 200 }); assert.deepEqual([big.truncation.truncated, big.truncation.droppedSections, big.sections.length], [true, 50, 200]);
  const doc = htmlToDoc(`<main><h1>R</h1><p>${text}</p></main>`); assert.equal(doc.truncation.truncated, false); assert.ok(doc.sections.length >= 3);
});

test('G02 Klassen-/Dokumenttyp-Priorisierung: andere Rennklassen zählen nicht auf das Budget, 600er und PDF zuerst', () => {
  const links = [{ url: `${H}/rennbericht-125ccm-lauf-1-2026/`, text: 'Rennbericht 125ccm' }, { url: `${H}/rennbericht-600ccm-lauf-1-2026/`, text: 'Rennbericht 600ccm Lauf 1' }, { url: `${H}/rennbericht-600ccm-lauf-2-2026/`, text: 'Lauf 2' },
    { url: `${H}/rennbericht-300ccm-lauf-1-2026/`, text: '300ccm' }, { url: `${H}/rennbericht-lauf-3/`, text: 'Lauf 3 1000ccm Bericht' }, { url: `${H}/rennbericht-600ccm-ergebnis-2026.pdf`, text: 'Ergebnisliste' }, { url: `${H}/impressum/`, text: 'Impressum' }];
  const r = selectLinks({ ...LP, maxLinks: 3 }, links);
  assert.deepEqual(r.eligible, [`${H}/rennbericht-600ccm-ergebnis-2026.pdf`, `${H}/rennbericht-600ccm-lauf-1-2026/`, `${H}/rennbericht-600ccm-lauf-2-2026/`]);
  assert.equal(r.skipped.excluded_pattern, 3, '125/300/1000ccm (Pfad oder Linktext) ausgeschlossen'); assert.equal(r.skipped.limit ?? 0, 0, 'ausgeschlossene Klassen verbrauchen das Limit nicht'); assert.equal(r.skipped.path_not_allowed, 1);
  assert.equal(policyCheck(LP, `${H}/rennbericht-125ccm-lauf-1/`), 'excluded_pattern');
});

test('G03 Richtlinien-Hash: neue Felder ändern ihn, alte Richtlinien bleiben gleich', () => {
  const old = { enabled: true, hosts: ['a.example'], paths: ['/'], types: ['html'], maxLinks: 2, maxBytes: 500000 };
  assert.equal(linkPolicyHash(old), linkPolicyHash({ ...old })); assert.notEqual(linkPolicyHash(old), linkPolicyHash({ ...old, excludePatterns: ['125ccm'] })); assert.notEqual(linkPolicyHash(LP), linkPolicyHash({ ...LP, prefer: [] }));
  assert.notEqual(linkPolicyHash(LP), linkPolicyHash({ ...LP, classify: { ...LP.classify, season: false } }));
});

test('G04 Klassifikation: Typ, Klasse, Saison aus Pfad/Titel; Unbekanntes bleibt leer', () => {
  assert.deepEqual(classifyDoc(LP, `${H}/rennbericht-600ccm-lauf-1-2026/`, 'Bericht'), { docType: 'report', docClass: '600', season: 2026 });
  assert.deepEqual(classifyDoc(LP, `${H}/ergebnisse_600ccm/`, 'Ergebnisse Saison 2025'), { docType: 'results', docClass: '600', season: 2025 });
  assert.deepEqual(classifyDoc(LP, `${H}/allgemeines/`, ''), {}); assert.deepEqual(classifyDoc({ enabled: true }, `${H}/x`, ''), {}); assert.equal(classifyDoc(LP, `${H}/a/123456/`, '').season, undefined);
});

test('G05 PDF-Kette: Link auf der Seite → zulässig → Abruf application/pdf → Abschnitte → Fakten race_result; gescannt/falscher Typ nicht', async () => {
  const page = `<html><body><main><a href="/wp-content/uploads/2026/05/lauf-01.pdf">Ergebnisliste 600ccm</a><a href="https://evil.example/x.pdf">fremd</a></main></body></html>`;
  const links = extractHtmlLinks(page, `${H}/ergebnisse_600ccm/`); const sel = selectLinks({ ...LP, maxLinks: 5 }, links, { base: `${H}/ergebnisse_600ccm/` });
  assert.deepEqual(sel.eligible, [`${H}/wp-content/uploads/2026/05/lauf-01.pdf`]); assert.equal(sel.skipped.host_not_allowed, 1);
  const mk = (buf, ct = 'application/pdf') => ({ fetchImpl: async () => reply(buf, ct), resolve: pub });
  const ok = await fetchReference(sel.eligible[0], LP, mk(fxb('text.pdf'))); assert.equal(ok.code, 'ok'); assert.equal(ok.doc.type, 'pdf'); assert.equal(ok.doc.extraction, 'ok'); assert.ok(ok.doc.bytes > 0);
  const fxr = extractFacts(real, { url: sel.eligible[0], source: 'gmm-news', pdf: ok.rawPdf }); assert.equal(fxr.facts.length, 2); assert.equal(fxr.facts[0].normalized.time_ms, 1721001);
  assert.equal((await fetchReference(sel.eligible[0], LP, mk(fxb('scanned.pdf')))).code, 'not_extractable'); assert.equal((await fetchReference(sel.eligible[0], { ...LP, types: ['html'] }, mk(fxb('text.pdf')))).code, 'type_not_allowed');
});

test('G06 Tabellen am echten Catalog: 36 Meisterschafts- und 10 Rookie-Fakten (Kopfzeilen-Selektor), Gasttabelle und defekte Zeile nicht vermischt', () => {
  const s = extractFacts(real, { url: `${H}/ergebnisse_600ccm/`, source: 'gmm-results', html: fx('standings-2026.html') }); assert.equal(s.byType.championship_standing, 36); assert.equal(s.rejected.length, 1);
  const r = extractFacts(real, { url: `${H}/rookie-of-the-year-600ccm/`, source: 'gmm-results', html: fx('rookie-2026.html') }); assert.equal(r.byType.rookie_standing, 10);
  assert.equal(extractFacts(real, { url: `${H}/rennbericht-600ccm-lauf-1-2026/`, source: 'gmm-news', html: fx('race-01.html') }).facts.length, 0, 'keine Fakten von Seiten ohne passendes Schema');
});

test('G07 Dokument-Gates: gekürzt/unklassifiziert/ohne Elterndatensatz/abgewertet ⇒ fail; sauber ⇒ pass; ohne Lauf ⇒ unknown, ohne Richtlinie ⇒ n/a', () => {
  const dl = (docs) => ({ status: 'ok', out: { documents: docs } }); const good = { code: 'ok', url: `${H}/rennbericht-600ccm-lauf-1-2026/`, truncated: false, docType: 'report', docClass: '600', season: 2026, parent: true };
  const v = (d, id) => docChecks(real, d).find((c) => c.id === id).verdict;
  for (const id of ['documents_not_truncated', 'documents_classified', 'documents_parent_linked', 'documents_in_scope']) assert.equal(v(dl([good]), id), id === 'documents_in_scope' ? 'pass' : 'pass', id);
  assert.equal(v(dl([{ ...good, truncated: true }]), 'documents_not_truncated'), 'fail'); assert.equal(v(dl([{ ...good, docClass: undefined }]), 'documents_classified'), 'fail'); assert.equal(v(dl([{ ...good, parent: false }]), 'documents_parent_linked'), 'fail');
  assert.equal(v(dl([{ ...good, url: `${H}/rennbericht-125ccm-x/` }]), 'documents_in_scope'), 'fail');
  assert.equal(v(null, 'documents_not_truncated'), 'unknown'); assert.equal(docChecks({ linkPolicy: { enabled: false } }, null)[0].verdict, 'not_applicable');
});

test('G08 Reenrichment-Auslöser: geänderte Klassen-Ausschlüsse/Priorität ⇒ stale_config nur für linkPolicy; neue Adapterversion ⇒ stale_adapter; Regelhash bleibt stabil', async () => {
  const { currentParts, changedParts, staleReason } = await import('../src/catalog/enrich/lifecycle.mjs');
  const rule = { id: 'gmm-news-detail', type: 'article_url', http: { allowedHosts: ['www.german-moto-masters.de'] } }; const v1 = (t) => (t === 'article_url' ? '1' : null);
  const a = currentParts(rule, real, v1); const row = { configHash: a.rule, evalHash: a.eval, parts: JSON.stringify({ rule: a.rule, linkPolicy: a.linkPolicy, factSchema: a.factSchema, adapter: a.adapter }), evaluatedMs: Date.now(), attemptMs: Date.now(), status: 'ok' };
  assert.equal(staleReason(row, a), null);
  const b = currentParts(rule, { ...real, linkPolicy: { ...real.linkPolicy, excludePatterns: [...real.linkPolicy.excludePatterns, '750ccm'] } }, v1);
  assert.equal(staleReason(row, b), 'stale_config'); assert.deepEqual(changedParts(row, b), ['linkPolicy']); assert.equal(b.rule, a.rule, 'Regelhash unverändert');
  const c = currentParts(rule, real, (t) => (t === 'article_url' ? '2' : null)); assert.equal(staleReason(row, c), 'stale_adapter'); assert.deepEqual(changedParts(row, c), ['adapter']);
});
