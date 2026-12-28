import { Editor, rootCtx, defaultValueCtx, editorViewOptionsCtx, editorViewCtx } from '@milkdown/kit/core';
import { commonmark, toggleStrongCommand, toggleEmphasisCommand, toggleInlineCodeCommand, wrapInHeadingCommand, wrapInBulletListCommand, wrapInOrderedListCommand, wrapInBlockquoteCommand, createCodeBlockCommand, insertHrCommand, imageSchema } from '@milkdown/kit/preset/commonmark';
import { gfm, toggleStrikethroughCommand, insertTableCommand } from '@milkdown/kit/preset/gfm';
import { history, undoCommand, redoCommand } from '@milkdown/kit/plugin/history';
import { listener, listenerCtx } from '@milkdown/kit/plugin/listener';
import { callCommand, replaceAll, $view } from '@milkdown/kit/utils';
import { EditorState } from '@codemirror/state';
import { EditorView, keymap } from '@codemirror/view';
import { markdown } from '@codemirror/lang-markdown';
import { defaultKeymap, history as cmHistory, historyKeymap } from '@codemirror/commands';
import { parse, serialize, slugify } from './frontmatter.js';
import { createVault, unlockVault, changePassphrase, rotateVault } from './vault.js';
import * as store from './store.js';
import { canonical, manifestHashWithMedia, buildBundle, parseBundle, usedMediaPaths, RECIPIENT_RE, MAX_MEDIA, MAX_MEDIA_TOTAL } from './manifest.js';
import { processImage } from './media.js';
import { checkPassphrase } from './passphrase.js';
import { validateMeta, updateAltInMarkdown, removeFromMarkdown, referenceCount, applyMeta } from './mediameta.js';
import { parseVideo, isHttps } from './video.js';
import { exportZip, importZip } from './archive.js';
import { buildHtml } from './htmlexport.js';
import { keyboardInset, keyboardOpen } from './keyboard.js';
import { download, safeName, checkImportSize, isAge } from './files.js';
import { Instances, idbInstances } from './connect.js';
if (!['127.0.0.1', 'localhost', '[::1]'].includes(location.hostname)) document.getElementById('hosted-note').hidden = false; // ADR-AUTHOR-APP-003: Hinweis in der gehosteten Variante

const $ = (s) => document.querySelector(s);
const show = (el, on) => { el.hidden = !on; };
let vault = null, wrapped = null, draft = null, mode = 'wysiwyg', milkdown = null, cm = null, saving = 0, syncing = false;

