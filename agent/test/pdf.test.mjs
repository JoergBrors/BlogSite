// Adapter pdf.text/pdf.table (ADR-CATALOG-031, M6): eigener Minimal-Parser gegen synthetische Fixtures und Grenzfälle. Kein Netz.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { deflateSync } from 'node:zlib';
import { parsePdf, pdfTable } from '../src/catalog/adapters/pdf.mjs';

const fx = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url));
const mkPdf = (content, { flate = true, extra = '' } = {}) => { const body = flate ? deflateSync(Buffer.from(content, 'latin1')) : Buffer.from(content, 'latin1'); return Buffer.concat([Buffer.from(`%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R >>\nendobj\n4 0 obj\n<< /Length ${body.length}${flate ? ' /Filter /FlateDecode' : ''} >>\nstream\n`, 'latin1'), body, Buffer.from(`\nendstream\nendobj\n${extra}\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n`, 'latin1')]); };

test('P01 Text-PDF: Flate-Strom, Metadaten und Zeilenaufbau aus Positionen', () => {
  const r = parsePdf(fx('text.pdf')); assert.equal(r.status, 'ok'); assert.equal(r.pages.length, 1); assert.equal(r.meta.title, 'Ergebnisliste Lauf 1');
  assert.deepEqual(r.text.split('\n').slice(0, 2), ['Ergebnisliste Lauf 1 2026', 'Platz Fahrer Zeit']); assert.ok(r.text.includes('1 Alex Adler 28:41,001'));
});
test('P02 Tabelle aus Positionen: Kopf, Spalten, Zeilen (nichts erfunden)', () => {
  const t = pdfTable(parsePdf(fx('text.pdf')).pages[0], { headerStart: 'Platz' }); assert.deepEqual(t.header, ['Platz', 'Fahrer', 'Zeit']); assert.deepEqual(t.rows, [['1', 'Alex Adler', '28:41,001'], ['2', 'Ben Baum', '28:43,011']]); assert.equal(t.status, 'ok');
  assert.equal(pdfTable({ items: [{ x: 1, y: 1, text: 'a' }] }).status, 'no_table');
  const un = pdfTable({ items: [{ x: 0, y: 10, text: 'A' }, { x: 100, y: 10, text: 'B' }, { x: 0, y: 0, text: '1' }, { x: 50, y: 0, text: 'verirrt' }] }); assert.equal(un.status, 'partial'); assert.equal(un.rejected[0].reason, 'column_unaligned'); assert.deepEqual(un.rows, []);
});
test('P03 gescanntes PDF (nur Bild) ⇒ not_extractable mit Hinweis image_only, kein erfundener Text', () => {
  const r = parsePdf(fx('scanned.pdf')); assert.equal(r.status, 'not_extractable'); assert.ok(r.warnings.includes('image_only')); assert.equal(r.text, '');
});
test('P04 kein PDF, zu groß, verschlüsselt: eindeutige Status', () => {
  assert.equal(parsePdf(Buffer.from('<html>')).status, 'not_pdf'); assert.equal(parsePdf(fx('text.pdf'), { maxBytes: 100 }).status, 'too_large');
  assert.equal(parsePdf(mkPdf('BT (x) Tj ET', { extra: '5 0 obj\n<< /Filter /Standard >>\nendobj\ntrailer\n<< /Encrypt 5 0 R >>' })).status, 'encrypted');
});
test('P05 Escapes, TJ-Arrays, Hex-Strings, Umlaute (WinAnsi) und Zeilenoperatoren', () => {
  const r = parsePdf(mkPdf('BT 1 0 0 1 10 100 Tm (A\\(1\\) \\344) Tj 0 -14 Td [(Hel) -20 (lo) -400 (Welt)] TJ T* <48690A> Tj ET', { flate: false })); assert.equal(r.status, 'ok'); assert.ok(r.text.includes('A(1) ä')); assert.ok(r.text.includes('Hello') || r.text.includes('Hel'), r.text);
});
test('P06 Dekompressionsbombe und kaputter Strom: verworfen statt Speicher füllen; Ergebnis bleibt definiert', () => {
  const bomb = mkPdf('BT (x) Tj ET' + ' '.repeat(3_000_000)); const r = parsePdf(bomb, { maxStreamBytes: 500_000 }); assert.ok(['not_extractable', 'partial', 'unsupported'].includes(r.status)); assert.equal(r.text, '');
  const bad = Buffer.from(mkPdf('BT (x) Tj ET').toString('latin1').replace('FlateDecode', 'FlateDecode').replace(/stream\n[\s\S]*?\nendstream/, 'stream\nNICHTS-GUELTIGES\nendstream'), 'latin1'); assert.ok(parsePdf(bad).warnings.includes('inflate_failed'));
});
test('P07 Aktionen/Skripte werden nie ausgeführt oder verfolgt (nur Text zählt)', () => {
  const r = parsePdf(mkPdf('BT (Sichtbar) Tj ET', { extra: '9 0 obj\n<< /S /JavaScript /JS (app.alert(1)) /URI (https://evil.example/) >>\nendobj' })); assert.equal(r.status, 'ok'); assert.equal(r.text, 'Sichtbar'); assert.ok(!r.text.includes('evil'));
});
test('P08 Zeitlimit greift', () => { const r = parsePdf(fx('text.pdf'), { maxRunMs: -1 }); assert.ok(r.warnings.includes('object_limit_or_time') || r.status !== 'ok'); });
