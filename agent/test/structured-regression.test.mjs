// Structured Data Regression P0/P1 (DEV): positionsbasierte Spalten, Mehrspalten-Join, Transformationen, Feldfehler, Medienausschluss, Klassifizierung, Runtime-/Lifecycle-Nachweis. Synthetische Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { extractFacts } from '../src/catalog/facts-engine.mjs';
import { extractTable, applyTransform } from '../src/catalog/adapters/html-table.mjs';
import { policyCheck, selectLinks, classifyDoc } from '../src/catalog/deeplink.mjs';
import { runtimeChecks, expectationChecks } from '../src/catalog/quality.mjs';

const real = JSON.parse(readFileSync(new URL('../../catalogs/examples/german-moto-masters-600.v2.catalog.json', import.meta.url), 'utf8'));
const fx = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url), 'utf8'); const H = 'https://www.german-moto-masters.de';
const facts = (path, file) => extractFacts(real, { url: H + path, source: 'gmm-results', html: fx(file) });

for (const layout of ['standings-2026', 'standings-2026-live']) {
  test(`S01 Meisterschaft (${layout}): 36 gültige Fakten, vollständige Namen, Klasse/Saison eindeutig, Gast- und Rookie-Wertung nicht vermischt`, () => {
    const r = facts('/ergebnisse_600ccm/', `${layout}.html`); assert.equal(r.byType.championship_standing, 36); assert.equal(Object.keys(r.byType).length, 1);
    assert.deepEqual(r.facts[0].normalized, { season: 2026, class: '600', rank: 1, first_name: 'Alex', last_name: 'Adler', number: 144, bike: 'Triumph Street Triple 765 RS', points: 250.5, rider: 'Alex Adler' });
    assert.ok(r.facts.every((f) => f.normalized.class === '600' && f.normalized.season === 2026 && !/Gast/.test(f.normalized.rider)));
    assert.equal(r.rejected.length, 1, 'nur die defekte Zeile');
  });
}
for (const layout of ['rookie-2026', 'rookie-2026-live']) {
  test(`S02 Rookie (${layout}): 10 gültige Fakten`, () => { const r = facts('/rookie-of-the-year-600ccm/', `${layout}.html`); assert.equal(r.byType.rookie_standing, 10); assert.equal(r.rejected.length, 0); assert.equal(r.facts[0].normalized.rider, 'Udo Ulmer'); });
}
test('S03 Rookie-Schema liest die Meisterschaftsseite nie (urlMatch), und umgekehrt', () => {
  assert.equal(facts('/rookie-of-the-year-600ccm/', 'standings-2026.html').byType.championship_standing, undefined);
  assert.equal(facts('/ergebnisse_600ccm/', 'rookie-2026.html').byType.rookie_standing, undefined);
});
test('S04 verworfene Zeile liefert Feldname, Fehlercode, erwarteten Typ und begrenzten Beispielwert', () => {
  const f = facts('/ergebnisse_600ccm/', 'standings-2026-live.html').rejected[0].fields;
  assert.deepEqual(f.map((x) => [x.field, x.code, x.expected, x.sample]), [['number', 'not_a_number', 'ganze Zahl', 'x'], ['points', 'not_a_number', 'Dezimalzahl', 'n/a']]);
  assert.ok(f.every((x) => x.sample === null || x.sample.length <= 40));
});
test('S05 Kopf mit leerer/„#“-Zelle: Namensmapping trifft nie die leere Zelle, Position schon; Join mit Trenner', () => {
  const html = '<table><tr><th>Platz</th><th>Fahrer (Vorname)</th><th>Nachname</th><th>#</th><th>Summe</th></tr><tr><td>1</td><td>Max</td><td>Moser</td><td>#74</td><td>12,5</td></tr></table>';
  const byName = extractTable(html, { columns: [{ name: 'n', from: ['#'], type: 'integer', required: true }] }); assert.equal(byName.status, 'no_columns');
  const r = extractTable(html, { columns: [{ name: 'n', position: 4, type: 'integer', required: true, transform: [{ op: 'strip_prefix', value: '#' }] }, { name: 'rider', join: [2, 3], separator: ', ', type: 'string' }, { name: 'pts', position: 5, type: 'decimal' }] });
  assert.deepEqual(r.rows[0].values, { n: 74, rider: 'Max, Moser', pts: 12.5 });
});
test('S06 Selektor-Alternativen: headerHasAny, headingAny, minColumns', () => {
  const html = '<h2>Gesamtwertung</h2><table><tr><th>Platz</th><th>Name</th></tr><tr><td>1</td><td>A</td></tr></table><h2>Fahrer</h2><table><tr><th>Platz</th><th>Name</th><th>Summe</th></tr><tr><td>1</td><td>B</td><td>3</td></tr></table>';
  const c = [{ name: 'r', position: 1, type: 'integer' }];
  assert.equal(extractTable(html, { select: { headerHasAny: ['Punkte', 'Summe'] }, columns: c }).table.index, 1);
  assert.equal(extractTable(html, { select: { headingAny: ['Tabelle', 'Gesamtwertung'] }, columns: c }).table.index, 0);
  assert.equal(extractTable(html, { select: { minColumns: 3 }, columns: c }).table.index, 1);
});
test('S07 Transformationen: feste Reihenfolge, kein Code, Muster begrenzt', () => {
  assert.equal(applyTransform('  Nr.  12 ', ['collapse_space', { op: 'strip_prefix', value: 'Nr.' }, { op: 'extract', pattern: '(\\d+)' }]), '12');
  assert.equal(applyTransform('a-b', [{ op: 'replace', find: '-', with: '+' }, 'upper']), 'A+B'); assert.equal(applyTransform('x', [{ op: 'extract', pattern: '(' }]), '');
  assert.equal(applyTransform('y'.repeat(900), []).length, 400);
});
test('S08 Medien und fremde Dateitypen werden VOR dem Abruf ausgeschlossen; PDF nur mit erlaubtem Typ', () => {
  const lp = { ...real.linkPolicy, paths: ['/'], excludePatterns: [] };
  for (const f of ['/a/bild.jpg', '/a/x.PNG', '/a/y.webp', '/a/film.mp4', '/a/t.xlsx', '/a/s.css']) assert.equal(policyCheck(lp, H + f), 'media_excluded', f);
  assert.equal(policyCheck(lp, `${H}/a/b.pdf`), null); assert.equal(policyCheck({ ...lp, types: ['html'] }, `${H}/a/b.pdf`), 'type_not_allowed'); assert.equal(policyCheck(lp, `${H}/a/seite`), null);
  const sel = selectLinks(lp, [{ url: `${H}/a/1.jpg`, score: 9 }, { url: `${H}/a/2.png`, score: 9 }, { url: `${H}/a/bericht`, score: 1 }], { base: H });
  assert.deepEqual(sel.eligible, [`${H}/a/bericht`]); assert.equal(sel.skipped.media_excluded, 2);
});
test('S09 Klassifizierung aus URL, Titel, Überschrift, Tabellenbeschriftung; klassenübergreifend; Saison nie aus Upload-Ordnern/mehrdeutig', () => {
  const p = { classify: { docType: { ergebnis: 'results' }, class: { '600ccm': '600', '125ccm': '125' }, season: true, from: ['url', 'title', 'heading', 'caption'], multiClass: 'multi' } };
  assert.equal(classifyDoc(p, `${H}/seite/x`, 'Ergebnis', { heading: 'Klasse 600ccm Saison 2026' }).docClass, '600');
  assert.equal(classifyDoc(p, `${H}/seite/x`, '', { caption: 'Rookie 600ccm' }).docClass, '600');
  assert.equal(classifyDoc(p, `${H}/ergebnisse/600ccm-125ccm`, '').docClass, 'multi');
  assert.equal(classifyDoc(p, `${H}/wp-content/uploads/2024/05/lauf.pdf`, 'Lauf').season, undefined, 'Upload-Jahr ist keine Saison');
  assert.equal(classifyDoc(p, `${H}/x`, 'Saison 2025 und 2026').season, undefined); assert.deepEqual(classifyDoc(p, `${H}/x`, 'Saison 2025 und 2026').seasonAmbiguous, [2025, 2026]);
  assert.equal(classifyDoc(p, `${H}/x`, 'Saison 2026').season, 2026);
  assert.equal(classifyDoc({ classify: { season: true, seasonPattern: 'saison-(20\\d{2})' } }, `${H}/saison-2027/x`, 'Rückblick 2019 2020').season, 2027);
  assert.equal(classifyDoc({ classify: { class: { '600': '600' } } }, `${H}/a/600`, '').docClass, '600', 'Altkonfiguration unverändert');
});
test('S10 Runtime- und Lifecycle-Nachweis im Report: Agent ≥ geforderte Mindestversion, Build unbekannt wird ausgewiesen, Hashes und Adapter-Versionen', () => {
  const [rt, lc] = runtimeChecks(real); assert.equal(rt.verdict, 'pass'); assert.ok(rt.evidence[0].agentVersion && rt.evidence[0].required); assert.ok(typeof rt.evidence[0].build === 'string');
  assert.match(lc.evidence[0].linkPolicyHash, /^[0-9a-f]{8,}$/); assert.notEqual(lc.evidence[0].factSchemaHash, 'none'); assert.deepEqual(Object.keys(lc.evidence[0].adapterVersions), ['html.table', 'pdf.text', 'pdf.table']);
});
test('S11 Expectations der Referenz bleiben ungekürzt (36/10, PDF ≥ 1) und geben Einzelwerte aus', () => {
  assert.deepEqual(real.expectations.facts, { championship_standing: { min: 36, max: 36 }, rookie_standing: { min: 10, max: 10 } }); assert.equal(real.expectations.documents.byContentType.pdf.min, 1);
  const dl = { status: 'ok', out: { facts: { byType: { championship_standing: 36, rookie_standing: 10 } }, documents: [{ code: 'ok', docClass: '600', type: 'pdf' }, ...Array(4).fill({ code: 'ok', docClass: '600', type: 'html' })] } };
  const r = expectationChecks(real, dl); assert.deepEqual(r.map((c) => c.verdict), ['pass', 'pass']); assert.equal(r[0].evidence[0].values.length, 2);
});
