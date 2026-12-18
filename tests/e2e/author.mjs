// E2E der lokalen Autoren-App: Schlüssel, Backup-Zwang, Editor-Roundtrip, Verschlüsselung im Speicher, kein Netzwerk.
import { chromium, firefox, webkit } from 'playwright-core';


import zlib from 'node:zlib';
function crc32(buf) { let c, crc = ~0; for (const b of buf) { c = (crc ^ b) & 0xff; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; crc = (crc >>> 8) ^ c; } return ~crc >>> 0; }
function chunk(type, data) { const t = Buffer.from(type); const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const crc = Buffer.alloc(4); crc.writeUInt32BE(crc32(Buffer.concat([t, data]))); return Buffer.concat([len, t, data, crc]); }
function pngWithText(w, h) { // gültiges PNG mit tEXt-Metadaten (simulierte Kamera-/GPS-Angaben)
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const row = Buffer.concat([Buffer.from([0]), Buffer.alloc(w * 3, 180)]);
  const raw = Buffer.concat(Array.from({ length: h }, () => row));
  return Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'), chunk('IHDR', ihdr), chunk('tEXt', Buffer.from('Comment\0GPS 52.5200 N 13.4050 E GEHEIM-ORT')), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}

const BASE = process.argv[2] || 'http://127.0.0.1:8780';
const PASS = 'test-passphrase-lokal-1';
let failed = 0;
const external = [], errors = [];
let lastErr = 0;
const ok = (c, m) => { if (errors.length > lastErr) { console.log('  ! Fehler vor: ' + m + ' -> ' + errors.slice(lastErr).join(' | ').slice(0,200)); lastErr = errors.length; } console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };

const BROWSER = process.env.BROWSER || 'edge';
const browser = await ({ edge: () => chromium.launch({ channel: 'msedge' }), chromium: () => chromium.launch(), firefox: () => firefox.launch(), webkit: () => webkit.launch() })[BROWSER]();
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: true });
const page = await ctx.newPage();

page.on('request', (r) => { if (!r.url().startsWith(BASE) && !r.url().startsWith('data:') && !r.url().startsWith('blob:')) external.push(r.url()); });
page.on('pageerror', (e) => errors.push(e.message + ' @ ' + (e.stack||'').split('\n')[1]));
page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });

await page.goto(BASE);
await page.locator('#create-form').waitFor();
ok(await page.locator('#create-form').isVisible(), 'Erststart zeigt Schlüsselanlage');

await page.fill('#p1', 'passwortpasswort'); await page.fill('#p2', 'passwortpasswort');
ok(/Noch nicht zulässig/.test(await page.locator('#p1-hint').innerText()), 'Passphrase-Hinweis zeigt sofort, dass ein vorhersehbares Muster nicht zulässig ist');
await page.click('#create-form button');
ok(/Passphrase: zu vorhersehbar|Passphrase: besteht nur/.test(await page.locator('#gate-msg').innerText()) && await page.locator('#backup').isHidden(), 'Schwache Passphrase legt keinen Schlüssel an');
await page.fill('#p1', 'pferd-batterie-heftklammer');
ok(/Stark/.test(await page.locator('#p1-hint').innerText()), 'Lange Wortfolge wird als stark angezeigt');
await page.fill('#p1', PASS); await page.fill('#p2', 'abweichend-12345');
await page.click('#create-form button');
ok(/stimmen nicht/.test(await page.locator('#gate-msg').innerText()), 'Abweichende Passphrase wird abgelehnt');
await page.fill('#p2', PASS);
await page.click('#create-form button');
await page.locator('#backup').waitFor({ timeout: 30000 });
ok(await page.locator('#backup-go').isDisabled(), 'Weiter bleibt ohne Sicherung gesperrt');
const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#backup-dl')]);
ok(dl.suggestedFilename() === 'blogsite-schluessel.age', 'Schlüsseldatei wird angeboten');
const keyFile = (await import('node:fs')).readFileSync(await dl.path());
ok(!keyFile.includes('AGE-SECRET-KEY'), 'Schlüsseldatei enthält keinen Klartext-Schlüssel');
ok(keyFile.subarray(0, 21).toString() === 'age-encryption.org/v1', 'Schlüsseldatei ist eine age-Datei');
await page.check('#backup-ok');
await page.click('#backup-go');
await page.locator('#app').waitFor({ timeout: 30000 });
ok(await page.locator('#app').isVisible(), 'Editor sichtbar nach Entsperren');

