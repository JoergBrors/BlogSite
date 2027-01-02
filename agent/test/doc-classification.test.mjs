// Document Classification Regression (DEV): feldbezogene Diagnose, zweistellige Jahre, Saison aus Text/Beschriftung, Eltern-Übernahme, Regelwerke ohne erfundene Saison. Synthetische Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { classifyDetail, inheritClassification, classificationGaps, shortYearDates, docCtx } from '../src/catalog/deeplink.mjs';
import { docChecks } from '../src/catalog/quality.mjs';

const real = JSON.parse(readFileSync(new URL('../../catalogs/examples/german-moto-masters-600.v2.catalog.json', import.meta.url), 'utf8')); const LP = real.linkPolicy; const H = 'https://www.german-moto-masters.de';
const doc = (path, title, sections, extra = {}) => { const url = H + path; const cd = classifyDetail(LP, url, title, docCtx({ sections: sections.map(([h, t]) => ({ h, t })), tables: extra.tables })); return { url, code: 'ok', truncated: false, parent: true, parentUrl: extra.parentUrl, ...cd }; };
const THREE = () => [
  doc('/rookie-of-the-year-600ccm/', 'Rookie of the Year 600ccm', [['Rookie-Wertung 2026', 'Stand nach Lauf 10']]),
  doc('/wp-content/uploads/2026/09/Rookie-600-nach-Lauf-10-PDF.pdf', 'Rookie-600-nach-Lauf-10', [['Seite 1', 'Rookie Wertung Stand 12.09.26 nach Lauf 10']], { parentUrl: `${H}/rookie-of-the-year-600ccm/` }),
  doc('/reglement/', 'Reglement', [['Reglement', 'Allgemeine Bestimmungen']]),
];

