// Mapping, Normalisierung, Filter, CSV, OPML (ADR-CATALOG-003/011): nur synthetische, gekennzeichnete Eingaben.
// OPML-Semantik (festgelegt): OPML ist eine Liste von Feed-Adressen (Titel + https-xmlUrl/url) für Catalog-Import/-Export, KEIN Laufzeit-Quelltyp.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { getPath, parseCsv, parseOpml, parseSource, normalizeItem, applyFilters } from '../src/catalog/adapters.mjs';

const N = (item, map, src = {}) => normalizeItem(item, { trust: 'official', ...src }, map);

test('[synthetisch] Pfade: verschachtelt, Array-Index, fehlend, null, gefährliche Namen', () => {
  const o = { a: { b: [{ c: 'x' }, { c: 'y' }] }, n: null, z: 0, f: false };
  assert.equal(getPath(o, 'a.b[1].c'), 'y'); assert.equal(getPath(o, 'a.b.0.c'), 'x'); assert.equal(getPath(o, 'a.b[5].c'), undefined); assert.equal(getPath(o, 'n.x'), undefined); assert.equal(getPath(o, 'z'), 0); assert.equal(getPath(o, 'f'), false);
  for (const p of ['__proto__.x', 'constructor.name', 'a.constructor', 'a.__proto__', 'toString']) assert.equal(getPath(o, p), undefined, p);
  assert.equal(getPath({ 'a.b': 1 }, 'a.b'), undefined, 'Punkt im Schlüssel ist ein Trenner');
});
test('[synthetisch] Zuordnung: Alternativen a|b, Zahl/Boolean/0/false, Array → Liste, Objekt → leer, Kennzahlen attr: (höchstens 8)', () => {
  const r = N({ t: 'T', n: 7.5, z: 0, f: false, arr: ['a', 'b'], obj: { k: 1 }, e: '', alt: 'A' }, { title: 't', 'attr:num': 'n', 'attr:zero': 'z', 'attr:flag': 'f', 'attr:list': 'arr', 'attr:obj': 'obj', 'attr:first': 'e|alt|t', summary: 'obj' });
  assert.deepEqual(r.attributes, { num: '7.5', zero: '0', flag: 'false', list: 'a, b', first: 'A' }); assert.equal(r.summary, '', 'Objekt wird nicht als „[object Object]“ übernommen');
  const many = Object.fromEntries(Array.from({ length: 12 }, (_, i) => [`attr:k${i}`, 'v'])); assert.equal(Object.keys(N({ t: 'T', v: 1 }, { title: 't', ...Object.fromEntries(Object.keys(many).map((k) => [k, 'v'])) }).attributes).length, 8);
});
test('[synthetisch] Pflichtfeld Titel: ohne Titel kein Datensatz; ID-Rückfall auf Adresse/Titel; Adresse nur https', () => {
  assert.equal(N({ x: 1 }, { title: 'x2' }), null);
  assert.equal(N({ t: 'T', u: 'https://example.org/a' }, { title: 't', canonical_url: 'u' }).external_id, 'https://example.org/a');
  assert.equal(N({ t: 'T', u: 'http://example.org/a' }, { title: 't', canonical_url: 'u' }).canonical_url, '');
  assert.equal(N({ t: 'T', u: 'javascript:alert(1)' }, { title: 't', canonical_url: 'u' }).canonical_url, '');
  assert.equal(N({ t: 'T', u: 'https://exa mple.org/ä' }, { title: 't', canonical_url: 'u' }).canonical_url, '');
});
test('[synthetisch] Datumsformate: ISO, RFC 822, mit Zone, nur Datum → ISO-UTC; Unsinn, leer, Epoche als Zahl → null (kein erfundenes Datum)', () => {
  const d = (v) => N({ t: 'T', d: v }, { title: 't', published_at: 'd' }).published_at;
  assert.equal(d('2026-12-01T10:00:00Z'), '2026-12-01T10:00:00.000Z'); assert.equal(d('Tue, 01 Dec 2026 10:00:00 GMT'), '2026-12-01T10:00:00.000Z'); assert.equal(d('2026-12-01T12:00:00+02:00'), '2026-12-01T10:00:00.000Z'); assert.equal(d('2026-12-01'), '2026-12-01T00:00:00.000Z');
  for (const bad of ['gestern', '', '32.13.2026', 'null', undefined]) assert.equal(d(bad), null, String(bad));
  assert.equal(d('01.12.2026'), '2026-12-01T00:00:00.000Z', 'TT.MM.JJJJ ist tagesfolgend (F-27: war als 12. Januar gelesen)'); assert.equal(d('31.12.2026 14:30'), '2026-12-31T14:30:00.000Z'); assert.equal(d('31.02.2026'), null);
  assert.equal(d('12/01/2026'), null, 'mehrdeutig, nicht geraten'); assert.equal(d('2026-12-01 10:00:00'), '2026-12-01T10:00:00.000Z', 'ohne Zone als UTC, nicht als Ortszeit');
});
test('[synthetisch] HTML/Skripte in Titel und Zusammenfassung werden bereinigt; Steuerzeichen entfernt; Längen begrenzt', () => {
  const r = N({ t: 'A<script>alert(1)</script><b>B</b>\u0007\u0000', s: 'x'.repeat(9000) }, { title: 't', summary: 's' }); assert.equal(r.title, 'A B'); assert.equal(r.summary.length, 4000);
});
test('[synthetisch] Verweise: nur https, ohne Duplikate, höchstens 10; detectLinks aus der Zusammenfassung ohne angehängte Satzzeichen', () => {
  const refs = Array.from({ length: 15 }, (_, i) => ({ u: `https://example.org/${i}` })).concat([{ u: 'http://x.example/1' }, { u: 'https://example.org/1' }]);
  assert.equal(N({ t: 'T', r: refs }, { title: 't', references: 'r[].u' }).evidence.length, 10);
  const r = normalizeItem({ t: 'T', s: 'Siehe https://example.org/a. Und (https://example.org/b), fertig.' }, {}, { title: 't', summary: 's' }, { detectLinks: true }); assert.deepEqual(r.evidence, ['https://example.org/a', 'https://example.org/b']);
});
test('[synthetisch] Schema-Drift: fehlende Listenpfad → schema; Objekt statt Liste; doppelt kodiertes JSON; Nicht-JSON → format; Form (shape) folgt dem ersten Eintrag', () => {
  assert.throws(() => parseSource('json', '{"x":[]}', { items: 'data' }), { code: 'schema' }); assert.throws(() => parseSource('json', '{"data":{"a":1}}', { items: 'data' }), { code: 'schema' });
  assert.throws(() => parseSource('json', '<html>', {}), { code: 'format' }); assert.throws(() => parseSource('html', '<html>', {}), { code: 'unsupported' }); assert.throws(() => parseSource('opml', '<opml/>', {}), { code: 'unsupported' });
  assert.equal(parseSource('json', JSON.stringify('{"data":[{"a":1}]}'), { items: 'data' }).items.length, 1);
  assert.deepEqual(parseSource('json', '[{"b":1,"a":2},{"c":3}, 5, null]', {}).shape, ['a', 'b']);
  assert.equal(parseSource('json', '{"data":[{"a":1}],"extra":1}', { items: 'data' }).items.length, 1, 'neue Felder stören nicht');
  const before = N({ t: 'T', s: 'v' }, { title: 't', summary: 'neu.pfad' }); assert.equal(before.summary, '', 'umbenanntes Feld ergibt leer statt Fehler (Drift sichtbar über shape)');
});
test('[synthetisch] Filter: contains / not_contains / equals / Wort (Standard), Groß-/Kleinschreibung, mehrere UND, Sonderzeichen im Wert, unbekanntes Feld', () => {
  const rec = { title: 'Keycloak 26.4 Release', summary: 'Sicherheit', vendor: '' };
  const f = (op, field, value) => applyFilters(rec, [{ op, field, value }]);
  assert.equal(f('contains', 'title', 'keycloak'), true); assert.equal(f('contains', 'title', 'cloak'), true); assert.equal(f('not_contains', 'title', 'cloak'), false); assert.equal(f('equals', 'title', 'KEYCLOAK 26.4 RELEASE'), true); assert.equal(f('equals', 'title', 'Keycloak'), false);
  assert.equal(f('word', 'title', 'cloak'), false); assert.equal(f('word', 'title', 'Release'), true); assert.equal(f(undefined, 'title', '26.4'), true); assert.equal(f('word', 'title', '26+4'), false, 'Sonderzeichen werden nicht als Muster gedeutet');
  assert.equal(f('contains', 'nofield', 'x'), false); assert.equal(f('not_contains', 'nofield', 'x'), true); assert.equal(f('equals', 'vendor', ''), true);
  assert.equal(applyFilters(rec, [{ op: 'contains', field: 'title', value: 'key' }, { op: 'contains', field: 'summary', value: 'fehlt' }]), false); assert.equal(applyFilters(rec, []), true);
});
test('[synthetisch] Filter: regulärer Ausdruck im Wert wird nie ausgeführt (kein ReDoS), lange Eingaben bleiben schnell', () => {
  const t = Date.now(); applyFilters({ title: 'a'.repeat(50000) + '!' }, [{ op: 'word', field: 'title', value: '(a+)+$' }]); assert.ok(Date.now() - t < 500);
});

