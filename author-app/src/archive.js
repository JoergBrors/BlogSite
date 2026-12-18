// ZIP-Austausch: artikel.md (Markdown mit Frontmatter), media.json (Metadaten je Bild), media/<sha256>.<ext> (Binärdaten).
// Beim Import wird alles wie bei einem Paket validiert (Pfadmuster, Hash, Größen); unbekannte Einträge werden abgelehnt.
import { writeZip, readZip } from './zip.js';
import { canonical, validateBundle, MEDIA_PATH } from './manifest.js';

const enc = new TextEncoder(), dec = new TextDecoder('utf-8', { fatal: true });
const toBytes = (b64) => Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
const toB64 = (u8) => { let s = ''; for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode(...u8.subarray(i, i + 0x8000)); return btoa(s); };

export function exportZip(markdown, media) {
  const meta = media.map((m) => ({ path: m.path, mime: m.mime, alt: m.alt, caption: m.caption, creator: m.creator, license: m.license, source: m.source }));
  const files = [{ name: 'artikel.md', data: enc.encode(canonical(markdown)) }];
  if (media.length) {
    files.push({ name: 'media.json', data: enc.encode(JSON.stringify(meta, null, 1) + '\n') });
    for (const m of [...media].sort((a, b) => (a.path < b.path ? -1 : 1))) files.push({ name: m.path, data: toBytes(m.data) });
  }
  return writeZip(files);
}

export async function importZip(bytes) {
  const entries = await readZip(bytes);
  const md = entries.get('artikel.md');
  if (!md) throw new Error('ZIP enthält keine artikel.md');
  const metaRaw = entries.get('media.json');
  const meta = metaRaw ? JSON.parse(dec.decode(metaRaw)) : [];
  if (!Array.isArray(meta)) throw new Error('media.json ungültig');
  const byPath = new Map(meta.map((m) => [String(m?.path), m]));
  for (const name of entries.keys()) {
    if (name === 'artikel.md' || name === 'media.json') continue;
    if (!MEDIA_PATH.test(name)) throw new Error('Unerwarteter Eintrag im ZIP: ' + name.slice(0, 60));
    if (!byPath.has(name)) throw new Error('Bild ohne Metadaten: ' + name.slice(0, 60));
  }
  const media = [];
  for (const [path, m] of byPath) {
    const data = entries.get(path);
    if (!data) throw new Error('Metadaten ohne Bild: ' + path.slice(0, 60));
    media.push({ ...m, path, data: toB64(data) });
  }
  return validateBundle({ v: 1, markdown: dec.decode(md), media });
}