test('C01 Rookie-Seite: Typ aus Adresse, Klasse aus Adresse, Saison aus Überschrift (Quelle ausgewiesen)', () => {
  const d = THREE()[0]; assert.deepEqual([d.docType, d.docClass, d.season], ['standings', '600', 2026]); assert.equal(d.cls.fields.season.source, 'heading'); assert.equal(d.cls.fields.class.source, 'url'); assert.equal(d.cls.fields.docType.source, 'url');
});
test('C02 Rookie-PDF: Upload-Ordner ist keine Saison, 12.09.26 ⇒ 2026 aus PDF-Text, Klasse aus dem Eltern-Dokument, Provenance je Feld', () => {
  const docs = THREE(); const p = docs[1]; assert.equal(p.season, 2026); assert.equal(p.cls.fields.season.source, 'text'); assert.deepEqual(p.cls.ignored.find((x) => x.reason === 'upload_folder'), { field: 'season', value: 2026, reason: 'upload_folder' });
  assert.equal(p.docClass, undefined); assert.equal(inheritClassification(docs, LP), 1); assert.equal(p.docClass, '600'); assert.deepEqual([p.cls.fields.class.source, p.cls.fields.class.parent], ['parent', `${H}/rookie-of-the-year-600ccm/`]);
});
test('C03 Reglement: Klasse/Saison nicht anwendbar mit Begründung, Gültigkeit ausdrücklich unbekannt, keine erfundene Saison', () => {
  const r = THREE()[2]; assert.equal(r.docType, 'regulation'); assert.equal(r.season, undefined); const g = classificationGaps(LP, r);
  assert.deepEqual(g.missing, []); assert.match(g.notApplicable.season, /nicht je Saison/); assert.match(g.notApplicable.class, /klassenübergreifend/); assert.equal(g.validity, 'unknown');
});
test('C04 Gate documents_classified: drei GMM-Dokumente PASS; Gültigkeit des Reglements bleibt UNKNOWN (nie PASS)', () => {
  const docs = THREE(); inheritClassification(docs, LP);
  const r = docChecks({ linkPolicy: LP }, { status: 'ok', out: { documents: docs } }); const by = Object.fromEntries(r.map((c) => [c.id, c]));
  assert.equal(by.documents_classified.verdict, 'pass'); assert.equal(by.documents_classified.evidence[0].total, 3); assert.equal(by.documents_validity_known.verdict, 'unknown'); assert.match(by.documents_validity_known.why, /nicht als PASS/);
});
test('C05 ohne Vererbung bleibt das PDF unklassifiziert: FAIL mit Feldnamen und Quellen, Gate nicht abgeschwächt', () => {
  const docs = THREE(); const r = docChecks({ linkPolicy: LP }, { status: 'ok', out: { documents: docs } }).find((c) => c.id === 'documents_classified');
  assert.equal(r.verdict, 'fail'); const d = r.evidence[0].documents[0]; assert.deepEqual(d.missing, ['class']); assert.match(r.why, /fehlt class/); assert.deepEqual(d.conflicts, []);
});
test('C06 Reglement ohne Anforderungsblock: fehlende Klasse/Saison zählt als FAIL (keine stille Abschwächung)', () => {
  const lp = { ...LP, classify: { ...LP.classify, requirements: undefined } }; const d = doc('/reglement/', 'Reglement', [['Reglement', 'Text']]);
  const r = docChecks({ linkPolicy: lp }, { status: 'ok', out: { documents: [d] } }); assert.equal(r.find((c) => c.id === 'documents_classified').verdict, 'fail'); assert.equal(r.find((c) => c.id === 'documents_validity_known'), undefined);
});
test('C07 zweistellige Jahre: nur konfiguriert, Jahrhundert fest, Bereich begrenzt, ungültige Daten und Außenwerte verworfen', () => {
  const cfg = { century: 2000, min: 20, max: 40 };
  assert.deepEqual(shortYearDates('Stand 12.09.26 und 01.01.30', cfg).years.map((x) => x.year), [2026, 2030]);
  assert.deepEqual(shortYearDates('am 12.09.99', cfg), { years: [], rejected: [{ raw: '12.09.99', reason: 'short_year_out_of_range' }] });
  assert.deepEqual(shortYearDates('31.13.26 und 32.01.26', cfg).years, []); assert.deepEqual(shortYearDates('12.09.2026', cfg).years, [], 'vierstellig ist kein Kurzjahr'); assert.deepEqual(shortYearDates('12.09.26', null).years, []);
  const without = classifyDetail({ classify: { season: true, from: ['text'] } }, `${H}/x`, '', { text: 'Stand 12.09.26' }); assert.equal(without.season, undefined, 'ohne shortYears nie geraten');
});
test('C08 widersprüchliche Jahre: Saison unbekannt + Konflikt mit Quellen; Upload-Datum, Veröffentlichung und Saison getrennt', () => {
  const d = classifyDetail({ classify: { season: true, seasonFrom: [['title', 'text']] } }, `${H}/wp-content/uploads/2024/01/x.pdf`, 'Saison 2025', { text: 'Rückblick 2019, Stand 2026' }); // gleicher Rang ⇒ echter Konflikt
  assert.equal(d.season, undefined); assert.deepEqual(d.seasonAmbiguous, [2019, 2025, 2026]); assert.deepEqual(d.cls.conflicts[0].values.map((v) => [v.value, v.sources]), [[2019, ['text']], [2025, ['title']], [2026, ['text']]]); assert.equal(d.cls.conflicts[0].kind, 'equal_rank');
  assert.deepEqual(d.cls.ignored, [{ field: 'season', value: 2024, reason: 'upload_folder' }]);
});
test('C09 Eltern-Abweichung: Wert höheren Rangs (Titel) bleibt, der Parent-Kandidat wird mit Begründung verworfen', () => {
  const parent = doc('/rookie-of-the-year-600ccm/', 'Rookie 2026', [['Rookie-Wertung 2026', 'x']]); const child = doc('/wp-content/uploads/2026/09/a.pdf', 'Rookie 2025', [['Seite 1', 'x']], { parentUrl: parent.url });
  inheritClassification([parent, child], LP); assert.equal(child.season, 2025, 'eigener Titel (höherer Rang) bleibt'); const pc = child.cls.candidates.season.find((x) => x.source === 'parent'); assert.deepEqual([pc.value, pc.status], [2026, 'overruled']); assert.match(pc.reason, /title/);
});
test('C10 ohne Elternverknüpfung keine Übernahme; Klasse nur bei eindeutigem Eltern-Dokument im Lauf', () => {
  const docs = THREE(); docs[1].parentUrl = `${H}/unbekannt/`; assert.equal(inheritClassification(docs, LP), 0); assert.equal(docs[1].docClass, undefined);
});
test('C11 Priorität der Quellen für Typ/Klasse: erste Quelle mit Treffer entscheidet; gleiche Quelle mit zwei Klassen ⇒ multi', () => {
  const p = { classify: { class: { '600ccm': '600', '125ccm': '125' }, from: ['url', 'title'], multiClass: 'multi' } };
  assert.equal(classifyDetail(p, `${H}/a/600ccm`, 'Bericht 125ccm').docClass, '600'); assert.equal(classifyDetail(p, `${H}/a/600ccm-125ccm`, '').docClass, 'multi');
  assert.equal(classifyDetail({ classify: { class: { '600ccm': '600', '125ccm': '125' } } }, `${H}/a/600ccm-125ccm`, '').docClass, undefined, 'ohne multiClass: Konflikt statt Raten');
});
