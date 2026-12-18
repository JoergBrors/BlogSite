import test from 'node:test';
import assert from 'node:assert/strict';
import { deflateRawSync } from 'node:zlib';
import { createHash } from 'node:crypto';
import { writeZip, readZip, crc32 } from '../src/zip.js';
import { exportZip, importZip } from '../src/archive.js';
import { safeHref, serializeNode } from '../src/htmlexport.js';

const enc = new TextEncoder();
const png = Uint8Array.from([0x89, 0x50, 0x4e, 0x47, 1, 2, 3, 4]);
const sha = createHash('sha256').update(png).digest('hex');
const item = { path: `media/${sha}.png`, mime: 'image/png', sha256: sha, data: Buffer.from(png).toString('base64'), alt: 'Alt', caption: 'Bu', creator: 'Ich', license: 'CC0', source: '' };

test('ZIP: Schreiben und Lesen (stored) ist verlustfrei, CRC-Vektor', async () => {
  assert.equal(crc32(enc.encode('123456789')), 0xCBF43926);
  const m = await readZip(writeZip([{ name: 'a/b.txt', data: enc.encode('hallo') }]));
  assert.equal(new TextDecoder().decode(m.get('a/b.txt')), 'hallo');
});
test('ZIP: Pfadtraversal, absolute und Backslash-Namen werden abgelehnt', async () => {
  for (const n of ['../x', '/x', 'a/../b', 'a\\b', 'C:x', 'a//b']) assert.throws(() => writeZip([{ name: n, data: new Uint8Array(1) }]), /Ungültiger/);
  // Manipuliertes Archiv: Namen im Zentralverzeichnis und Lokalheader austauschen
  const z = writeZip([{ name: 'aa/b', data: enc.encode('x') }]);
  const s = Buffer.from(z).toString('latin1').replaceAll('aa/b', '../b');
  await assert.rejects(readZip(Buffer.from(s, 'latin1')), /Unzulässiger Pfad/);
});
test('ZIP: kaputte Prüfsumme und Abschneiden werden erkannt', async () => {
  const z = writeZip([{ name: 'a', data: enc.encode('hallo') }]);
  const bad = Buffer.from(z); bad[bad.indexOf('hallo')] ^= 1;
  await assert.rejects(readZip(bad), /Prüfsumme/);
  await assert.rejects(readZip(z.subarray(0, z.length - 5)), /ZIP/);
});
test('ZIP: deflate-Einträge werden gelesen, Zip-Bomben (größer als angegeben) abgelehnt', async () => {
  const data = enc.encode('abc'.repeat(1000)); const comp = deflateRawSync(data);
  const mk = (usize) => { const z = Buffer.from(writeZip([{ name: 'a', data: new Uint8Array(comp.length) }]));
    z.writeUInt16LE(8, 8); z.writeUInt32LE(crc32(data), 14); z.writeUInt32LE(comp.length, 18); z.writeUInt32LE(usize, 22); z.set(comp, 30 + 1);
    const cd = z.indexOf(Buffer.from([0x50, 0x4b, 1, 2])); z.writeUInt16LE(8, cd + 10); z.writeUInt32LE(crc32(data), cd + 16); z.writeUInt32LE(comp.length, cd + 20); z.writeUInt32LE(usize, cd + 24); return z; };
  assert.equal((await readZip(mk(data.length))).get('a').length, 3000);
  await assert.rejects(readZip(mk(100)), /größer|Prüfsumme/);
});
test('Archiv: Export/Import mit Bild, Hash und Metadaten bleiben erhalten', async () => {
  const b = await importZip(exportZip('# Hallo\n', [item]));
  assert.equal(b.markdown, '# Hallo\n'); assert.equal(b.media.length, 1); assert.equal(b.media[0].alt, 'Alt'); assert.equal(b.media[0].sha256, sha);
});
test('Archiv: fremde Einträge, falscher Hash und fehlende artikel.md werden abgelehnt', async () => {
  await assert.rejects(importZip(writeZip([{ name: 'x.md', data: enc.encode('x') }])), /artikel\.md/);
  await assert.rejects(importZip(writeZip([{ name: 'artikel.md', data: enc.encode('x') }, { name: 'evil.exe', data: enc.encode('x') }])), /Unerwartet/);
  const wrong = `media/${'0'.repeat(64)}.png`;
  await assert.rejects(importZip(writeZip([{ name: 'artikel.md', data: enc.encode('x') }, { name: 'media.json', data: enc.encode(JSON.stringify([{ path: wrong }])) }, { name: wrong, data: png }])), /Prüfsumme/);
});
test('HTML-Export: href nur http(s)', () => {
  assert.equal(safeHref('https://a.de/x'), 'https://a.de/x');
  for (const h of ['javascript:alert(1)', 'data:text/html,x', '/relativ', 'JaVaScRiPt:1']) assert.equal(safeHref(h), null);
});