/* ---------- Entsperr-Bildschirm ---------- */
function gateMsg(t) { const m = $('#gate-msg'); m.textContent = t || ''; show(m, !!t); }
async function boot() {
  const v = await store.getVault();
  show($('#gate'), true);
  show($('#create-form'), !v);
  show($('#unlock-form'), !!v);
  wrapped = v?.wrapped || null;
}
$('#p1').addEventListener('input', () => { const v = $('#p1').value; $('#p1-hint').textContent = v ? checkPassphrase(v).hint : 'Empfehlung: mindestens 20 Zeichen oder 4 zufällige Wörter, die du nirgends sonst verwendest.'; });
$('#create-form').addEventListener('submit', async (e) => {
  e.preventDefault(); gateMsg('');
  if ($('#p1').value !== $('#p2').value) return gateMsg('Die Passphrasen stimmen nicht überein.');
  try {
    $('#create-form button').disabled = true; gateMsg('Schlüssel wird erzeugt …');
    const v = await createVault($('#p1').value);
    wrapped = v.wrappedIdentity;
    await store.putVault({ wrapped, recipient: v.recipient });
    $('#recipient').textContent = v.recipient;
    show($('#create-form'), false); show($('#backup'), true); gateMsg('');
    $('#backup-dl').onclick = () => { download('blogsite-schluessel.age', wrapped); $('#backup-ok').disabled = false; };
    $('#backup-ok').onchange = (ev) => { $('#backup-go').disabled = !ev.target.checked; };
    $('#backup-go').onclick = async () => { const pass = $('#p1').value; $('#p1').value = $('#p2').value = ''; await unlock(pass); };
  } catch (err) { gateMsg(err.message); $('#create-form button').disabled = false; }
});
$('#unlock-form').addEventListener('submit', async (e) => { e.preventDefault(); const p = $('#p0').value; $('#p0').value = ''; await unlock(p); });
$('#restore-file').addEventListener('change', async (e) => {
  const f = e.target.files[0]; if (!f) return;
  try { checkImportSize(f); const b = new Uint8Array(await f.arrayBuffer()); if (!isAge(b)) throw new Error('Keine age-Datei'); wrapped = b; await store.putVault({ wrapped, recipient: '' }); gateMsg('Schlüsseldatei übernommen. Gib die Passphrase ein.'); }
  catch (err) { gateMsg(err.message); }
});
async function unlock(pass) {
  gateMsg('Entsperre … (kann einige Sekunden dauern)');
  try { vault = await unlockVault(wrapped, pass); } catch (err) { return gateMsg(err.message); }
  const v = await store.getVault(); if (v && !v.recipient) await store.putVault({ wrapped, recipient: vault.recipient });
  gateMsg(''); show($('#gate'), false); show($('#backup'), false);
  $('#app').inert = true; show($('#app'), true); // bis der erste Entwurf geladen ist nicht bedienbar: späte Initialisierung darf keine Eingaben überschreiben
  try {
    await initEditors(); await loadList();
    if (!cache.length) newDraft(); else await openDraft(cache[0].id);
  } finally { $('#app').inert = false; }
}
function lock() {
  vault = null; draft = null; clearTimeout(saving);
  milkdown?.destroy(); milkdown = null; cm?.destroy(); cm = null;
  $('#wysiwyg').replaceChildren(); $('#source').replaceChildren(); $('#draft-list').replaceChildren();
  for (const id of ['f-title', 'f-topics', 'f-summary', 'f-sources']) $('#' + id).value = '';
  show($('#app'), false); show($('#rot-state'), false); boot();
}
$('#lock').onclick = lock;
const rdlg = () => $('#rot-dialog');
const RC = ['rc-old', 'rc-new', 'rc-new2'];
function rotMsg(t) { const m = $('#rc-msg'); m.textContent = t || ''; show(m, !!t); }
$('#rot-dismiss').onclick = () => show($('#rot-state'), false);
$('#key-menu').addEventListener('click', (e) => { if (e.target.closest('button')) $('#key-menu').open = false; });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') $('#key-menu').open = false; });
$('#rotate-key').onclick = () => { for (const id of RC) $('#' + id).value = ''; $('#rc-hint').textContent = ''; $('#rot-ok').checked = false; $('#rot-ok').disabled = true; $('#rc-go').disabled = true; rotMsg(''); rdlg().showModal(); $('#rot-backup').focus(); };
$('#rc-cancel').onclick = () => { for (const id of RC) $('#' + id).value = ''; rdlg().close(); };
$('#rot-backup').onclick = () => { download('blogsite-schluessel-alt.age', wrapped); $('#rot-ok').disabled = false; };
$('#rot-ok').onchange = (ev) => { $('#rc-go').disabled = !ev.target.checked; };
$('#rc-new').addEventListener('input', () => { const v = $('#rc-new').value; $('#rc-hint').textContent = v ? checkPassphrase(v).hint : ''; });
$('#rot-form').addEventListener('submit', async (e) => {
  e.preventDefault(); rotMsg('');
  if ($('#rc-new').value !== $('#rc-new2').value) return rotMsg('Die neuen Passphrasen stimmen nicht überein.');
  const btn = $('#rc-go'); btn.disabled = true; $('#app').inert = true; rotMsg('Schlüssel wird erzeugt und Entwürfe werden neu verschlüsselt … (kann etwas dauern)');
  try {
    clearTimeout(saving); await save();
    const r = await rotateVault(wrapped, $('#rc-old').value, $('#rc-new').value, await store.listDrafts());
    await store.replaceVaultAndDrafts({ wrapped: r.wrappedIdentity, recipient: r.recipient }, r.ciphers);
    wrapped = r.wrappedIdentity; vault = await unlockVault(wrapped, $('#rc-new').value);
    for (const id of RC) $('#' + id).value = '';
    download('blogsite-schluessel.age', wrapped); rdlg().close();
    $('#rot-text').textContent = `Schlüssel rotiert (${r.ciphers.length} Entwürfe neu verschlüsselt${r.skipped.length ? ', ' + r.skipped.length + ' fremde unverändert' : ''}). Neuer öffentlicher Schlüssel: ${r.recipient}`; show($('#rot-state'), true);
    const keep = draft?.id; await loadList(); if (keep) await openDraft(keep);
  } catch (err) { rotMsg(err.message); btn.disabled = false; } finally { $('#app').inert = false; }
});
const pdlg = () => $('#pass-dialog');
function passMsg(t) { const m = $('#pc-msg'); m.textContent = t || ''; show(m, !!t); }
$('#change-pass').onclick = () => { for (const id of ['pc-old', 'pc-new', 'pc-new2']) $('#' + id).value = ''; $('#pc-hint').textContent = ''; passMsg(''); pdlg().showModal(); $('#pc-old').focus(); };
$('#pc-cancel').onclick = () => { for (const id of ['pc-old', 'pc-new', 'pc-new2']) $('#' + id).value = ''; pdlg().close(); };
$('#pc-new').addEventListener('input', () => { const v = $('#pc-new').value; $('#pc-hint').textContent = v ? checkPassphrase(v).hint : ''; });
$('#pass-form').addEventListener('submit', async (e) => {
  e.preventDefault(); passMsg('');
  if ($('#pc-new').value !== $('#pc-new2').value) return passMsg('Die neuen Passphrasen stimmen nicht überein.');
  const btn = $('#pc-ok'); btn.disabled = true; passMsg('Wird neu verpackt … (kann einige Sekunden dauern)');
  try {
    const r = await changePassphrase(wrapped, $('#pc-old').value, $('#pc-new').value);
    wrapped = r.wrappedIdentity; await store.putVault({ wrapped, recipient: r.recipient });
    for (const id of ['pc-old', 'pc-new', 'pc-new2']) $('#' + id).value = '';
    download('blogsite-schluessel.age', wrapped); pdlg().close();
    $('#save-state').textContent = 'Passphrase geändert. Neue Schlüsseldatei wurde geladen: bitte sicher ablegen.';
  } catch (err) { passMsg(err.message); } finally { btn.disabled = false; }
});