await page.fill('#f-title', 'Geheimer Testentwurf');
await page.fill('#f-topics', 'PHP, Sicherheit');
await page.locator('#wysiwyg .editor').click();
await page.keyboard.type('Vertraulicher Absatz mit Marker ZXQ-4711');
await page.keyboard.press('Control+A');
await page.click('[data-cmd="bold"]');
await page.click('[data-mode="source"]');
await page.waitForTimeout(300);
const src = await page.locator('#source .cm-content').innerText();
ok(src.includes('ZXQ-4711'), 'WYSIWYG-Text erscheint im Quelltext');
ok(src.includes('**'), 'Fett-Schaltfläche erzeugt Markdown **');
await page.locator('#source .cm-content').click();
await page.keyboard.press('Control+End');
await page.keyboard.type('\n\n## Quelltext-Abschnitt');
await page.click('[data-mode="wysiwyg"]');
await page.waitForTimeout(400);
ok((await page.locator('#wysiwyg .editor h2').innerText()).includes('Quelltext-Abschnitt'), 'Quelltext-Änderung erscheint visuell als Überschrift');
await page.click('[data-mode="split"]');
ok(await page.locator('#wysiwyg').isVisible() && await page.locator('#source').isVisible(), 'Geteilte Ansicht zeigt beides');
await page.click('[data-mode="preview"]');
ok((await page.locator('#wysiwyg .editor').getAttribute('contenteditable')) === 'false', 'Vorschau ist schreibgeschützt');
await page.click('[data-mode="wysiwyg"]');

await page.waitForFunction(() => document.querySelector('#save-state').textContent.includes('Verschlüsselt'), null, { timeout: 15000 });
const stored = await page.evaluate(() => new Promise((res) => {
  const r = indexedDB.open('blogsite-author');
  r.onsuccess = () => { const t = r.result.transaction(['drafts', 'vault']); const out = {}; t.objectStore('drafts').getAll().onsuccess = (e) => { out.drafts = e.target.result.map((d) => Array.from(new Uint8Array(d.cipher))); }; t.objectStore('vault').get('main').onsuccess = (e) => { out.vault = Array.from(new Uint8Array(e.target.result.wrapped)); }; t.oncomplete = () => res(out); };
}));
const asText = (a) => Buffer.from(a).toString('latin1');
ok(stored.drafts.length === 1 && !asText(stored.drafts[0]).includes('ZXQ-4711') && !asText(stored.drafts[0]).includes('Geheimer'), 'IndexedDB-Entwurf enthält weder Text noch Titel im Klartext');
ok(!asText(stored.vault).includes('AGE-SECRET-KEY'), 'IndexedDB-Schlüssel ist passphrase-verschlüsselt');

page.once('dialog', (d) => d.dismiss());
await page.click('#export-md');
const [enc] = await Promise.all([page.waitForEvent('download'), page.click('#export-age')]);
ok(enc.suggestedFilename().endsWith('.md.age'), 'Verschlüsselter Export liefert .md.age');
ok(!(await import('node:fs')).readFileSync(await enc.path()).includes('ZXQ-4711'), 'Verschlüsselter Export enthält keinen Klartext');

const [up] = await Promise.all([page.waitForEvent('download'), page.click('#export-upload')]);
ok(/^entwurf-[0-9A-Z]{26}\.age$/.test(up.suggestedFilename()), 'Upload-Datei hat neutralen Namen (entwurf-ID.age, ohne Titel)');
const upBytes = (await import('node:fs')).readFileSync(await up.path());
ok(upBytes.subarray(0, 21).toString() === 'age-encryption.org/v1' && !upBytes.includes('ZXQ-4711'), 'Upload-Datei ist ein age-Chiffrat ohne Klartext');