// ---- CSV ----
test('[synthetisch] CSV: BOM, CRLF/LF/CR, Anführungszeichen mit Komma/Zeilenumbruch/""-Maskierung, leere Zeilen, kurze/lange Zeilen, Kopfzeile getrimmt', () => {
  const csv = '\uFEFF id , title \r\n1,"Hallo, Welt"\r\n2,"Zeile\nzwei"\r\n\r\n3,"Er sagte ""Hi"""\r\n4\r\n5,a,überzählig\r\n';
  const r = parseCsv(csv); assert.deepEqual(r.map((x) => x.id), ['1', '2', '3', '4', '5']); assert.equal(r[0].title, 'Hallo, Welt'); assert.equal(r[1].title, 'Zeile\nzwei'); assert.equal(r[2].title, 'Er sagte "Hi"'); assert.equal(r[3].title, '', 'fehlende Spalte leer'); assert.equal(r[4].title, 'a', 'überzählige Spalte entfällt');
  assert.deepEqual(parseCsv('a,b\r1,2\r3,4').map((x) => x.a), ['1', '3']); assert.deepEqual(parseCsv(''), []); assert.deepEqual(parseCsv('nur,kopf'), []);
});
test('[synthetisch] CSV: Unicode, Zeilenobergrenze 5000, doppelte Spaltennamen (letzte gewinnt), Anführungszeichen mitten im Feld', () => {
  assert.equal(parseCsv('t\nÄÖÜ ß 日本').at(0).t, 'ÄÖÜ ß 日本');
  assert.equal(parseCsv('a\n' + Array.from({ length: 7000 }, (_, i) => i).join('\n')).length, 5000);
  assert.equal(parseCsv('a,a\n1,2')[0].a, '2');
  assert.throws(() => parseCsv('a,b\nx"y,z'), { code: 'format' }, 'Anführungszeichen mitten im Feld öffnet ein Zitat, das nie schließt: wird gemeldet (F-26)');
});
test('F-26: CSV-Trennzeichen Komma, Semikolon, Tab konfigurierbar', () => {
  assert.deepEqual(parseCsv('id;title\n1;Hallo', 5000, ';'), [{ id: '1', title: 'Hallo' }]);
  assert.deepEqual(parseCsv('id\ttitle\n1\tHallo', 5000, 'tab'), [{ id: '1', title: 'Hallo' }]);
  assert.deepEqual(parseCsv('id,title\n1,Hallo', 5000, ','), [{ id: '1', title: 'Hallo' }]);
  assert.equal(parseCsv('id;title\n1;"a;b"', 5000, ';')[0].title, 'a;b', 'Trennzeichen im Zitat bleibt Inhalt');
  assert.equal(parseCsv('id,title\n1,"a;b"', 5000, ',')[0].title, 'a;b');
  assert.equal(parseSource('csv', 'id;title\n1;Hallo', { delimiter: ';' }).items[0].title, 'Hallo', 'über die Quellenregel');
});
test('F-26: automatische Erkennung, mehrdeutig/unbekannt/ungültig wird gemeldet', () => {
  assert.equal(parseCsv('id;title;x\n1;a;b', 5000, 'auto')[0].title, 'a'); assert.equal(parseCsv('id\ttitle\n1\ta', 5000, 'auto')[0].title, 'a'); assert.equal(parseCsv('"a;b",c,d\n1,2,3', 5000, 'auto')[0].c, '2', 'Semikolon im Zitat zählt nicht');
  assert.throws(() => parseCsv('a,b;c\n1,2;3', 5000, 'auto'), { code: 'delimiter_ambiguous' });
  assert.throws(() => parseCsv('nurspalte\n1', 5000, 'auto'), { code: 'delimiter_unknown' });
  assert.throws(() => parseCsv('a,b\n1,2', 5000, '|'), { code: 'delimiter_invalid' });
  assert.throws(() => parseCsv('a,b\n1,2', 5000, '\t'), { code: 'delimiter_invalid' }, 'rohes Tab-Zeichen ist kein Wert; „tab“ verwenden');
  assert.throws(() => parseCsv('id;title\n1;Hallo'), { code: 'delimiter_mismatch' }, 'Standard Komma, Kopfzeile mit Semikolon: kein stilles Ergebnis mit einer Spalte');
  assert.throws(() => parseCsv('id\ttitle\n1\tHallo'), { code: 'delimiter_mismatch' });
  assert.throws(() => parseCsv('a,b\n"offen,2'), { code: 'format' });
  assert.throws(() => parseSource('csv', 'a;b\n1;2', { delimiter: 'x' }), { code: 'delimiter_invalid' });
});
test('[synthetisch] CSV → Datensätze über die Zuordnung; Spalten fehlen → null statt Fehler', () => {
  const { items } = parseSource('csv', 'id,name,link,date\n1,Eins,https://example.org/1,2026-12-01\n2,,https://example.org/2,x', {});
  const recs = items.map((i) => normalizeItem(i, { trust: 'community' }, { external_id: 'id', title: 'name', canonical_url: 'link', published_at: 'date' })); assert.equal(recs[0].published_at, '2026-12-01T00:00:00.000Z'); assert.equal(recs[1], null);
});