/* ---------- Entwürfe ---------- */
const now = () => new Date().toISOString();
const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(13)), (b) => b.toString(36).padStart(2, '0')).join('').slice(0, 26).toUpperCase();
let cache = [];
async function listDecrypted() {
  const out = [];
  for (const r of await store.listDrafts()) {
    try { const d = JSON.parse(await vault.decryptText(r.cipher)); out.push({ id: r.id, ...d }); } catch { /* Entwurf zu anderem Schlüssel: überspringen */ }
  }
  cache = out.sort((a, b) => (b.updated || '').localeCompare(a.updated || ''));
  return cache;
}
async function loadList() {
  const ul = $('#draft-list'); ul.replaceChildren();
  for (const d of await listDecrypted()) {
    const li = document.createElement('li'), b = document.createElement('button');
    b.type = 'button'; b.className = 'draft'; b.textContent = d.meta.title || 'Ohne Titel'; b.dataset.id = d.id;
    if (draft?.id === d.id) b.setAttribute('aria-current', 'true');
    b.onclick = () => openDraft(d.id);
    li.append(b); ul.append(li);
  }
}
function newDraft(meta = {}, body = '') {
  draft = { recipients: [], media: [], id: newId(), meta: { title: '', slug: '', lang: 'de', translation: '', area: 'blog', summary: '', topics: [], sources: [], ai_generated: false, extra: '', ...meta }, body, updated: now() };
  fillFields(); refreshMediaUrls(); setBody(body, true); queueSave(0);
}
async function openDraft(id) {
  const d = cache.find((x) => x.id === id) || (await listDecrypted()).find((x) => x.id === id);
  if (!d) return;
  draft = { id: d.id, meta: d.meta, body: d.body, updated: d.updated, recipients: d.recipients || [], media: d.media || [] };
  fillFields(); refreshMediaUrls(); setBody(draft.body, true); loadList();
}
function fillFields() {
  const m = draft.meta;
  $('#f-title').value = m.title; $('#f-slug').value = m.slug; $('#f-lang').value = m.lang || 'de'; $('#f-translation').value = m.translation || ''; $('#f-area').value = m.area; $('#f-topics').value = m.topics.join(', ');
  $('#f-summary').value = m.summary; $('#f-sources').value = m.sources.join('\n'); $('#f-ai').checked = !!m.ai_generated;
  $('#f-recipients').value = (draft.recipients || []).join('\n'); refreshHash(); metaBrief?.();
}
function readFields() {
  const m = draft.meta;
  m.title = $('#f-title').value.trim(); m.area = $('#f-area').value; m.summary = $('#f-summary').value.trim();
  m.topics = $('#f-topics').value.split(',').map((s) => s.trim()).filter(Boolean);
  m.sources = $('#f-sources').value.split('\n').map((s) => s.trim()).filter(Boolean);
  m.ai_generated = $('#f-ai').checked; m.slug = $('#f-slug').value.trim(); m.lang = $('#f-lang').value; m.translation = $('#f-translation').value.trim();
  draft.recipients = $('#f-recipients').value.split('\n').map((x) => x.trim()).filter(Boolean);
}
for (const id of ['f-title', 'f-slug', 'f-lang', 'f-translation', 'f-area', 'f-topics', 'f-summary', 'f-sources', 'f-ai', 'f-recipients']) $('#' + id).addEventListener('input', () => { if (draft) { readFields(); queueSave(); } });
$('#new-draft').onclick = () => { newDraft(); loadList(); };
let hashTimer = 0;
function refreshHash() { clearTimeout(hashTimer); hashTimer = setTimeout(async () => { if (draft) { const p = payload(); $('#f-hash').value = await manifestHashWithMedia(p.md, p.used); } }, 250); }
function queueSave(delay = 1500) {
  refreshHash(); renderMediaList();
  clearTimeout(saving); $('#save-state').textContent = 'Ungespeichert …';
  saving = setTimeout(save, delay);
}
async function save() {
  if (!vault || !draft) return;
  draft.updated = now();
  const cipher = await vault.encrypt(JSON.stringify({ meta: draft.meta, body: draft.body, updated: draft.updated, recipients: draft.recipients || [], media: draft.media || [] }));
  await store.putDraft({ id: draft.id, cipher }); // Metadaten nur im Chiffrat
  $('#save-state').textContent = 'Verschlüsselt gespeichert';
  await loadList();
}