// --- Bilder ---
const png = pngWithText(40, 30);
ok(png.includes('GEHEIM-ORT'), 'Testbild enthält Metadaten (Ausgangslage)');
await page.click('#wysiwyg .editor');
await page.click('[data-cmd="image"]', { trial: false }).catch(() => {});
await page.locator('#image-file').setInputFiles({ name: 'urlaub.png', mimeType: 'image/png', buffer: png });
await page.locator('#media-dialog[open]').waitFor();
await page.click('#media-ok');
ok((await page.locator('#m-alt:invalid').count()) === 1 && (await page.locator('#m-creator:invalid').count()) === 1 && (await page.locator('#m-license:invalid').count()) === 1, 'Dialog verlangt Alt-Text, Urheber und Lizenz');
await page.fill('#m-alt', 'Graue Fläche als Testbild'); await page.fill('#m-caption', 'Unterschrift'); await page.fill('#m-creator', 'Erika Muster'); await page.fill('#m-license', 'CC BY 4.0'); await page.fill('#m-source', 'https://example.com/foto');
await page.click('#media-ok');
await page.locator('#media-dialog').waitFor({ state: 'hidden', timeout: 15000 });
await page.waitForTimeout(400);
const imgSrc = await page.locator('#wysiwyg .editor img[data-path]').first().getAttribute('src');
ok(imgSrc?.startsWith('blob:'), 'Bild wird im visuellen Editor angezeigt (lokale Blob-URL)');
ok(await page.locator('#wysiwyg .editor img[data-path]').first().evaluate((i) => i.naturalWidth > 0), 'Bild lädt im Editor');
// --- Bildangaben nachträglich bearbeiten ---
await page.waitForTimeout(500);
const hash0 = await page.inputValue('#f-hash');
await page.click('#media-summary');
ok(/Bilder \(1\)/.test(await page.textContent('#media-summary')) && /Erika Muster · CC BY 4.0 · im Text 1×/.test(await page.textContent('#media-list')), 'Bilderliste zeigt Angaben und Verwendung');
await page.click('#media-list button:has-text("Bearbeiten")');
await page.locator('#media-dialog[open]').waitFor();
ok((await page.inputValue('#m-alt')) === 'Graue Fläche als Testbild' && (await page.inputValue('#m-creator')) === 'Erika Muster', 'Bearbeiten-Dialog ist vorbefüllt');
await page.fill('#m-license', '');
await page.click('#media-ok');
ok(await page.locator('#m-license:invalid').count() === 1, 'Pflichtfelder gelten auch beim Bearbeiten');
await page.fill('#m-license', 'javascript:alert(1)'); await page.fill('#m-source', 'javascript:alert(1)');
await page.click('#media-ok');
ok(/nur https/.test(await page.textContent('#media-msg')), 'Unsichere Quelle wird abgelehnt');
await page.fill('#m-source', 'https://example.com/foto'); await page.fill('#m-license', 'CC BY-SA 4.0'); await page.fill('#m-alt', 'Geänderter Alternativtext');
await page.click('#media-ok');
await page.locator('#media-dialog').waitFor({ state: 'hidden' });
await page.waitForTimeout(600);
ok(await page.locator('#wysiwyg .editor img[data-path]').first().getAttribute('alt') === 'Geänderter Alternativtext', 'Alternativtext ist im Editor aktualisiert');
ok((await page.inputValue('#f-hash')) !== hash0, 'Prüfsumme ändert sich nach Änderung der Bildangaben');
ok(/CC BY-SA 4\.0/.test(await page.textContent('#media-list')) && await page.locator('#wysiwyg .editor img[data-path]').first().evaluate((i) => i.naturalWidth > 0), 'Liste aktualisiert, Bild weiterhin sichtbar');
await page.click('#media-list button:has-text("Bearbeiten")');
await page.locator('#media-dialog[open]').waitFor();
await page.fill('#m-alt', 'Graue Fläche als Testbild'); await page.fill('#m-license', 'CC BY 4.0');
await page.click('#media-ok');
await page.locator('#media-dialog').waitFor({ state: 'hidden' });
await page.waitForTimeout(600);
ok((await page.inputValue('#f-hash')) === hash0, 'Rückänderung stellt die ursprüngliche Prüfsumme wieder her');
// --- Videolink ---
await page.click('[data-cmd="video"]');
await page.locator('#video-dialog[open]').waitFor();
await page.fill('#v-url', 'http://www.youtube.com/watch?v=dQw4w9WgXcQ');
ok(/Nur https/.test(await page.locator('#video-hint').innerText()), 'Video-Dialog weist http ab');
await page.fill('#v-url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');
ok(/Erkannt: YouTube/.test(await page.locator('#video-hint').innerText()), 'Video-Dialog erkennt YouTube');
await page.fill('#v-title', 'Demo-Video zum Thema');
await page.click('#video-form button[type=submit]');
await page.locator('#video-dialog').waitFor({ state: 'hidden' });
await page.waitForTimeout(300);
await page.click('[data-mode="source"]'); await page.waitForTimeout(300);
ok(/\[Demo-Video zum Thema\]\(https:\/\/www\.youtube\.com\/watch\?v=dQw4w9WgXcQ\)/.test(await page.locator('#source .cm-content').innerText()), 'Videolink steht als eigener Markdown-Link im Text');
const src2 = await page.locator('#source .cm-content').innerText();
ok(/!\[Graue Fläche als Testbild\]\(media\/[0-9a-f]{64}\.png\)/.test(src2), 'Markdown enthält portablen Medienverweis media/<sha>.png');
await page.click('[data-mode="wysiwyg"]'); await page.waitForTimeout(300);
await page.waitForFunction(() => /^[0-9a-f]{64}$/.test(document.querySelector('#f-hash').value));
await page.waitForTimeout(500);
const hashShown = await page.locator('#f-hash').inputValue();
ok(/^[0-9a-f]{64}$/.test(hashShown), 'Prüfsumme wird angezeigt');
page.once('dialog', (d) => d.accept());
const [pkg] = await Promise.all([page.waitForEvent('download'), page.click('#export-package')]);
const pkgBytes = (await import('node:fs')).readFileSync(await pkg.path());
ok(pkg.suggestedFilename().endsWith('.json'), 'Mit Bildern entsteht ein Paket mit Medien (.json)');
const bundle = JSON.parse(pkgBytes.toString());
ok(bundle.v === 1 && bundle.media.length === 1, 'Paket enthält genau ein Bild');
const outImg = Buffer.from(bundle.media[0].data, 'base64');
ok(!outImg.includes('GEHEIM-ORT') && !outImg.includes('tEXt'), 'Metadaten wurden aus dem Bild entfernt');
ok((await import('node:crypto')).createHash('sha256').update(outImg).digest('hex') === bundle.media[0].sha256 && bundle.media[0].path === `media/${bundle.media[0].sha256}.png`, 'Medienpfad entspricht dem SHA-256 des bereinigten Bildes');
ok(/slug: geheimer-testentwurf/.test(bundle.markdown) && /title: "?Geheimer Testentwurf"?/.test(bundle.markdown), 'Paket enthält Titel und automatischen Slug');
(await import('node:fs')).mkdirSync('out', { recursive: true });

