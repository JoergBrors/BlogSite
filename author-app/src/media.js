// Lokale Bildverarbeitung: Typprüfung per Inhalt, Neu-Kodierung über Canvas (entfernt EXIF, GPS, XMP, ICC, Textchunks),
// Größenbegrenzung. Es gibt keinen Netzwerkzugriff. SVG und animierte Formate werden nicht angenommen.
export const MAX_INPUT = 15 * 1024 * 1024;
export const MAX_OUTPUT = 2.5 * 1024 * 1024;
const MAX_SIDE = 1920;

export function sniff(b) {
  if (b[0] === 0xFF && b[1] === 0xD8 && b[2] === 0xFF) return 'image/jpeg';
  if (b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4E && b[3] === 0x47) return 'image/png';
  if (b[0] === 0x52 && b[1] === 0x49 && b[2] === 0x46 && b[3] === 0x46 && b[8] === 0x57 && b[9] === 0x45 && b[10] === 0x42 && b[11] === 0x50) return 'image/webp';
  return null;
}
const EXT = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' };
const hex = (buf) => Array.from(new Uint8Array(buf), (b) => b.toString(16).padStart(2, '0')).join('');
const b64 = (u8) => { let s = ''; for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode(...u8.subarray(i, i + 0x8000)); return btoa(s); };

export async function processImage(file) {
  if (file.size > MAX_INPUT) throw new Error('Bild zu groß (max. 15 MB)');
  const src = new Uint8Array(await file.arrayBuffer());
  const type = sniff(src);
  if (!type) throw new Error('Nur JPEG, PNG und WebP werden unterstützt (kein SVG, GIF oder AVIF).');
  const bmp = await createImageBitmap(new Blob([src], { type }));
  let scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
  for (let attempt = 0; attempt < 5; attempt++) {
    const w = Math.max(1, Math.round(bmp.width * scale)), h = Math.max(1, Math.round(bmp.height * scale));
    const c = Object.assign(document.createElement('canvas'), { width: w, height: h });
    const ctx = c.getContext('2d');
    if (type === 'image/jpeg') { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, w, h); }
    ctx.drawImage(bmp, 0, 0, w, h);
    let mime = type;
    let blob = await new Promise((r) => c.toBlob(r, mime, 0.85));
    if (blob.size > MAX_OUTPUT && mime === 'image/png') { mime = 'image/webp'; blob = await new Promise((r) => c.toBlob(r, mime, 0.85)); }
    if (blob && blob.type === mime && blob.size <= MAX_OUTPUT) {
      const out = new Uint8Array(await blob.arrayBuffer());
      const sha = hex(await crypto.subtle.digest('SHA-256', out));
      bmp.close?.();
      return { path: `media/${sha}.${EXT[mime]}`, mime, sha256: sha, data: b64(out), width: w, height: h };
    }
    scale *= 0.75;
  }
  throw new Error('Bild lässt sich nicht ausreichend verkleinern');
}