/* ---------- Editoren ---------- */
function setBody(text, push) {
  draft.body = text;
  if (!push) return;
  syncing = true;
  try {
    milkdown?.action(replaceAll(text, true));
    if (cm && cm.state.doc.toString() !== text) cm.dispatch({ changes: { from: 0, to: cm.state.doc.length, insert: text } });
  } finally { syncing = false; }
}
/* ---------- Bilder ---------- */
const mediaUrls = new Map(); // media/<sha>.<ext> → blob-URL (nur lokal, für die Anzeige im Editor)
function refreshMediaUrls() {
  for (const u of mediaUrls.values()) URL.revokeObjectURL(u);
  mediaUrls.clear();
  for (const m of draft?.media || []) mediaUrls.set(m.path, URL.createObjectURL(new Blob([Uint8Array.from(atob(m.data), (c) => c.charCodeAt(0))], { type: m.mime })));
  renderMediaList();
}
/* Bilderliste: Angaben nachträglich bearbeiten, Bilder entfernen */
function renderMediaList() {
  const list = $('#media-list'); if (!list) return;
  const media = draft?.media || [];
  $('#media-summary').textContent = `Bilder (${media.length})`;
  list.replaceChildren(...media.map((m) => {
    const n = referenceCount(draft.body || '', m.path);
    const li = document.createElement('li');
    const img = document.createElement('img'); img.alt = ''; img.src = mediaUrls.get(m.path) || '';
    const txt = document.createElement('div');
    const t1 = document.createElement('strong'); t1.textContent = m.alt;
    const t2 = document.createElement('div'); t2.className = 'meta'; t2.textContent = `${m.creator} · ${m.license} · ${n ? 'im Text ' + n + '×' : 'nicht im Text (wird nicht exportiert)'}`;
    txt.append(t1, t2);
    const row = document.createElement('div'); row.className = 'row';
    const ed = document.createElement('button'); ed.type = 'button'; ed.className = 'tool'; ed.textContent = 'Bearbeiten'; ed.setAttribute('aria-label', 'Angaben zum Bild bearbeiten: ' + m.alt); ed.onclick = () => openMediaEdit(m.path);
    const rm = document.createElement('button'); rm.type = 'button'; rm.className = 'tool'; rm.textContent = 'Entfernen'; rm.setAttribute('aria-label', 'Bild entfernen: ' + m.alt); rm.onclick = () => removeMedia(m.path);
    row.append(ed, rm); li.append(img, txt, row); return li;
  }));
}
let editingPath = null;
function openMediaEdit(path) {
  const m = (draft.media || []).find((x) => x.path === path); if (!m) return;
  editingPath = path; pendingFile = null; show($('#media-msg'), false);
  $('#media-title').textContent = 'Bildangaben bearbeiten'; $('#media-ok').textContent = 'Speichern';
  $('#media-preview').src = mediaUrls.get(path) || '';
  for (const [id, k] of [['alt', 'alt'], ['caption', 'caption'], ['creator', 'creator'], ['license', 'license'], ['source', 'source']]) $('#m-' + id).value = m[k] || '';
  mdlg().showModal(); $('#m-alt').focus();
}
function saveMediaEdit() {
  const r = validateMeta({ alt: $('#m-alt').value, caption: $('#m-caption').value, creator: $('#m-creator').value, license: $('#m-license').value, source: $('#m-source').value });
  if (!r.ok) return showMediaMsg(r.error);
  draft.media = applyMeta(draft.media, editingPath, r.value);
  const md = updateAltInMarkdown(draft.body, editingPath, r.value.alt);
  if (md !== draft.body) setBody(md, true);
  editingPath = null; mdlg().close(); refreshMediaUrls(); queueSave();
}
function removeMedia(path) {
  const n = referenceCount(draft.body, path);
  if (!confirm(n ? `Das Bild wird auch an ${n} Stelle${n === 1 ? '' : 'n'} im Text entfernt. Fortfahren?` : 'Dieses Bild entfernen?')) return;
  draft.media = draft.media.filter((m) => m.path !== path);
  if (n) setBody(removeFromMarkdown(draft.body, path), true);
  refreshMediaUrls(); queueSave();
}
// Zeigt lokale Bildverweise im visuellen Editor an, ohne das Markdown zu verändern.
const mediaView = $view(imageSchema.node, () => (node) => {
  const img = document.createElement('img');
  const apply = (n) => { img.alt = n.attrs.alt || ''; img.src = mediaUrls.get(n.attrs.src) || ''; img.dataset.path = n.attrs.src; };
  apply(node);
  return { dom: img, update(n) { if (n.type !== node.type) return false; apply(n); return true; }, stopEvent: () => false, ignoreMutation: () => true };
});
let pendingFile = null;
const mdlg = () => $('#media-dialog');
function openMediaDialog(file) {
  if (!draft) return;
  if ((draft.media || []).length >= MAX_MEDIA) return alert('Höchstens ' + MAX_MEDIA + ' Bilder je Artikel.');
  pendingFile = file; editingPath = null; $('#media-form').reset(); show($('#media-msg'), false);
  $('#media-title').textContent = 'Bild einfügen'; $('#media-ok').textContent = 'Einfügen';
  $('#media-preview').src = URL.createObjectURL(file);
  mdlg().showModal(); $('#m-alt').focus();
}
async function insertImage() {
  const f = { alt: $('#m-alt').value.trim(), caption: $('#m-caption').value.trim(), creator: $('#m-creator').value.trim(), license: $('#m-license').value.trim(), source: $('#m-source').value.trim() };
  if (!f.alt || !f.creator || !f.license) return showMediaMsg('Alternativtext, Urheber und Lizenz sind Pflicht.');
  try {
    const img = await processImage(pendingFile);
    const total = (draft.media || []).reduce((n, m) => n + Math.ceil(m.data.length * 0.75), 0) + Math.ceil(img.data.length * 0.75);
    if (total > MAX_MEDIA_TOTAL) return showMediaMsg('Die Bilder des Artikels wären zusammen größer als 8 MB.');
    draft.media = [...(draft.media || []).filter((m) => m.path !== img.path), { ...img, ...f }];
    refreshMediaUrls();
    const alt = f.alt.replace(/[\[\]\\]/g, ' ');
    if (mode === 'source') { const pos = cm.state.selection.main.head; cm.dispatch({ changes: { from: pos, insert: `\n\n![${alt}](${img.path})\n\n` } }); }
    else milkdown.action((ctx) => { // als eigener Absatz nach dem aktuellen Block (Bildunterschrift und Urheber müssen immer anzeigbar sein)
      const view = ctx.get(editorViewCtx), { state } = view, { $from } = state.selection;
      const pos = $from.depth >= 1 ? $from.after(1) : state.doc.content.size;
      const node = state.schema.nodes.paragraph.create(null, state.schema.nodes.image.create({ src: img.path, alt, title: '' }));
      view.dispatch(state.tr.insert(pos, node).scrollIntoView());
    });
    mdlg().close(); URL.revokeObjectURL($('#media-preview').src); pendingFile = null; queueSave();
  } catch (err) { showMediaMsg(err.message); }
}
function showMediaMsg(t) { const m = $('#media-msg'); m.textContent = t; show(m, true); }
$('#media-form').addEventListener('submit', (e) => { e.preventDefault(); if (editingPath) saveMediaEdit(); else insertImage(); });
mdlg().addEventListener('close', () => { editingPath = null; });
$('#media-cancel').onclick = () => { mdlg().close(); pendingFile = null; editingPath = null; };
$('#image-file').addEventListener('change', (e) => { const f = e.target.files[0]; e.target.value = ''; if (f) openMediaDialog(f); });
const imageFrom = (dt) => [...(dt?.files || [])].find((f) => f.type.startsWith('image/') || /\.(jpe?g|png|webp|gif|svg|avif)$/i.test(f.name));
for (const id of ['wysiwyg', 'source']) {
  const el = $('#' + id);
  el.addEventListener('dragover', (e) => { if (imageFrom(e.dataTransfer) || [...(e.dataTransfer?.types || [])].includes('Files')) e.preventDefault(); });
  el.addEventListener('drop', (e) => { const f = imageFrom(e.dataTransfer); if (f) { e.preventDefault(); e.stopPropagation(); openMediaDialog(f); } });
  el.addEventListener('paste', (e) => { const f = imageFrom(e.clipboardData); if (f) { e.preventDefault(); e.stopPropagation(); openMediaDialog(f); } }, true);
}

