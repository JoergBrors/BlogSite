import test from 'node:test';
import assert from 'node:assert/strict';
import { parse, serialize, slugify } from '../src/frontmatter.js';
import { canonical, manifestHash, manifestHashWithMedia, buildBundle, parseBundle, usedMediaPaths } from '../src/manifest.js';
import { parseVideo } from '../src/video.js';
import { validateMeta, updateAltInMarkdown, removeFromMarkdown, referenceCount, applyMeta } from '../src/mediameta.js';
import { keyboardInset, keyboardOpen } from '../src/keyboard.js';
import { checkPassphrase, effectiveCharacters } from '../src/passphrase.js';
import { createVault, unlockVault, changePassphrase, rotateVault, encryptTo } from '../src/vault.js';

test('Frontmatter-Roundtrip erhält Felder und unbekannte Schlüssel', () => {
  const src = '---\ntitle: "Mit: Doppelpunkt"\nslug: test-artikel\narea: recherche\ntopics:\n  - "PHP"\n  - "Sicherheit"\nsources:\n  - "Quelle | https://example.com"\nai_generated: true\ncustom_key: wert\nnested:\n  a: 1\n---\n# Text\n\nAbsatz\n';
  const { meta, body } = parse(src);
  assert.equal(meta.title, 'Mit: Doppelpunkt');
  assert.deepEqual(meta.topics, ['PHP', 'Sicherheit']);
  assert.equal(meta.ai_generated, true);
  assert.match(meta.extra, /custom_key: wert/);
  assert.match(meta.extra, /nested:/);
  const out = serialize(meta, body);
  const again = parse(out);
  assert.deepEqual(again.meta, meta);
  assert.equal(again.body, body);
});

test('Ohne Frontmatter bleibt der Text unverändert; offenes Frontmatter wird abgelehnt', () => {
  assert.equal(parse('# Nur Text\n').body, '# Nur Text\n');
  assert.throws(() => parse('---\ntitle: x\nkein Ende'), /nicht abgeschlossen/);
});

test('slugify', () => {
  assert.equal(slugify('Größe & Übung: Test!'), 'grosse-ubung-test');
  assert.equal(slugify('***'), 'artikel');
});

test('age: Roundtrip, falsche Passphrase und fremder Schlüssel scheitern (SEC-T07)', async () => {
  const a = await createVault('korrekte-pass-phrase');
  const b = await createVault('andere-pass-phrase!');
  await assert.rejects(unlockVault(a.wrappedIdentity, 'falsche-passphrase!'), /Passphrase falsch/);
  const va = await unlockVault(a.wrappedIdentity, 'korrekte-pass-phrase');
  const vb = await unlockVault(b.wrappedIdentity, 'andere-pass-phrase!');
  const c = await va.encrypt('Geheimer Entwurf 🔒');
  assert.equal(await va.decryptText(c), 'Geheimer Entwurf 🔒');
  await assert.rejects(vb.decryptText(c));
  assert.ok(!Buffer.from(c).includes('Geheimer'), 'Chiffrat enthält keinen Klartext');
});

test('Schlüsseldatei enthält keinen Klartext-Schlüssel; zu kurze Passphrase wird abgelehnt', async () => {
  const v = await createVault('korrekte-pass-phrase');
  assert.ok(!Buffer.from(v.wrappedIdentity).includes('AGE-SECRET-KEY'));
  await assert.rejects(createVault('kurz'), /mindestens/);
});

test('encryptTo akzeptiert nur öffentliche Schlüssel', async () => {
  await assert.rejects(encryptTo('AGE-SECRET-KEY-1ABC', 'x'));
  const v = await createVault('korrekte-pass-phrase');
  const u = await unlockVault(v.wrappedIdentity, 'korrekte-pass-phrase');
  const c = await encryptTo(v.recipient, 'hallo');
  assert.equal(await u.decryptText(c), 'hallo');
});

test('Manifest-Hash: gleicher Vektor wie PHP, stabil bei Zeilenenden und BOM', async () => {
  assert.equal(await manifestHash('Hallo Welt\r\n'), 'f950375066d74787f31cbd8f9f91c71819357cad243fb9d4a0d9ef4fa76709e0');
  assert.equal(await manifestHash('a\r\nb\r\n\r\n'), await manifestHash('a\nb'));
  assert.equal(await manifestHash('\uFEFFa\n'), await manifestHash('a\n'));
  assert.notEqual(await manifestHash('a\n'), await manifestHash('a \n'));
  assert.equal(canonical('x'), 'x\n');
});

