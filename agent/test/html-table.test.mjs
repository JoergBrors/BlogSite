// Adapter html.table (ADR-CATALOG-031, M5) gegen die synthetischen GMM-Fixtures. Kein Netz.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parseTables, extractTable, parseDecimal, parseDuration, parseDate, selectTable } from '../src/catalog/adapters/html-table.mjs';

const fx = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url), 'utf8');
const STAND = { select: { id: 'championship' }, locale: 'de', columns: [
  { name: 'rank', from: ['Platz'], type: 'integer', required: true }, { name: 'first', from: ['Fahrer Vorname'], type: 'string', required: true }, { name: 'last', from: ['Fahrer Nachname'], type: 'string', required: true },
  { name: 'number', from: ['Startnummer'], type: 'integer', required: true }, { name: 'bike', from: ['Motorrad'], type: 'string' }, { name: 'points', from: ['Punkte'], type: 'decimal', required: true }] };

test('E01 Meisterschaft: mehrzeiliger Kopf (rowspan/colspan) ergibt zusammengesetzte Spaltennamen', () => {
  const [t] = parseTables(fx('standings-2026.html')); assert.deepEqual(t.header, ['Platz', 'Fahrer Vorname', 'Fahrer Nachname', 'Startnummer', 'Motorrad', 'Punkte']); assert.equal(t.headerRows, 2);
});
test('E02 36 Zeilen gelesen: gültige typisiert (Dezimalkomma), defekte Zeile einzeln verworfen mit Grund und Herkunft', () => {
  const r = extractTable(fx('standings-2026.html'), STAND);
  assert.equal(r.counts.found, 37); assert.equal(r.counts.valid, 36); assert.equal(r.counts.invalid, 1); assert.equal(r.status, 'partial');
  assert.equal(r.rows[0].values.points, 250.5); assert.equal(r.rows[0].values.rank, 1); assert.equal(r.rows[0].values.last, 'Adler'); assert.equal(r.rows[0].provenance.row, 1);
  assert.ok(r.rejected[0].reason.length >= 1 && r.rejected[0].row > 0, 'Fehlerzeile mit Nummer und Grund'); assert.ok(r.rows.every((x) => x.provenance.tableId === 'championship'));
});
test('E03 Gasttabelle getrennt: Auswahl per id verhindert Vermischung; Rookie-Wertung eigene Tabelle', () => {
  const tabs = parseTables(fx('standings-2026.html')); assert.ok(tabs.length >= 2, 'Meisterschaft und separate Gasttabelle');
  assert.equal(selectTable(tabs, { id: 'championship' }).table.id, 'championship'); assert.notEqual(selectTable(tabs, { index: 1 }).table.id, 'championship');
  const rk = extractTable(fx('rookie-2026.html'), { ...STAND, select: { class: 'rookies' } }); assert.equal(rk.counts.valid, 10); assert.equal(rk.status, 'ok');
});
test('E04 Historie: je Saison eine Tabelle, Auswahl über Überschrift', () => {
  const r = extractTable(fx('history.html'), { select: { heading: 'Saison 2013' }, columns: [{ name: 'rank', from: ['Platz'], type: 'integer', required: true }, { name: 'rider', from: ['Fahrer'], required: true }, { name: 'points', from: ['Punkte'], type: 'integer', required: true }] });
  assert.equal(r.status, 'ok'); assert.ok(r.rows.length >= 1); assert.equal(r.table.heading, 'Saison 2013'); assert.equal(parseTables(fx('history.html')).length, 14);
});
test('E05 fehlende Pflichtspalte ⇒ no_columns (kein Raten); keine Tabelle ⇒ no_table', () => {
  assert.equal(extractTable(fx('standings-2026.html'), { select: { id: 'championship' }, columns: [{ name: 'x', from: ['Gibt es nicht'], required: true }] }).status, 'no_columns');
  assert.equal(extractTable('<p>nichts</p>', STAND).status, 'no_table'); assert.equal(extractTable(fx('standings-2026.html'), { select: { id: 'nope' }, columns: [] }).status, 'no_table');
});
test('E06 Zahlen-/Datums-/Dauerformate: Locale-sicher, Mehrdeutiges ist Fehler statt Raten', () => {
  assert.equal(parseDecimal('250,5').value, 250.5); assert.equal(parseDecimal('1.234,5').value, 1234.5); assert.equal(parseDecimal('1,234.5').value, 1234.5); assert.equal(parseDecimal('12.5').value, 12.5);
  assert.equal(parseDecimal('1.234').error, 'ambiguous_number'); assert.equal(parseDecimal('1.234', 'de').value, 1234); assert.equal(parseDecimal('abc').error, 'not_a_number');
  assert.equal(parseDuration('28:41,001').value, 1721001); assert.equal(parseDuration('1:02:03.5').value, 3723500); assert.equal(parseDuration('99').error, 'not_a_duration');
  assert.equal(parseDate('31.12.2026').date, '2026-12-31'); assert.equal(parseDate('2026-02-30').error, 'invalid_date'); assert.equal(parseDate('heute').error, 'not_a_date');
});
test('E07 Grenzen: zu große Tabelle wird gekürzt und gemeldet; HTML-Entities und Skripte stören nicht', () => {
  const big = `<table id="b"><tr><th>n</th></tr>${'<tr><td>1</td></tr>'.repeat(50)}</table>`; const r = extractTable(big, { select: { id: 'b' }, columns: [{ name: 'n', type: 'integer', required: true }], maxRows: 10 });
  assert.equal(r.rows.length, 10); assert.ok(r.issues.includes('truncated_rows'));
  const t = parseTables('<script>var x="<table>"</script><table><tr><th>A &amp; B</th></tr><tr><td>&auml;&#252;</td></tr></table>'); assert.equal(t.length, 1); assert.equal(t[0].header[0], 'A & B'); assert.equal(t[0].rows[0][0], 'äü');
});
