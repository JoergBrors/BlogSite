// Nachträgliche Bearbeitung von Bildangaben. Reine Logik ohne DOM, damit sie testbar ist.
// Das Bild selbst (Bytes, SHA-256, Pfad) bleibt unverändert; nur Angaben und die Verweise im Markdown ändern sich.
const REF = (path) => new RegExp('!\\[[^\\]]*\\]\\(' + path.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&') + '\\)', 'g');

export const LIMITS = { alt: 200, caption: 300, creator: 120, license: 120, source: 300 };

/** @returns {{ok:true, value:object}|{ok:false, error:string}} */
export function validateMeta(f) {
  const v = {};
  for (const k of Object.keys(LIMITS)) {
    v[k] = String(f?.[k] ?? '').replace(/[\u0000-\u001F\u007F]/g, ' ').trim();
    if (v[k].length > LIMITS[k]) return { ok: false, error: `${k}: höchstens ${LIMITS[k]} Zeichen` };
  }
  if (!v.alt || !v.creator || !v.license) return { ok: false, error: 'Alternativtext, Urheber und Lizenz sind Pflicht.' };
  if (/^[a-z][a-z0-9+.-]*:/i.test(v.source) && !/^https:\/\//i.test(v.source)) return { ok: false, error: 'Quelle: nur https://… oder Text' };
  return { ok: true, value: v };
}

export const markdownAlt = (alt) => alt.replace(/[\[\]\\]/g, ' ');
export const referenceCount = (md, path) => (md.match(REF(path)) || []).length;

/** Setzt den Alternativtext aller Verweise auf dieses Bild. */
export function updateAltInMarkdown(md, path, alt) {
  return md.replace(REF(path), () => `![${markdownAlt(alt)}](${path})`);
}

/** Entfernt alle Verweise (samt leer gewordenem Absatz). */
export function removeFromMarkdown(md, path) {
  return md.replace(REF(path), '').replace(/\n{3,}/g, '\n\n').replace(/^\n+/, '');
}

/** Ersetzt die Angaben eines Bildes; unbekannter Pfad ändert nichts. */
export function applyMeta(media, path, value) {
  return media.map((m) => (m.path === path ? { ...m, ...value } : m));
}