test('age: Verschlüsselung für zusätzliche Empfänger (Reviewer) und Ablehnung ungültiger Schlüssel', async () => {
  const a = await createVault('korrekte-pass-phrase');
  const r = await createVault('reviewer-pass-phrase');
  const va = await unlockVault(a.wrappedIdentity, 'korrekte-pass-phrase');
  const vr = await unlockVault(r.wrappedIdentity, 'reviewer-pass-phrase');
  const c = await va.encrypt('Zur Prüfung', [r.recipient]);
  assert.equal(await va.decryptText(c), 'Zur Prüfung');
  assert.equal(await vr.decryptText(c), 'Zur Prüfung');
  await assert.rejects(va.encrypt('x', ['AGE-SECRET-KEY-1ABC']), /Ungültiger/);
});

test('Manifest mit Medien: gleicher Vektor wie PHP (MediaTest) und Bindung der Metadaten', async () => {
  const m = { path: 'media/' + 'a'.repeat(64) + '.png', sha256: 'a'.repeat(64), alt: 'Größe "x" / ü', caption: '', creator: 'A', license: 'CC0', source: '' };
  const h = await manifestHashWithMedia('Text\n', [m]);
  assert.equal(h, '60ea64a5c1f6f16f7d1872f675cd63ae0776b09aa4c60396527d265ecd94f3cb');
  assert.equal(await manifestHashWithMedia('Text\r\n', []), await manifestHash('Text\n'));
  for (const k of ['alt', 'caption', 'creator', 'license', 'source']) assert.notEqual(await manifestHashWithMedia('Text\n', [{ ...m, [k]: 'x' }]), h, k);
});

test('Paket: Roundtrip und Ablehnung manipulierter Bilddaten', async () => {
  const bytes = Buffer.from('89504e470d0a1a0a' + '00'.repeat(30), 'hex');
  const sha = (await import('node:crypto')).createHash('sha256').update(bytes).digest('hex');
  const m = { path: `media/${sha}.png`, mime: 'image/png', sha256: sha, data: bytes.toString('base64'), alt: 'a', caption: '', creator: 'c', license: 'l', source: '' };
  const p = await parseBundle(buildBundle('![a](' + m.path + ')', [m]));
  assert.equal(p.media.length, 1);
  assert.deepEqual(usedMediaPaths(p.markdown), [m.path]);
  await assert.rejects(parseBundle(buildBundle('x', [{ ...m, data: Buffer.from('anders').toString('base64') }])), /Prüfsumme/);
  await assert.rejects(parseBundle(buildBundle('x', [{ ...m, path: 'media/../x.png' }])), /Medienpfad/);
  await assert.rejects(parseBundle('{"v":2}'), /Paketformat/);
});

test('Videolinks: gleiche Vektoren wie PHP (VideoTest)', () => {
  const valid = {
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ': ['youtube', 'dQw4w9WgXcQ', 0],
    'https://youtube.com/watch?v=dQw4w9WgXcQ&t=90s': ['youtube', 'dQw4w9WgXcQ', 90],
    'https://youtu.be/dQw4w9WgXcQ?start=12': ['youtube', 'dQw4w9WgXcQ', 12],
    'https://www.youtube.com/embed/dQw4w9WgXcQ': ['youtube', 'dQw4w9WgXcQ', 0],
    'https://www.youtube.com/shorts/dQw4w9WgXcQ': ['youtube', 'dQw4w9WgXcQ', 0],
    'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ': ['youtube', 'dQw4w9WgXcQ', 0],
    'https://vimeo.com/76979871': ['vimeo', '76979871', 0],
    'https://player.vimeo.com/video/76979871': ['vimeo', '76979871', 0],
  };
  for (const [url, [provider, id, start]] of Object.entries(valid)) assert.deepEqual(parseVideo(url), { provider, id, start }, url);
  for (const bad of ['http://www.youtube.com/watch?v=dQw4w9WgXcQ', 'javascript:alert(1)', 'https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ', 'https://evil.example/https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://user:pw@www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=kurz', 'https://www.youtube.com/watch?v=\"><script>', 'https://youtu.be/dQw4w9WgXcQ/extra', 'https://vimeo.com/abc', 'https://vimeo.com/123', 'https://web.microsoftstream.com/video/11111111-2222-3333-4444-555555555555', 'https://example.com/video.mp4', '']) assert.equal(parseVideo(bad), null, bad);
});