// ZIP-/HTML-Export und Re-Import
page.once('dialog', (d) => d.accept());
const [zdl] = await Promise.all([page.waitForEvent('download'), page.click('#export-zip')]);
const zbytes = (await import('node:fs')).readFileSync(await zdl.path());
ok(zdl.suggestedFilename().endsWith('.zip') && zbytes.subarray(0, 2).toString() === 'PK', 'ZIP-Export liefert ein ZIP');
ok(zbytes.includes('artikel.md') && zbytes.includes('media.json') && zbytes.includes(bundle.media[0].path), 'ZIP enthält artikel.md, media.json und das Bild');
page.once('dialog', (d) => d.accept());
const [hdl] = await Promise.all([page.waitForEvent('download'), page.click('#export-html')]);
const html = (await import('node:fs')).readFileSync(await hdl.path(), 'utf8');
ok(/<img src="data:image\/png;base64,/.test(html) && /Content-Security-Policy/.test(html) && !/<script|onerror|onclick|https?:\/\/[^"' ]*\.(png|jpg)/i.test(html), 'HTML-Export ist eigenständig: Bild als data:-URI, CSP, keine Skripte');
ok(html.includes('ZXQ-4711'), 'HTML-Export enthält den Artikeltext');
(await import('node:fs')).writeFileSync('out/export.zip', zbytes);
await page.locator('#import-file').setInputFiles('out/export.zip');
ok(await page.locator('#f-title').inputValue() === 'Geheimer Testentwurf' && (await page.locator('#wysiwyg .editor').innerText()).includes('ZXQ-4711'), 'ZIP-Import stellt Titel und Text wieder her');
ok(await page.locator('#wysiwyg .editor img[data-path]').count() === 1, 'ZIP-Import stellt das Bild wieder her');

// --- Bild entfernen ---
const hashMit = await page.inputValue('#f-hash');
if (!(await page.locator('#media-panel').evaluate((d) => d.open))) await page.click('#media-summary');
page.once('dialog', (d) => d.dismiss());
await page.click('#media-list button:has-text("Entfernen")');
await page.waitForTimeout(300);
ok(await page.locator('#wysiwyg .editor img[data-path]').count() === 1 && /Bilder \(1\)/.test(await page.textContent('#media-summary')), 'Entfernen abbrechen lässt Bild und Verweis unverändert');
page.once('dialog', (d) => { ok(/1 Stelle im Text entfernt/.test(d.message()), 'Rückfrage nennt die Anzahl der Verweise im Text'); d.accept(); });
await page.click('#media-list button:has-text("Entfernen")');
await page.waitForTimeout(800);
ok(await page.locator('#wysiwyg .editor img[data-path]').count() === 0 && /Bilder \(0\)/.test(await page.textContent('#media-summary')) && (await page.textContent('#media-list')) === '', 'Entfernen löscht Bild, Verweis im Editor und Listeneintrag');
await page.click('[data-mode="source"]'); await page.waitForTimeout(300);
ok(!/media\/[0-9a-f]{64}/.test(await page.locator('#source .cm-content').innerText()) && (await page.locator('#source .cm-content').innerText()).includes('ZXQ-4711'), 'Markdown enthält keinen Medienverweis mehr, der Text bleibt');
await page.click('[data-mode="wysiwyg"]'); await page.waitForTimeout(500);
ok((await page.inputValue('#f-hash')) !== hashMit, 'Prüfsumme ändert sich nach dem Entfernen');
page.once('dialog', (d) => d.accept());
const [pkg2] = await Promise.all([page.waitForEvent('download'), page.click('#export-package')]);
ok(pkg2.suggestedFilename().endsWith('.md'), 'Ohne Bilder entsteht wieder ein reines Markdown-Paket');

(await import('node:fs')).writeFileSync('out/paket.json', pkgBytes);
(await import('node:fs')).writeFileSync('out/paket.sha256', hashShown);

await page.click('#lock');
await page.locator('#unlock-form').waitFor();
ok((await page.locator('#wysiwyg').innerHTML()) === '' && (await page.locator('#f-title').inputValue()) === '', 'Sperren leert Editor und Felder');
await page.fill('#p0', 'falsche-passphrase!');
await page.click('#unlock-form button[type=submit]');
await page.waitForFunction(() => /falsch/.test(document.querySelector('#gate-msg').textContent), null, { timeout: 30000 });
ok(true, 'Falsche Passphrase wird abgelehnt');
await page.fill('#p0', PASS);
await page.click('#unlock-form button[type=submit]');
await page.locator('#app').waitFor({ timeout: 30000 });
await page.waitForFunction(() => document.querySelector('#f-title').value === 'Geheimer Testentwurf', null, { timeout: 15000 });
ok(true, 'Entwurf nach erneutem Entsperren vorhanden');
await page.waitForTimeout(500);
ok((await page.locator('#wysiwyg .editor').innerText()).includes('ZXQ-4711'), 'Text nach Entsperren wiederhergestellt');
ok(/Bilder \(0\)/.test(await page.textContent('#media-summary')), 'Entferntes Bild bleibt nach dem Entsperren entfernt');

// Passphrase ändern
const NEWPASS = 'neue-passphrase-lokal-42-xq';
await page.click('#key-menu > summary'); await page.click('#change-pass');
await page.fill('#pc-old', 'falsche-passphrase!'); await page.fill('#pc-new', NEWPASS); await page.fill('#pc-new2', NEWPASS);
await page.click('#pc-ok');
await page.waitForFunction(() => /falsch/.test(document.querySelector('#pc-msg').textContent), null, { timeout: 30000 });
ok(await page.locator('#pass-dialog').evaluate((d) => d.open), 'Falsche alte Passphrase: Dialog bleibt offen mit Meldung');
await page.fill('#pc-old', PASS); await page.fill('#pc-new', 'passwortpasswort'); await page.fill('#pc-new2', 'passwortpasswort');
await page.click('#pc-ok');
await page.waitForFunction(() => /Passphrase:/.test(document.querySelector('#pc-msg').textContent), null, { timeout: 30000 });
ok(true, 'Zu schwache neue Passphrase wird abgelehnt');
await page.fill('#pc-old', PASS); await page.fill('#pc-new', NEWPASS); await page.fill('#pc-new2', NEWPASS);
const [kd] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), page.click('#pc-ok')]);
ok(kd.suggestedFilename() === 'blogsite-schluessel.age', 'Neue Schlüsseldatei wird zum Sichern geladen');
await page.waitForFunction(() => !document.querySelector('#pass-dialog').open);
await page.click('#lock'); await page.locator('#unlock-form').waitFor();
await page.fill('#p0', PASS); await page.click('#unlock-form button[type=submit]');
await page.waitForFunction(() => /falsch/.test(document.querySelector('#gate-msg').textContent), null, { timeout: 30000 });
ok(true, 'Alte Passphrase entsperrt nach der Änderung nicht mehr');
await page.fill('#p0', NEWPASS); await page.click('#unlock-form button[type=submit]');
await page.locator('#app').waitFor({ timeout: 30000 });
await page.waitForFunction(() => document.querySelector('#f-title').value === 'Geheimer Testentwurf', null, { timeout: 15000 });
await page.waitForTimeout(1500); ok(true, 'Neue Passphrase entsperrt; bestehender Entwurf bleibt lesbar');

