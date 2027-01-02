// Klassifizierungsrangfolge und Evidence (DEV): explizite URL-Regeln vor Textbausteinen, Saison-Rangleiter, Kontext von Jahreszahlen, echte Konflikte bleiben. Synthetische Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { classifyDetail, inheritClassification, classificationEvidence } from '../src/catalog/deeplink.mjs';
import { docChecks } from '../src/catalog/quality.mjs';

const real = JSON.parse(readFileSync(new URL('../../catalogs/examples/german-moto-masters-600.v2.catalog.json', import.meta.url), 'utf8')); const LP = real.linkPolicy; const H = 'https://www.example.org';
const doc = (policy, path, title, ctx = {}, extra = {}) => ({ url: H + path, code: 'ok', truncated: false, parent: true, ...extra, ...classifyDetail(policy, H + path, title, ctx) });
const P = (classify) => ({ classify });

test('P01 Saisonartikel: Titel „Saison 2027“ gewinnt gegen Fließtext 2026; Typ news/report deterministisch über docTypePriority', () => {
  const d = doc(LP, '/saison-vorschau-rennbericht-ergebnis/', 'Vorschau Saison 2027', { heading: 'Vorschau', text: 'Im Jahr 2026 gewann Alex; der Rückblick 2025 zeigt, Stand 12.09.26.' });
  assert.equal(d.season, 2027); assert.equal(d.cls.fields.season.source, 'title'); assert.equal(d.seasonAmbiguous, undefined);
  const txt = d.cls.candidates.season.filter((x) => x.source === 'text'); assert.ok(txt.some((x) => x.value === 2026 && x.status === 'overruled' && /niedrigerer Rang/.test(x.reason))); assert.ok(txt.some((x) => x.value === 2025 && x.status === 'ignored' && x.context === 'historical'));
  assert.equal(d.docType, 'results', 'ergebnis vor rennbericht laut docTypePriority'); assert.ok(d.cls.candidates.docType.some((x) => x.value === 'report' && x.status === 'overruled' && /docTypePriority/.test(x.reason)));
});
test('P02 Kalender: explizite URL-Saison 2026 wird nicht durch Textjahre 2025 aufgehoben', () => {
  const d = doc(LP, '/terminkalender-2026/', 'Terminkalender', { text: 'Kalender 2025 und 2026. Saison 2025 endete im Oktober.' });
  assert.equal(d.season, 2026); assert.deepEqual([d.cls.fields.season.source, d.cls.fields.season.rank], ['url', 0]); assert.equal(d.docType, 'schedule');
  assert.ok(d.cls.candidates.season.some((x) => x.source === 'text' && x.value === 2025 && x.status === 'overruled'));
});
test('P03 Ergebnistabelle: historische Jahreszahlen erzeugen keinen Saisonkonflikt', () => {
  const hist = Array.from({ length: 14 }, (_, i) => 2012 + i).join(', '); const d = doc(LP, '/ergebnisse_600ccm/', 'Ergebnisse', { heading: 'Meisterschaft 2026', caption: 'Wertung', text: `Historie: Meister der Jahre ${hist}. Archiv Vorjahr 2025.` });
  assert.equal(d.season, 2026); assert.equal(d.cls.fields.season.source, 'heading'); assert.deepEqual(d.cls.conflicts, []);
  const ohneUeberschrift = doc(LP, '/ergebnisse_600ccm/', 'Ergebnisse', { text: `Rückblick ${hist} und Vorjahr 2025. Saison 2026 läuft.` }); assert.equal(ohneUeberschrift.season, 2026, 'gezieltes Textmuster + Kontext; Historie zählt nie'); assert.equal(ohneUeberschrift.cls.fields.season.source, 'textPattern');
});
test('P04 echte Konflikte gleichrangiger Quellen bleiben: Saison unbekannt, Gate FAIL', () => {
  const lp = P({ season: true, from: ['url', 'title'], seasonFrom: [['title', 'heading']], class: { '600': '600' } }); const d = doc(lp, '/x', 'Saison 2025', { heading: 'Saison 2026' });
  assert.equal(d.season, undefined); assert.deepEqual(d.seasonAmbiguous, [2025, 2026]); assert.equal(d.cls.conflicts[0].kind, 'equal_rank'); assert.deepEqual(d.cls.candidates.season.map((x) => x.status), ['conflict', 'conflict']);
  const g = docChecks({ linkPolicy: { enabled: true, ...lp } }, { status: 'ok', out: { documents: [d] } }).find((c) => c.id === 'documents_classified'); assert.equal(g.verdict, 'fail');
});
test('P05 explizite URL-Regeln (exakt vor Präfix) schlagen Textbausteine und andere Quellen', () => {
  const lp = P({ docType: { ergebnis: 'results', reglement: 'regulation' }, season: true, urlRules: [{ path: '/archiv/', match: 'prefix', docType: 'archive' }, { path: '/archiv/ergebnis-2019/', match: 'exact', docType: 'results', season: 2019 }], from: ['url', 'title'] });
  const a = doc(lp, '/archiv/ergebnis-2019/', 'Saison 2026 Reglement'); assert.deepEqual([a.docType, a.season, a.cls.fields.docType.source, a.cls.fields.docType.rank], ['results', 2019, 'urlRule', -2]);
  const b = doc(lp, '/archiv/sonstiges', 'Reglement'); assert.equal(b.docType, 'archive'); assert.ok(b.cls.candidates.docType.some((x) => x.value === 'regulation' && x.status === 'overruled'));
  assert.equal(doc(lp, '/archiv/ergebnis-2019', 'x').docType, 'results', 'Schrägstrich am Ende egal');
});
test('P06 seasonPattern gilt nur für die Adresse (Rang −1): Titel und Fließtext heben ihn nie auf', () => {
  const lp = P({ season: true, seasonPattern: 'saison-(20\\d{2})', from: ['url', 'title'], seasonFrom: ['title', 'text'] }); const d = doc(lp, '/saison-2027/bericht', 'Rückschau 2024', { text: 'Stand 2025' });
  assert.deepEqual([d.season, d.cls.fields.season.source, d.cls.fields.season.rank], [2027, 'seasonPattern', -1]);
  assert.equal(doc(lp, '/bericht', 'Rückschau 2024', { text: 'Stand 2025' }).season, 2024, 'ohne Adresstreffer: Rangfolge title vor text');
});
test('P07 Textkontext: Veröffentlichung, Gültigkeit, Historie und Upload-Datum sind nie Saison; jeder Kandidat mit Begründung', () => {
  const lp = P({ season: true, seasonFrom: ['text'], textContext: { window: 25, historical: ['rückblick'], publication: ['veröffentlicht'], validity: ['gültig bis'] } });
  const d = doc(lp, '/wp-content/uploads/2024/03/a.pdf', '', { text: 'Veröffentlicht am 01.03.2024. Gültig bis 2028. Rückblick auf 2019.' });
  assert.equal(d.season, undefined); assert.equal(d.seasonAmbiguous, undefined, 'kein Konflikt: es gibt schlicht keine Saison'); const by = Object.fromEntries(d.cls.candidates.season.map((x) => [x.value, x]));
  assert.deepEqual([by[2024].status, by[2028].context, by[2019].context], ['ignored', 'validity', 'historical']); assert.ok(d.cls.candidates.season.every((x) => x.status !== 'ignored' || x.reason));
});
test('P08 ohne docTypePriority bleiben mehrere Typen im gleichen Rang ein Konflikt (nie raten)', () => {
  const lp = P({ docType: { ergebnis: 'results', rennbericht: 'report' }, from: ['url'] }); const d = doc(lp, '/ergebnis-rennbericht/', ''); assert.equal(d.docType, undefined); assert.equal(d.cls.conflicts[0].kind, 'equal_rank');
  assert.equal(doc({ classify: { ...lp.classify, docTypePriority: ['report'] } }, '/ergebnis-rennbericht/', '').docType, 'report');
});
test('P09 Parent-Rang: belegter Parent schlägt Fließtext, nie Titel/URL', () => {
  const parent = doc(LP, '/rookie-of-the-year-600ccm/', 'Rookie', { heading: 'Rookie-Wertung 2026' });
  const viaText = doc(LP, '/wp-content/uploads/2026/09/a.pdf', 'a', { text: 'Rückblick Saison 2025' }, { parentUrl: parent.url }); inheritClassification([parent, viaText], LP);
  assert.equal(viaText.season, 2026); assert.equal(viaText.cls.fields.season.source, 'parent'); assert.ok(viaText.cls.candidates.season.some((x) => x.source === 'textPattern' && x.value === 2025 && x.status === 'ignored' && x.context === 'historical'), 'Rückblick-Kontext: nie Saison');
  const viaTitle = doc(LP, '/wp-content/uploads/2025/09/b.pdf', 'Saison 2025', {}, { parentUrl: parent.url }); inheritClassification([parent, viaTitle], LP); assert.equal(viaTitle.season, 2025);
});
test('P10 Evidence je Dokument maschinenlesbar, auch bei erfolgreicher Klassifizierung; JSON-stabil und ohne Kürzung', () => {
  const d = doc(LP, '/terminkalender-2026-600ccm/', 'Terminkalender', { text: 'Saison 2026' }); const e = classificationEvidence(LP, d);
  assert.equal(e.status, 'ok'); assert.deepEqual([e.docType, e.class, e.season, e.validity], ['schedule', '600', 2026, 'season']);
  assert.deepEqual(Object.keys(e.fields).sort(), ['class', 'docType', 'season']); assert.equal(e.fields.season.status, 'selected'); assert.ok(e.fields.season.candidates.length >= 2);
  const c0 = e.fields.season.candidates[0]; for (const k of ['value', 'source', 'rank', 'context', 'status']) assert.ok(k in c0, k);
  assert.deepEqual(JSON.parse(JSON.stringify(e)), JSON.parse(JSON.stringify(e)));
});
test('P11 Reglement bleibt: Gültigkeit unbekannt ⇒ UNKNOWN, Klasse/Saison nicht anwendbar mit Begründung, keine erfundene Saison', () => {
  const d = doc(LP, '/reglement/', 'Reglement', { text: 'Reglement 2019, 2020, 2021' }); const r = docChecks({ linkPolicy: LP }, { status: 'ok', out: { documents: [d] } }); const by = Object.fromEntries(r.map((c) => [c.id, c]));
  assert.equal(by.documents_classified.verdict, 'pass'); assert.equal(by.documents_validity_known.verdict, 'unknown'); const e = classificationEvidence(LP, d); assert.equal(e.fields.season.status, 'not_applicable'); assert.match(e.fields.season.reason, /nicht je Saison/);
});
test('P12 keine GMM-spezifische Logik in der Engine', () => {
  for (const f of ['src/catalog/deeplink.mjs', 'src/catalog/quality.mjs', 'src/catalog/dryrun.mjs', 'src/catalog/facts-engine.mjs']) assert.doesNotMatch(readFileSync(new URL(`../${f}`, import.meta.url), 'utf8'), /gmm|german.?moto|rookie|ccm/i, f);
});