const P = 'media/' + 'a'.repeat(64) + '.png';
test('Bildangaben: Pflichtfelder, Längen, unsichere Quellen', () => {
  const ok = validateMeta({ alt: ' Graue Fläche ', creator: 'Ich', license: 'CC BY 4.0', source: 'https://example.org/x', caption: '' });
  assert.equal(ok.ok, true); assert.equal(ok.value.alt, 'Graue Fläche');
  assert.equal(validateMeta({ alt: '', creator: 'a', license: 'b' }).ok, false);
  assert.equal(validateMeta({ alt: 'a', creator: 'a', license: 'b', source: 'javascript:alert(1)' }).ok, false);
  assert.equal(validateMeta({ alt: 'a', creator: 'a', license: 'b', source: 'http://x' }).ok, false);
  assert.equal(validateMeta({ alt: 'a', creator: 'a', license: 'b', source: 'Eigenes Foto, Berlin' }).ok, true);
  assert.equal(validateMeta({ alt: 'x'.repeat(201), creator: 'a', license: 'b' }).ok, false);
  assert.equal(validateMeta({ alt: 'a\nb', creator: 'a', license: 'b' }).value.alt, 'a b');
});
test('Bildangaben: Alternativtext im Markdown aktualisieren, Verweise zählen und entfernen', () => {
  const md = `Text\n\n![alt alt](${P})\n\nMehr\n\n![zweites](${P})\n\n![anderes](media/${'b'.repeat(64)}.png)\n`;
  assert.equal(referenceCount(md, P), 2);
  const u = updateAltInMarkdown(md, P, 'Neu [x] \\ ]');
  assert.equal(referenceCount(u, P), 2);
  assert.equal((u.match(/^!\[[^\]\\]*\]\(media\/a{64}\.png\)$/gm) || []).length, 2, 'Klammern und Rückstriche im Alt-Text brechen den Verweis nicht');
  assert.ok(!u.includes('alt alt') && u.includes('![anderes]'), 'andere Bilder bleiben unberührt');
  const r = removeFromMarkdown(md, P);
  assert.equal(referenceCount(r, P), 0); assert.ok(r.includes('![anderes]') && !/\n{3,}/.test(r));
});
test('Bildangaben: nur das passende Bild wird geändert, Bytes und Pfad bleiben', () => {
  const media = [{ path: P, sha256: 'a'.repeat(64), data: 'AAAA', alt: 'alt' }, { path: 'media/' + 'b'.repeat(64) + '.png', alt: 'b' }];
  const out = applyMeta(media, P, { alt: 'neu', creator: 'c' });
  assert.deepEqual([out[0].alt, out[0].creator, out[0].data, out[0].path, out[1].alt], ['neu', 'c', 'AAAA', P, 'b']);
  assert.deepEqual(applyMeta(media, 'media/x', { alt: 'q' }), media);
});

test('Passphrase: Mindestlänge, Muster und Empfehlung', () => {
  const bad = ['kurz', '12345678901234', 'aaaaaaaaaaaaaaaa', 'abababababababab', 'passwortpasswort', 'Passwort12345!!', 'qwertzqwertz123', 'abcdefghijklmnop', 'ääääääääääääääää', '            ', 'WillkommenAdmin2026'];
  for (const p of bad) assert.equal(checkPassphrase(p).ok, false, p);
  assert.match(checkPassphrase('kurz').errors[0], /mindestens 12/);
  assert.equal(checkPassphrase('korrekte-pass-phrase').ok, true);
  assert.equal(checkPassphrase('Restore-Übung-Passphrase-2026').ok, true);
  assert.equal(checkPassphrase('test-passphrase-lokal-1').ok, true);
  assert.equal(checkPassphrase('zwoelf-zeich').level, 'ausreichend');
  assert.equal(checkPassphrase('sechzehn-zeichen!').level, 'gut');
  assert.equal(checkPassphrase('pferd-batterie-heftklammer-korrekt').level, 'stark');
  assert.equal(checkPassphrase('ein sehr langer satz aus vielen woertern').level, 'stark', 'Leerzeichen erlaubt');
  assert.ok(effectiveCharacters('Passwort-1234-xyzabcd-aaaa').length < 12);
  assert.equal(checkPassphrase(12345).ok, false);
});
test('Passphrase: createVault erzwingt die Regeln', async () => {
  await assert.rejects(createVault('passwortpasswort'), /vorhersehbar|Muster/);
  await assert.rejects(createVault('kurz'), /mindestens 12/);
  await createVault('pferd-batterie-heftklammer');
});