// Schlüsselrotation
const ROTPASS = 'rotierte-passphrase-lokal-77-zq';
const idbVault = () => page.evaluate(() => new Promise((res) => { const r = indexedDB.open('blogsite-author'); r.onsuccess = () => { const g = r.result.transaction('vault').objectStore('vault').get('main'); g.onsuccess = () => { r.result.close(); res(g.result.recipient); }; }; }));
const recBefore = await idbVault();
await page.click('#key-menu > summary'); await page.click('#rotate-key');
ok(await page.locator('#rc-go').isDisabled(), 'Rotieren erst nach Sicherung der alten Schlüsseldatei möglich');
const [od] = await Promise.all([page.waitForEvent('download'), page.click('#rot-backup')]);
ok(od.suggestedFilename() === 'blogsite-schluessel-alt.age', 'Alte Schlüsseldatei wird zum Sichern geladen');
await page.check('#rot-ok');
await page.fill('#rc-old', NEWPASS); await page.fill('#rc-new', NEWPASS); await page.fill('#rc-new2', NEWPASS);
await page.click('#rc-go');
await page.waitForFunction(() => /unterscheiden/.test(document.querySelector('#rc-msg').textContent), null, { timeout: 30000 });
ok(await idbVault() === recBefore, 'Gleiche Passphrase wird abgelehnt, Schlüssel unverändert');
await page.fill('#rc-old', NEWPASS); await page.fill('#rc-new', ROTPASS); await page.fill('#rc-new2', ROTPASS);
const [nd] = await Promise.all([page.waitForEvent('download', { timeout: 60000 }), page.click('#rc-go')]);
ok(nd.suggestedFilename() === 'blogsite-schluessel.age', 'Neue Schlüsseldatei wird geladen');
await page.waitForFunction(() => !document.querySelector('#rot-dialog').open);
const recAfter = await idbVault();
ok(recAfter && recAfter !== recBefore && /^age1/.test(recAfter), 'Neuer öffentlicher Schlüssel gespeichert');
await page.waitForFunction(() => document.querySelector('#rot-text').textContent.length > 0, null, { timeout: 30000 });
ok(/Schlüssel rotiert \(\d+ Entwürfe neu verschlüsselt/.test(await page.textContent('#rot-text')), 'Rotation meldet neu verschlüsselte Entwürfe');
ok((await page.inputValue('#f-title')) === 'Geheimer Testentwurf', 'Aktueller Entwurf nach Rotation unverändert geöffnet');
await page.click('#lock'); await page.locator('#unlock-form').waitFor();
await page.fill('#p0', NEWPASS); await page.click('#unlock-form button[type=submit]');
await page.waitForFunction(() => /falsch/.test(document.querySelector('#gate-msg').textContent), null, { timeout: 30000 });
ok(true, 'Vorherige Passphrase entsperrt nach der Rotation nicht mehr');
await page.fill('#p0', ROTPASS); await page.click('#unlock-form button[type=submit]');
await page.locator('#app').waitFor({ timeout: 30000 });
await page.waitForFunction(() => document.querySelector('#f-title').value === 'Geheimer Testentwurf', null, { timeout: 15000 });
await page.waitForFunction(() => document.querySelector('#wysiwyg .editor')?.textContent.includes('ZXQ-4711'), null, { timeout: 15000 }).catch(() => {});
// Metadatenleiste einklappen
const edTopOpen = await page.evaluate(() => document.querySelector('#wysiwyg .editor').getBoundingClientRect().top);
await page.click('#meta-toggle');
ok(await page.locator('#meta-fields').isHidden() && (await page.getAttribute('#meta-toggle', 'aria-expanded')) === 'false', 'Metadatenleiste lässt sich einklappen');
ok((await page.textContent('#meta-brief')).includes('Geheimer Testentwurf'), 'Eingeklappt zeigt die Leiste den Titel');
const edTopCollapsed = await page.evaluate(() => document.querySelector('#wysiwyg .editor').getBoundingClientRect().top);
ok(edTopCollapsed < edTopOpen - 80, 'Eingeklappt gewinnt der Editor Platz (' + Math.round(edTopOpen) + ' → ' + Math.round(edTopCollapsed) + ' px)');
ok(!(await page.evaluate(() => Object.keys(localStorage).some((k) => /Geheimer|ZXQ/.test(k + localStorage.getItem(k))))), 'Lokale Einstellung enthält keine Inhalte');
await page.reload(); await page.locator('#unlock-form').waitFor(); await page.fill('#p0', ROTPASS); await page.click('#unlock-form button[type=submit]'); await page.locator('#app').waitFor({ timeout: 30000 });
await page.waitForFunction(() => document.querySelector('#f-title').value === 'Geheimer Testentwurf', null, { timeout: 15000 });
ok(await page.locator('#meta-fields').isHidden(), 'Eingeklappter Zustand bleibt nach Neuladen erhalten');
await page.click('#meta-toggle');
ok(await page.locator('#meta-fields').isVisible() && await page.locator('#f-title').isVisible(), 'Ausklappen zeigt die Felder wieder');
const edTop = await page.evaluate(() => document.querySelector('#wysiwyg .editor').getBoundingClientRect().top);
ok(edTop < 900 - 150, 'Editor ist bei 1440x900 ohne Scrollen sichtbar (Oberkante ' + Math.round(edTop) + ' px)');
ok((await page.locator('#wysiwyg .editor').innerText()).includes('ZXQ-4711'), 'Mit neuem Schlüssel entsperrt: Entwurfstext lesbar');

await page.locator('#wysiwyg .editor').click();
for (const c of ['italic', 'strike', 'h3', 'ul', 'ol', 'quote', 'codeblock', 'table', 'hr', 'undo', 'redo']) { await page.click(`[data-cmd="${c}"]`); }
ok(true, 'Alle Formatierungs-Schaltflächen laufen ohne Fehler');

ok(external.length === 0, 'Keine externen Netzwerkanfragen' + (external.length ? ': ' + external.join(', ') : ''));
ok(errors.length === 0, 'Keine Konsolenfehler' + (errors.length ? ': ' + errors.slice(0, 3).join(' | ') : ''));
await page.screenshot({ path: 'out/author.png' });
await browser.close();
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