/* ---------- Videolinks ---------- */
function openVideoDialog() { if (!draft) return; $('#video-form').reset(); $('#video-hint').textContent = ''; $('#video-dialog').showModal(); $('#v-url').focus(); }
$('#v-url').addEventListener('input', (e) => {
  const v = parseVideo(e.target.value);
  $('#video-hint').textContent = !e.target.value ? '' : v ? `Erkannt: ${v.provider === 'vimeo' ? 'Vimeo' : 'YouTube'}, wird als Zwei-Klick-Einbettung angezeigt.` : isHttps(e.target.value) ? 'Kein eingebetteter Anbieter: wird als normaler Link angezeigt.' : 'Nur https:// ist erlaubt.';
});
$('#video-form').addEventListener('submit', (e) => {
  e.preventDefault();
  const url = $('#v-url').value.trim(), title = $('#v-title').value.trim().replace(/[\[\]\\]/g, ' ');
  if (!isHttps(url) || !title) { $('#video-hint').textContent = 'Titel und eine https-Adresse sind Pflicht.'; return; }
  const href = new URL(url).href;
  if (mode === 'source') { const pos = cm.state.selection.main.head; cm.dispatch({ changes: { from: pos, insert: `\n\n[${title}](<${href}>)\n\n` } }); }
  else milkdown.action((ctx) => { // eigener Absatz, nur aus dem Link (so erkennt der Server ein Video)
    const view = ctx.get(editorViewCtx), { state } = view, { $from } = state.selection;
    const pos = $from.depth >= 1 ? $from.after(1) : state.doc.content.size;
    const text = state.schema.text(title, [state.schema.marks.link.create({ href, title: null })]);
    view.dispatch(state.tr.insert(pos, state.schema.nodes.paragraph.create(null, text)).scrollIntoView());
  });
  $('#video-dialog').close(); queueSave();
});
$('#video-cancel').onclick = () => $('#video-dialog').close();