test('Passphrase ändern: gleicher Schlüssel, alte Chiffrate lesbar, alte Passphrase ungültig', async () => {
  const v = await createVault('korrekte-pass-phrase');
  const u = await unlockVault(v.wrappedIdentity, 'korrekte-pass-phrase');
  const cipher = await u.encrypt('geheim');
  const n = await changePassphrase(v.wrappedIdentity, 'korrekte-pass-phrase', 'neue-lange-pass-phrase-7');
  assert.equal(n.recipient, v.recipient);
  assert.ok(!Buffer.from(n.wrappedIdentity).includes('AGE-SECRET-KEY'));
  await assert.rejects(unlockVault(n.wrappedIdentity, 'korrekte-pass-phrase'), /Passphrase falsch/);
  const u2 = await unlockVault(n.wrappedIdentity, 'neue-lange-pass-phrase-7');
  assert.equal(await u2.decryptText(cipher), 'geheim');
  await assert.rejects(changePassphrase(v.wrappedIdentity, 'falsche-passphrase!', 'neue-lange-pass-phrase-7'), /Passphrase falsch/);
  await assert.rejects(changePassphrase(v.wrappedIdentity, 'korrekte-pass-phrase', 'korrekte-pass-phrase'), /unterscheiden/);
  await assert.rejects(changePassphrase(v.wrappedIdentity, 'korrekte-pass-phrase', 'kurz'), /Passphrase:/);
});

test('Schlüsselrotation: neuer Schlüssel, Entwürfe neu verschlüsselt, alter Schlüssel liest sie nicht mehr', async () => {
  const v = await createVault('korrekte-pass-phrase');
  const u = await unlockVault(v.wrappedIdentity, 'korrekte-pass-phrase');
  const other = await createVault('fremde-pass-phrase-99');
  const o = await unlockVault(other.wrappedIdentity, 'fremde-pass-phrase-99');
  const drafts = [{ id: 'A', cipher: await u.encrypt('eins') }, { id: 'B', cipher: await u.encrypt('zwei') }, { id: 'X', cipher: await o.encrypt('fremd') }];
  const r = await rotateVault(v.wrappedIdentity, 'korrekte-pass-phrase', 'neue-lange-pass-phrase-7', drafts);
  assert.notEqual(r.recipient, v.recipient);
  assert.equal(r.oldRecipient, v.recipient);
  assert.deepEqual(r.skipped, ['X']);
  assert.equal(r.ciphers.length, 2);
  const n = await unlockVault(r.wrappedIdentity, 'neue-lange-pass-phrase-7');
  assert.equal(await n.decryptText(r.ciphers[0].cipher), 'eins');
  assert.equal(await n.decryptText(r.ciphers[1].cipher), 'zwei');
  await assert.rejects(u.decryptText(r.ciphers[0].cipher));
  assert.ok(!Buffer.from(r.wrappedIdentity).includes('AGE-SECRET-KEY'));
  await assert.rejects(rotateVault(v.wrappedIdentity, 'falsche-passphrase!', 'neue-lange-pass-phrase-7', drafts), /Passphrase falsch/);
  await assert.rejects(rotateVault(v.wrappedIdentity, 'korrekte-pass-phrase', 'korrekte-pass-phrase', drafts), /unterscheiden/);
  await assert.rejects(rotateVault(v.wrappedIdentity, 'korrekte-pass-phrase', 'passwortpasswort', drafts), /Passphrase:/);
});

test('Tastatur-Höhe aus Visual Viewport', () => {
  assert.equal(keyboardInset(800, null), 0);
  assert.equal(keyboardInset(800, { height: 800, offsetTop: 0 }), 0);
  assert.equal(keyboardInset(800, { height: 500, offsetTop: 0 }), 300);
  assert.equal(keyboardInset(800, { height: 500, offsetTop: 120 }), 180); // Seite ist gescrollt
  assert.equal(keyboardInset(800, { height: 900, offsetTop: 0 }), 0);     // nie negativ
  assert.equal(keyboardInset(800, { height: NaN, offsetTop: 0 }), 0);
  assert.ok(!keyboardOpen(70) && keyboardOpen(300));
});

test('Frontmatter: Sprache und Übersetzungsschlüssel bleiben erhalten (ADR-I18N-001)', async () => {
  const { parse, serialize } = await import('../src/frontmatter.js');
  const text = serialize({ title: 'Hello', slug: 'hello', lang: 'en', translation: 'greeting', area: 'blog', summary: '', topics: [], sources: [], ai_generated: false, extra: '' }, 'Body');
  assert.match(text, /^lang: en$/m);
  assert.match(text, /^translation: greeting$/m);
  const back = parse(text);
  assert.equal(back.meta.lang, 'en');
  assert.equal(back.meta.translation, 'greeting');
  assert.equal(parse('---\ntitle: x\nlang: fr\n---\nB').meta.lang, 'de'); // unbekannte Sprache fällt auf de zurück
  assert.equal(parse('---\ntitle: x\n---\nB').meta.lang, 'de');
});
