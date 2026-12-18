// Kanonisches Manifest, identisch zu src/Editorial/Manifest.php: UTF-8 ohne BOM, LF, genau ein abschließender Zeilenumbruch.
export function canonical(text) {
  const t = (text.charCodeAt(0) === 0xFEFF ? text.slice(1) : text).replace(/\r\n?/g, '\n').replace(/\n+$/, '');
  return t + '\n';
}
export async function manifestHash(text) {
  const d = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(canonical(text)));
  return Array.from(new Uint8Array(d), (b) => b.toString(16).padStart(2, '0')).join('');
}
export const RECIPIENT_RE = /^age1[02-9ac-hj-np-z]{58}$/;

/** Manifest mit Medien, identisch zu Manifest::hashWithMedia (PHP). Ohne Medien gleich manifestHash. */
export async function manifestHashWithMedia(markdown, media) {
  if (!media.length) return manifestHash(markdown);
  const sorted = [...media].sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
  const lines = ['BLOGSITE-MANIFEST-1', await manifestHash(markdown), ...sorted.map((m) => JSON.stringify([m.path, m.sha256, m.alt, m.caption, m.creator, m.license, m.source]))];
  const d = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(lines.join('\n') + '\n'));
  return Array.from(new Uint8Array(d), (b) => b.toString(16).padStart(2, '0')).join('');
}

export const MEDIA_PATH = /^media\/([0-9a-f]{64})\.(jpg|png|webp)$/;
export const MAX_MEDIA = 20;
export const MAX_MEDIA_TOTAL = 8 * 1024 * 1024;

/** Pakete mit Medien: JSON {"v":1,"markdown","media":[{path,mime,sha256,data,alt,caption,creator,license,source}]} (siehe Bundle.php). */
export function buildBundle(markdown, media) {
  return JSON.stringify({ v: 1, markdown: canonical(markdown), media: media.map((m) => ({ path: m.path, mime: m.mime, sha256: m.sha256, data: m.data, alt: m.alt, caption: m.caption, creator: m.creator, license: m.license, source: m.source })) });
}

export async function parseBundle(text) { return validateBundle(JSON.parse(text)); }

export async function validateBundle(d) {
  if (d?.v !== 1 || typeof d.markdown !== 'string' || !Array.isArray(d.media) || d.media.length > MAX_MEDIA) throw new Error('Paketformat ungültig');
  let total = 0;
  const media = [];
  for (const m of d.media) {
    const pm = MEDIA_PATH.exec(String(m.path));
    if (!pm || typeof m.data !== 'string') throw new Error('Medienpfad ungültig');
    const bytes = Uint8Array.from(atob(m.data), (c) => c.charCodeAt(0));
    total += bytes.length;
    if (total > MAX_MEDIA_TOTAL) throw new Error('Medien insgesamt zu groß');
    const sha = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)), (b) => b.toString(16).padStart(2, '0')).join('');
    if (sha !== pm[1]) throw new Error('Prüfsumme eines Bildes stimmt nicht');
    media.push({ path: m.path, mime: String(m.mime), sha256: sha, data: m.data, alt: String(m.alt ?? ''), caption: String(m.caption ?? ''), creator: String(m.creator ?? ''), license: String(m.license ?? ''), source: String(m.source ?? '') });
  }
  return { markdown: d.markdown, media };
}

export function usedMediaPaths(markdown) {
  return [...markdown.matchAll(/!\[[^\]]*\]\((media\/[0-9a-f]{64}\.(?:jpg|png|webp))\)/g)].map((m) => m[1]);
}
