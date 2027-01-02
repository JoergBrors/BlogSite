// PDF-Textqualität (P1 PDF Extraction Quality): eingebettete Schriften, ToUnicode/CID, Objektströme, fehlerhafte CMaps, Qualitätsmessung. Synthetische PDFs, kein Netz.
import test from 'node:test';
import assert from 'node:assert/strict';
import { deflateSync } from 'node:zlib';
import { parsePdf, registerFallback, clearFallbacks } from '../src/catalog/adapters/pdf.mjs';
import { parseCMap, glyphToUnicode, decodeWith } from '../src/catalog/adapters/pdf-fonts.mjs';
import { assessText, assessDocument } from '../src/catalog/adapters/pdf-quality.mjs';
import { fetchReference } from '../src/catalog/deeplink.mjs';
import { extractFacts } from '../src/catalog/facts-engine.mjs';
import { readFileSync } from 'node:fs';

const hex = (codes, w = 4) => `<${codes.map((c) => c.toString(16).padStart(w, '0')).join('')}>`;
const stream = (id, dict, data) => { const b = deflateSync(Buffer.from(data, 'latin1')); return Buffer.concat([Buffer.from(`${id} 0 obj\n<< ${dict} /Filter /FlateDecode /Length ${b.length} >>\nstream\n`), b, Buffer.from('\nendstream\nendobj\n')]); };
const plain = (id, body) => Buffer.from(`${id} 0 obj\n${body}\nendobj\n`);
/** PDF aus Seiten (Inhalte) und Schriftobjekten; optional alle Nicht-Stream-Objekte in einem Objektstrom (PDF ≥ 1.5). */
function build({ pages, fonts, extra = [], objStm = false }) {
  const kids = pages.map((_, i) => `${10 + i} 0 R`).join(' '); const fontRes = Object.entries(fonts).map(([n, id]) => `/${n} ${id} 0 R`).join(' ');
  const direct = [[1, '<< /Type /Catalog /Pages 2 0 R >>'], [2, `<< /Type /Pages /Kids [${kids}] /Count ${pages.length} /Resources << /Font << ${fontRes} >> >> >>`], ...pages.map((_, i) => [10 + i, `<< /Type /Page /Parent 2 0 R /Contents ${30 + i} 0 R >>`]), ...extra.filter((e) => typeof e[1] === 'string')];
  const streams = [...pages.map((c, i) => stream(30 + i, '', c)), ...extra.filter((e) => typeof e[1] !== 'string').map((e) => stream(e[0], e[1].dict, e[1].data))];
  let head = Buffer.from('%PDF-1.5\n'); const parts = [head];
  if (objStm) { let hdr = ''; let body = ''; for (const [id, d] of direct) { hdr += `${id} ${body.length} `; body += `${d}\n`; } parts.push(stream(99, `/Type /ObjStm /N ${direct.length} /First ${hdr.length}`, hdr + body)); }
  else for (const [id, d] of direct) parts.push(plain(id, d));
  return Buffer.concat([...parts, ...streams, Buffer.from('trailer\n<< /Root 1 0 R >>\n%%EOF')]);
}
const cmap = (lines, cs = '<0000> <FFFF>') => `/CIDInit /ProcSet findresource begin 12 dict begin begincmap 1 begincodespacerange ${cs} endcodespacerange ${lines} endcmap end end`;
const WORDS = 'Reglement 2027 Klasse 600 Startgeld Änderungen'; const CP = (t) => [...t].map((c) => c.codePointAt(0));
// Glyph-IDs (willkürlich, wie in Teilmengen-Schriften): Zeichen → 1..n
const gidOf = (alpha) => new Map([...alpha].map((c, i) => [c, i + 3]));
const mapping = (alpha) => { const g = gidOf(alpha); return { g, bf: `${g.size} beginbfchar ${[...g].map(([c, id]) => `<${id.toString(16).padStart(4, '0')}> <${c.codePointAt(0).toString(16).padStart(4, '0')}>`).join(' ')} endbfchar` }; };
const ALPHA = [...new Set(WORDS + ' ')].join('');

