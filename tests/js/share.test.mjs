import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
const { fragment, sectionLink, quote, quoteWith, block } = createRequire(import.meta.url)('../../public/assets/js/share.js');

test('kurze Auswahl: ganzer Text, kodiert; Bindestrich, Komma und kaufmännisches Und werden maskiert', () => {
  assert.equal(fragment('Windows-Recovery, modular & sicher'), 'Windows%2DRecovery%2C%20modular%20%26%20sicher');
  assert.equal(fragment('Über Äpfel und Öl'), '%C3%9Cber%20%C3%84pfel%20und%20%C3%96l');
});
test('zu kurze Auswahl ergibt kein Fragment, der Link bleibt der Artikel', () => {
  assert.equal(fragment('zu kurz'), '');
  assert.equal(sectionLink('https://brors.org/blog/x', 'kurz'), 'https://brors.org/blog/x');
});
test('lange Auswahl: Anfang,Ende (je 5 Wörter)', () => {
  const t = Array.from({ length: 40 }, (_, i) => 'wort' + i).join(' ');
  assert.equal(fragment(t), 'wort0%20wort1%20wort2%20wort3%20wort4,wort35%20wort36%20wort37%20wort38%20wort39');
});
test('Auswahl über mehrere Blöcke: nur der erste Block (Fragmente passen nicht über Blockgrenzen)', () => {
  assert.equal(block('Erster Absatz hier\n\nZweiter Absatz'), 'Erster Absatz hier');
  assert.equal(fragment('Erster Absatz hier\n\nZweiter Absatz'), 'Erster%20Absatz%20hier');
});
test('Abschnittslink ersetzt einen vorhandenen Anker', () => {
  assert.equal(sectionLink('https://brors.org/blog/x#alt', 'Ein ganzer Satz'), 'https://brors.org/blog/x#:~:text=Ein%20ganzer%20Satz');
});
test('Zitat: Anführungszeichen, Titel, Link; sehr lange Zitate werden gekürzt', () => {
  const q = quote('Ein ganzer Satz', 'Titel', 'https://brors.org/blog/x');
  assert.equal(q, '„Ein ganzer Satz“ – Titel\nhttps://brors.org/blog/x#:~:text=Ein%20ganzer%20Satz');
  const long = quote(Array.from({ length: 300 }, () => 'wort').join(' '), 'T', 'https://brors.org/blog/x');
  assert.ok(long.split('\n')[0].length < 640 && long.includes(' …“'));
});
test('Zitat mit Kurzlink: derselbe Aufbau, der Link wird unverändert eingesetzt', () => {
  assert.equal(quoteWith('Ein ganzer Satz', 'Titel', 'https://brors.org/ab12cd34'), '„Ein ganzer Satz“ – Titel\nhttps://brors.org/ab12cd34');
});