async function initEditors() {
  cm = new EditorView({ parent: $('#source'), state: EditorState.create({ doc: '', extensions: [markdown(), cmHistory(), keymap.of([...defaultKeymap, ...historyKeymap]), EditorView.lineWrapping, EditorView.contentAttributes.of({ 'aria-label': 'Markdown-Quelltext' }), EditorView.updateListener.of((u) => { if (u.docChanged && !syncing && draft) { syncing = true; const t = u.state.doc.toString(); draft.body = t; try { milkdown?.action(replaceAll(t, true)); } finally { syncing = false; } queueSave(); } })] }) });
  milkdown = await Editor.make()
    .config((ctx) => {
      ctx.set(rootCtx, $('#wysiwyg'));
      ctx.set(defaultValueCtx, '');
      ctx.update(editorViewOptionsCtx, (o) => ({ ...o, attributes: { class: 'editor', 'aria-label': 'Artikeltext', spellcheck: 'true' } }));
      ctx.get(listenerCtx).markdownUpdated((_c, md) => { if (syncing || !draft) return; draft.body = md; syncing = true; try { if (cm.state.doc.toString() !== md) cm.dispatch({ changes: { from: 0, to: cm.state.doc.length, insert: md } }); } finally { syncing = false; } queueSave(); });
    })
    .use(commonmark).use(gfm).use(history).use(listener).use(mediaView).create();
  setMode('wysiwyg');
}
function setMode(m) {
  mode = m; $('#panes').dataset.mode = m;
  document.querySelectorAll('[data-mode]').forEach((b) => b.setAttribute?.('aria-selected', String(b.dataset.mode === m)));
  $('#format').hidden = m === 'source';
  document.querySelector('#wysiwyg .editor')?.setAttribute('contenteditable', m === 'preview' ? 'false' : 'true');
}
document.querySelectorAll('.modes [data-mode]').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.mode)));
/* Metadatenleiste einklappen: nur die Einstellung (ein/aus) wird lokal gemerkt, nie Inhalte. Ohne Einstellung: bei niedrigen Fenstern eingeklappt. */
/* Bildschirmtastatur: --kb = verdeckte Höhe; beim Bearbeiten Kopfbereiche ausblenden, Formatierleiste über die Tastatur, Cursor sichtbar halten */
const inEditor = () => !!document.activeElement?.closest?.('#wysiwyg, #source');
function applyKeyboard() {
  const inset = keyboardInset(window.innerHeight, window.visualViewport), open = keyboardOpen(inset);
  document.documentElement.style.setProperty('--kb', (open ? inset : 0) + 'px');
  document.body.classList.toggle('kb-open', open);
  document.body.classList.toggle('kb-edit', open && inEditor());
  if (open && inEditor()) keepCaretVisible();
}
function keepCaretVisible() {
  const sel = getSelection(); let n = sel?.focusNode; if (!n) return; if (n.nodeType !== 1) n = n.parentElement;
  n?.scrollIntoView?.({ block: 'nearest' });
}
window.visualViewport?.addEventListener('resize', applyKeyboard);
window.visualViewport?.addEventListener('scroll', applyKeyboard);
document.addEventListener('focusin', applyKeyboard); document.addEventListener('focusout', () => setTimeout(applyKeyboard, 0));
document.addEventListener('selectionchange', () => { if (document.body.classList.contains('kb-edit')) keepCaretVisible(); });
/* Mobil: Datei-Aktionen hinter einer Schaltfläche (ab 768 px immer sichtbar, siehe app.css) */
const fileMenu = (open) => { $('#file-actions').classList.toggle('open', open); $('#file-menu').setAttribute('aria-expanded', String(open)); };
$('#file-menu').onclick = () => fileMenu(!$('#file-actions').classList.contains('open'));
$('#file-actions').addEventListener('click', (e) => { if (e.target.closest('button, label')) setTimeout(() => fileMenu(false), 0); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && $('#file-actions').classList.contains('open')) { fileMenu(false); $('#file-menu').focus(); } });
const META_KEY = 'blogsite-author-meta-collapsed';
function metaBrief() { const t = $('#f-title').value.trim(); $('#meta-brief').textContent = $('#meta-fields').hidden ? (t || 'Ohne Titel') + ({ recherche: ' · KI-Recherche', outside: ' · Outside' }[draft?.meta.area] ?? ' · Blog') : ''; }
function setMetaCollapsed(c, remember) {
  $('#meta-fields').hidden = c; $('#meta-toggle').setAttribute('aria-expanded', String(!c)); $('#meta-toggle').textContent = c ? 'Metadaten ausklappen' : 'Metadaten einklappen';
  if (remember) { try { localStorage.setItem(META_KEY, c ? '1' : '0'); } catch { /* Speicher gesperrt: nur für diese Sitzung */ } }
  metaBrief();
}
{ let saved = null; try { saved = localStorage.getItem(META_KEY); } catch { /* ignorieren */ } setMetaCollapsed(saved === null ? (innerHeight < 800 || innerWidth < 768) : saved === '1', false); }
$('#meta-toggle').onclick = () => setMetaCollapsed(!$('#meta-fields').hidden, true);
$('#f-title').addEventListener('input', metaBrief); $('#f-area').addEventListener('input', metaBrief);
$('#focus-mode').onclick = (e) => { const on = document.body.classList.toggle('focus'); e.currentTarget.setAttribute('aria-pressed', String(on)); };
// .key wird von Milkdown erst beim Registrieren des Plugins gesetzt, deshalb erst beim Klick auflösen.
const CMD = {
  bold: () => [toggleStrongCommand.key], italic: () => [toggleEmphasisCommand.key], strike: () => [toggleStrikethroughCommand.key], code: () => [toggleInlineCodeCommand.key],
  h2: () => [wrapInHeadingCommand.key, 2], h3: () => [wrapInHeadingCommand.key, 3], ul: () => [wrapInBulletListCommand.key], ol: () => [wrapInOrderedListCommand.key],
  quote: () => [wrapInBlockquoteCommand.key], codeblock: () => [createCodeBlockCommand.key], hr: () => [insertHrCommand.key], table: () => [insertTableCommand.key], undo: () => [undoCommand.key], redo: () => [redoCommand.key],
};
$('#format').addEventListener('click', (e) => {
  const b = e.target.closest('button[data-cmd]'); if (!b || !milkdown) return;
  if (b.dataset.cmd === 'video') { openVideoDialog(); return; }
  if (b.dataset.cmd === 'image') { $('#image-file').click(); return; }
  if (b.dataset.cmd === 'task') { document.querySelector('#wysiwyg .editor')?.focus(); return; }
  const [key, arg] = CMD[b.dataset.cmd](); milkdown.action(callCommand(key, arg));
});