test('F01 CID-Schrift (Identity-H) mit ToUnicode im Objektstrom: vollständig und lesbar', () => {
  const { g, bf } = mapping(ALPHA); const codes = [...WORDS].map((c) => g.get(c));
  const pdf = build({ pages: [`BT /F1 12 Tf 1 0 0 1 10 100 Tm ${hex(codes)} Tj ET`], fonts: { F1: 5 }, objStm: true, extra: [[5, '<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Arial /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> >>'], [7, { dict: '', data: cmap(bf) }]] });
  const r = parsePdf(pdf); assert.equal(r.status, 'ok', JSON.stringify(r.warnings)); assert.equal(r.text, WORDS); assert.equal(r.quality.status, 'good'); assert.equal(r.quality.metrics.undecodedRatio, 0); assert.equal(r.pages[0].quality.status, 'good');
  assert.ok(!r.warnings.includes('object_streams_unsupported'));
});
test('F02 CID-Schrift ohne ToUnicode: nicht lesbar ⇒ unreliable, Ursache benannt, Ersatzzeichen bleiben sichtbar (nie still entfernt)', () => {
  const codes = CP('Reglement 2027 Klasse').map((c) => c - 30);
  const r = parsePdf(build({ pages: [`BT /F1 12 Tf 10 100 Td ${hex(codes)} Tj ET`], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+X /Encoding /Identity-H /DescendantFonts [6 0 R] >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>']] }));
  assert.equal(r.status, 'partial'); assert.equal(r.quality.status, 'unreliable'); assert.equal(r.quality.reliable, false); assert.ok(r.quality.causes.includes('cid_without_tounicode')); assert.ok(r.text.includes('\uFFFD')); assert.deepEqual(r.quality.unreliablePages, [1]);
  assert.equal(r.quality.metrics.fontsUndecodable, 1); assert.ok(r.quality.metrics.undecodedRatio > 0.9); assert.ok(r.warnings.includes('quality:cid_without_tounicode'));
});
test('F03 Teilmengen-Schrift (1 Byte) mit ToUnicode auf Steuercodes (Word/Office-Muster): korrekt dekodiert, nicht als Steuerzeichen', () => {
  const cm = cmap('3 beginbfchar <01> <0052> <02> <0065> <03> <0067> endbfchar 1 beginbfrange <04> <06> <0061> endbfrange', '<00> <FF>');
  const pdf = build({ pages: ['BT /F1 12 Tf 10 100 Td (\\001\\002\\003\\004\\005\\006) Tj ET'], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /TrueType /BaseFont /ABCDEF+Calibri /ToUnicode 7 0 R >>'], [7, { dict: '', data: cm }]] });
  const r = parsePdf(pdf); assert.equal(r.text, 'Regabc'); assert.equal(r.quality.status, 'good'); assert.ok(!/[\u0000-\u001f]/.test(r.text));
});
test('F04 Encoding /Differences mit Glyphennamen (adieresis, germandbls, uniXXXX); unbekannte gNN werden gezählt statt geraten', () => {
  const pdf = build({ pages: ['BT /F1 12 Tf 10 100 Td (\\001\\002\\003\\004) Tj ET'], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type1 /BaseFont /Helv /Encoding << /BaseEncoding /WinAnsiEncoding /Differences [1 /adieresis /germandbls /uni20AC /g17] >> >>']] });
  const r = parsePdf(pdf); assert.equal(r.text, 'äß€\uFFFD'); assert.ok(r.quality.metrics.undecodedRatio > 0); assert.equal(glyphToUnicode('g17'), null); assert.equal(glyphToUnicode('uni20AC'), '€');
});
test('F05 fehlerhafte/leere CMap: ehrlich als Ursache, kein Absturz; Grundencoding nur für Einzelbyte-Schriften', () => {
  const bad = parseCMap(Buffer.from('beginbfchar <zz> <12> endbfchar beginbfrange <0010> <0001> <0041> endbfrange')); assert.equal(bad.map.size, 0);
  const pdf = build({ pages: [`BT /F1 12 Tf 10 100 Td ${hex([3, 4, 5])} Tj ET`], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>'], [7, { dict: '', data: 'begincmap garbage endcmap' }]] });
  const r = parsePdf(pdf); assert.equal(r.quality.status, 'unreliable'); assert.ok(r.quality.causes.some((c) => /tounicode_empty|cid_without_tounicode/.test(c)));
});
test('F06 gemischtes Dokument: Seite 2 unbrauchbar ⇒ degraded mit Seitenliste, Seite 1 bleibt verwendbar (seitenbezogene Provenance)', () => {
  const { g, bf } = mapping(ALPHA); const good = hex([...WORDS].map((c) => g.get(c)));
  const pdf = build({ pages: [`BT /F1 12 Tf 10 100 Td ${good} Tj ET`, `BT /F2 12 Tf 10 100 Td ${hex([90, 91, 92, 93, 94, 95])} Tj ET`], fonts: { F1: 5, F2: 8 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>'], [7, { dict: '', data: cmap(bf) }], [8, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] >>']] });
  const r = parsePdf(pdf); assert.equal(r.pages[0].quality.status, 'good'); assert.equal(r.pages[1].quality.status, 'unreliable'); assert.deepEqual(r.quality.unreliablePages, [2]); assert.equal(r.quality.status, 'degraded'); assert.equal(r.status, 'partial'); assert.equal(r.pages[0].text, WORDS);
});
test('F07 Qualitätsmessung: Steuerzeichen, Ersatzzeichen, Private-Use, Seitenabdeckung', () => {
  assert.equal(assessText('Reglement Klasse 600 gültig ab 2027').status, 'good');
  assert.equal(assessText('\u0001\u0002\u0003\u0004Regel').status, 'unreliable'); assert.ok(assessText('\u0001Reglement Klasse sechshundert gültig').causes.includes('control_characters'));
  assert.ok(assessText('a\uFFFDb\uFFFDc\uFFFD\uFFFD').causes.includes('replacement_characters')); assert.ok(assessText('\uE001\uE002\uE003 Text').causes.includes('private_use_glyphs'));
  assert.equal(assessText('   ').status, 'empty');
  const d = assessDocument([{ n: 1, q: assessText('Reglement Klasse 600') }, { n: 2, q: assessText('') }, { n: 3, q: assessText('') }], { total: 0, undecodable: 0, causes: [] }); assert.ok(d.causes.includes('low_page_coverage')); assert.equal(d.status, 'degraded');
});
test('F08 Decodierung: Mehrbyte-Codes, bfrange-Array, Surrogatpaare; unbekannte Codes → U+FFFD und Zähler', () => {
  const c = parseCMap(Buffer.from('1 begincodespacerange <0000> <FFFF> endcodespacerange 1 beginbfrange <0010> <0012> [<0041> <0042> <D83DDE00>] endbfrange 1 beginbfchar <0020> <0020> endbfchar'));
  const font = { kind: 'cid', cmap: { ...c, len: 2 }, decodable: true, diff: new Map() }; const d = decodeWith(font, Buffer.from([0, 0x10, 0, 0x11, 0, 0x12, 0, 0x20, 0, 0x99]));
  assert.equal(d.text, 'AB😀 \uFFFD'); assert.equal(d.codes, 5); assert.equal(d.undecoded, 1);
});
test('F09 Regression Rückwärtskompatibilität: PDF ohne Schrift-Ressourcen (Standard-14/WinAnsi) bleibt ok und gut', () => {
  const r = parsePdf(build({ pages: ['BT 10 100 Td (Reglement 2027 \\344) Tj ET'], fonts: {} })); assert.equal(r.status, 'ok'); assert.equal(r.text, 'Reglement 2027 ä'); assert.equal(r.quality.status, 'good');
});

const pubIp = () => [{ address: '93.184.216.34' }];
const PDFPOL = { enabled: true, hosts: ['docs.example.org'], paths: [], types: ['html', 'pdf'], maxBytes: 1_000_000 };
const serve = (buf) => async () => ({ status: 200, headers: new Headers({ 'content-type': 'application/pdf' }), arrayBuffer: async () => buf });
const mixedPdf = () => { const { g, bf } = mapping(ALPHA); const good = hex([...WORDS].map((c) => g.get(c)));
  return build({ pages: [`BT /F1 12 Tf 10 100 Td ${good} Tj ET`, `BT /F2 12 Tf 10 100 Td ${hex([90, 91, 92, 93, 94, 95])} Tj ET`], fonts: { F1: 5, F2: 8 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>'], [7, { dict: '', data: cmap(bf) }], [8, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] >>']] }); };
test('F10 Deep-Link-PDF: nur verlässliche Seiten werden Abschnitte; Qualität, Ursache, Seiten und Adapterversion gehen mit (nichts still entfernt)', async () => {
  const r = await fetchReference('https://docs.example.org/reglement.pdf', PDFPOL, { fetchImpl: serve(mixedPdf()), resolve: pubIp });
  assert.equal(r.code, 'ok'); assert.deepEqual(r.doc.sections.map((x) => x.h), ['Seite 1']); assert.equal(r.doc.sections[0].t, WORDS); assert.equal(r.doc.extraction, 'partial'); assert.equal(r.doc.adapterVersion, '2');
  assert.equal(r.doc.quality.status, 'degraded'); assert.deepEqual(r.doc.quality.unreliablePages, [2]); assert.ok(r.doc.quality.causes.includes('cid_without_tounicode')); assert.equal(r.doc.pages, 2);
});
test('F11 Deep-Link-PDF komplett unlesbar: Dokument mit Ursache statt leerem Erfolg oder erfundenem Text', async () => {
  const bad = build({ pages: [`BT /F1 12 Tf 10 100 Td ${hex([90, 91, 92, 93, 94, 95, 96, 97])} Tj ET`], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>']] });
  const r = await fetchReference('https://docs.example.org/x.pdf', PDFPOL, { fetchImpl: serve(bad), resolve: pubIp });
  assert.equal(r.code, 'ok'); assert.deepEqual(r.doc.sections, []); assert.equal(r.doc.quality.status, 'unreliable'); assert.deepEqual(r.doc.quality.unreliablePages, [1]);
});
test('F12 Fakten aus unzuverlässigem PDF-Text werden nie erzeugt (Seite 1 unlesbar), lesbare Fixture bleibt unverändert (46-Fakten-Pfad unberührt)', () => {
  const def = JSON.parse(readFileSync(new URL('../../catalogs/examples/gmm-600-facts.v2.catalog.json', import.meta.url), 'utf8')); const H = 'https://www.gmm.example';
  const bad = build({ pages: [`BT /F1 12 Tf 10 100 Td ${hex([90, 91, 92, 93])} Tj ET`], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>']] });
  const u = extractFacts(def, { url: `${H}/ergebnisse/2026/lauf-01.pdf`, source: 'gmm-feed', pdf: bad }); assert.equal(u.facts.length, 0); assert.ok(u.issues.some((i) => i.includes('pdf_page_unreliable')));
  const ok = extractFacts(def, { url: `${H}/ergebnisse/2026/lauf-01.pdf`, source: 'gmm-feed', pdf: readFileSync(new URL('./fixtures/gmm/text.pdf', import.meta.url)) }); assert.equal(ok.facts.length, 2);
});
test('F13 Fallback-Adapter: nur bei schlechter Qualität und nur wenn besser; OCR ausschließlich für Bild-PDFs; Standard: keiner', () => {
  const bad = build({ pages: [`BT /F1 12 Tf 10 100 Td ${hex([90, 91, 92, 93])} Tj ET`], fonts: { F1: 5 }, extra: [[5, '<< /Type /Font /Subtype /Type0 /Encoding /Identity-H /DescendantFonts [6 0 R] >>'], [6, '<< /Type /Font /Subtype /CIDFontType2 >>']] });
  assert.equal(parsePdf(bad).quality.status, 'unreliable'); // ohne Fallback bleibt es dabei
  try {
    registerFallback({ name: 'stub-ocr', kind: 'ocr', run: () => ({ pages: [{ n: 1, text: 'OCR Text darf hier nie benutzt werden' }] }) }); assert.equal(parsePdf(bad).quality.status, 'unreliable', 'OCR nicht für textbasierte PDFs');
    registerFallback({ name: 'stub-text', kind: 'text', run: () => ({ pages: [{ n: 1, text: 'Reglement Klasse 600 gültig ab 2027' }] }) }); const r = parsePdf(bad);
    assert.equal(r.quality.status, 'good'); assert.equal(r.quality.adapter, 'fallback:stub-text'); assert.ok(r.warnings.includes('fallback:stub-text'));
    clearFallbacks(); registerFallback({ name: 'schlechter', kind: 'text', run: () => ({ pages: [{ n: 1, text: '\u0001\u0002\u0003' }] }) }); assert.equal(parsePdf(bad).quality.status, 'unreliable', 'schlechteres Ergebnis wird nie übernommen');
    clearFallbacks(); registerFallback({ name: 'ocr', kind: 'ocr', run: () => ({ pages: [{ n: 1, text: 'Gescanntes Reglement Klasse 600 gültig' }] }) });
    const sc = parsePdf(readFileSync(new URL('./fixtures/gmm/scanned.pdf', import.meta.url))); assert.equal(sc.quality.adapter, 'fallback:ocr'); assert.ok(sc.text.includes('Gescanntes'));
  } finally { clearFallbacks(); }
});