// ---- OPML ----
const OPML = (b) => `<?xml version="1.0" encoding="UTF-8"?><opml version="2.0"><head><title>t</title></head><body>${b}</body></opml>`;
test('[synthetisch] OPML: verschachtelte Ordner, text/title, xmlUrl/url, nur https, Titel-Rückfall auf Adresse', () => {
  const r = parseOpml(OPML('<outline text="Ordner"><outline text="A" xmlUrl="https://a.example/feed"/><outline title="B" text="x" xmlUrl="https://b.example/f"/><outline text="C" xmlUrl="http://c.example/f"/><outline xmlUrl="https://d.example/f"/><outline text="E" url="https://e.example/f"/></outline><outline text="Ohne Adresse"/>'));
  assert.deepEqual(r.map((x) => x.title), ['A', 'B', 'https://d.example/f', 'E']); assert.ok(r.every((x) => x.url.startsWith('https://')));
});
test('[synthetisch] OPML: Entitäten, Obergrenze 500, kaputtes XML wirft; DOCTYPE/externe Entität wird nicht aufgelöst (XXE)', () => {
  assert.equal(parseOpml(OPML('<outline text="A &amp; B" xmlUrl="https://a.example/f?x=1&amp;y=2"/>'))[0].url, 'https://a.example/f?x=1&y=2');
  assert.equal(parseOpml(OPML(Array.from({ length: 700 }, (_, i) => `<outline text="${i}" xmlUrl="https://h${i}.example/f"/>`).join(''))).length, 500);
  assert.throws(() => parseOpml('<opml><body><outline'));
  const xxe = '<?xml version="1.0"?><!DOCTYPE o [<!ENTITY x SYSTEM "file:///etc/passwd">]><opml><body><outline text="&x;" xmlUrl="https://a.example/f"/></body></opml>';
  let out; try { out = parseOpml(xxe); } catch { out = []; } assert.ok(!JSON.stringify(out).includes('root:'), 'Dateiinhalt nie eingebunden');
});