/* ---------- Import / Export ---------- */
$('#import-file').addEventListener('change', async (e) => {
  const f = e.target.files[0]; e.target.value = ''; if (!f) return;
  try {
    checkImportSize(f);
    const bytes = new Uint8Array(await f.arrayBuffer());
    if (bytes[0] === 0x50 && bytes[1] === 0x4B) {
      const b = await importZip(bytes); const { meta, body } = parse(b.markdown);
      newDraft(meta, body); draft.media = b.media; refreshMediaUrls(); setBody(body, true); await save(); return;
    }
    const text = isAge(bytes) ? await vault.decryptText(bytes) : new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    let media = [], md = text;
    if (text.trimStart().startsWith('{')) { const b = await parseBundle(text); md = b.markdown; media = b.media; }
    const { meta, body } = parse(md);
    newDraft(meta, body); draft.media = media; refreshMediaUrls(); setBody(body, true); await save();
  } catch (err) { alert('Import nicht möglich: ' + err.message); }
});
// Leerer Slug = automatisch aus dem Titel; so bleibt er beim Tippen des Titels aktuell.
function currentMarkdown() { readFields(); return serialize({ ...draft.meta, slug: draft.meta.slug || slugify(draft.meta.title) }, draft.body); }
/** Text für Prüfung/Veröffentlichung: reines Markdown oder, mit Bildern, ein Paket samt Medien. Nicht verwendete Bilder bleiben draußen. */
function payload() {
  const md = currentMarkdown();
  const paths = new Set(usedMediaPaths(draft.body));
  const used = (draft.media || []).filter((m) => paths.has(m.path));
  return { md, used, text: used.length ? buildBundle(md, used) : canonical(md), ext: used.length ? 'json' : 'md' };
}
$('#export-md').onclick = () => {
  if (!confirm('Dieser Export enthält den Entwurf im Klartext. Bewahre ihn nicht in einem Sync-Ordner auf. Fortfahren?')) return;
  { const p = payload(); download(safeName(draft.meta.title, p.used.length ? 'blogsite.json' : 'md'), new TextEncoder().encode(p.text), p.used.length ? 'application/json' : 'text/markdown'); }
};
$('#export-upload').onclick = async () => { await save(); readFields(); const bad = draft.recipients.find((r) => !RECIPIENT_RE.test(r)); if (bad) return alert('Ungültiger Prüfer-Schlüssel: ' + bad.slice(0, 20)); download(`entwurf-${draft.id}.age`, await vault.encrypt(payload().text, draft.recipients)); }; // neutraler Name: kein Titel im Dateinamen
/* ---------- BlogSite Connect (ADR-AUTHOR-APP-002) ---------- */
const connect = new Instances({ db: idbInstances() });
const cmsg = (t) => { $('#connect-msg').textContent = t; };
async function renderConnections() {
  const ul = $('#connect-list'); ul.replaceChildren();
  for (const i of await connect.list()) {
    const li = document.createElement('li'); li.className = 'row';
    const t = document.createElement('span'); t.textContent = `${i.name} · ${i.baseUrl}${i.serverStatus ? ' · ' + i.serverStatus : ''}${i.lastError ? ' · ' + i.lastError : ''}`;
    const mk = (label, fn) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'tool'; b.textContent = label; b.onclick = fn; return b; };
    li.append(t,
      mk('Prüfen', async () => { const r = await connect.check(i.id); cmsg(r.ok ? `Verbindung ${r.status}.` : r.error); renderConnections(); }),
      mk('Entwurf senden', async () => {
        try {
          if (!draft) return cmsg('Kein Entwurf geöffnet.');
          await save(); readFields();
          const bad = draft.recipients.find((r) => !RECIPIENT_RE.test(r)); if (bad) return cmsg('Ungültiger Prüfer-Schlüssel.');
          const r = await connect.sendDraft(i.id, await vault.encrypt(payload().text, draft.recipients), /^[0-9A-Z]{26}$/.test(draft.id) ? draft.id : undefined);
          cmsg(r.status === 201 || r.status === 200 ? `Übertragen (Entwurf ${r.body.id}, Version ${r.body.version}). Einreichen erfolgt in BlogSite.` : r.status === 403 ? 'Abgelehnt: In BlogSite fehlt Funktion oder Eigentümer-Zuordnung (Admin → Verbindungen).' : r.status === 422 ? 'Abgelehnt: ' + (r.body?.message || 'Entwurf nicht annehmbar.') : `Fehlgeschlagen (HTTP ${r.status}). Bei Browserfehlern: ist die App-Origin in BlogSite eingetragen?`);
        } catch (e) { cmsg(e.message === 'Failed to fetch' ? 'BlogSite nicht erreichbar oder Origin nicht freigegeben (CORS).' : e.message); }
      }),
      mk('Entfernen', async () => { if (confirm('Schlüssel lokal löschen? Die Verbindung muss in BlogSite zusätzlich widerrufen werden.')) { await connect.remove(i.id); renderConnections(); } }));
    ul.append(li);
  }
}
$('#connect-open').onclick = () => { cmsg(''); renderConnections(); $('#connect-dialog').showModal(); };
$('#connect-close').onclick = () => $('#connect-dialog').close();
$('#connect-form').onsubmit = async (e) => {
  e.preventDefault();
  try { await connect.pair({ baseUrl: $('#c-url').value, name: $('#c-name').value, code: $('#c-code').value }); $('#connect-form').reset(); cmsg('Gekoppelt. Bestätigung und Zuordnung erfolgen in BlogSite (Admin → Verbindungen).'); renderConnections(); }
  catch (err) { cmsg(err.message); }
};
$('#copy-hash').onclick = async () => { await navigator.clipboard?.writeText($('#f-hash').value); $('#save-state').textContent = 'Prüfsumme kopiert'; };
$('#export-package').onclick = () => {
  if (!confirm('Das Veröffentlichungspaket enthält den Text im Klartext und wird vom Publisher hochgeladen. Es muss der freigegebenen Fassung entsprechen. Fortfahren?')) return;
  { const p = payload(); download(`paket-${draft.id}.${p.ext}`, new TextEncoder().encode(p.text), p.ext === 'json' ? 'application/json' : 'text/markdown'); }
};
$('#export-zip').onclick = () => {
  if (!confirm('Das ZIP enthält den Entwurf im Klartext. Bewahre es nicht in einem Sync-Ordner auf. Fortfahren?')) return;
  const p = payload(); download(safeName(draft.meta.title, 'zip'), exportZip(p.md, p.used), 'application/zip');
};
$('#export-html').onclick = () => {
  if (!confirm('Die HTML-Datei enthält den Text im Klartext. Fortfahren?')) return;
  const p = payload(); const root = document.querySelector('#wysiwyg .editor');
  download(safeName(draft.meta.title, 'html'), new TextEncoder().encode(buildHtml(root, draft.meta.title || 'Artikel', p.used)), 'text/html');
};
$('#export-age').onclick = async () => { download(safeName(draft.meta.title, 'md.age'), await vault.encrypt(payload().text)); };

window.addEventListener('beforeunload', () => { if (vault && draft) save(); });
boot();
