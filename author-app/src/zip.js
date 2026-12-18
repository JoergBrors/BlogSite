// Minimaler ZIP-Leser/-Schreiber ohne Abhängigkeit. Schreiben: nur "stored". Lesen: stored und deflate (DecompressionStream).
// Härtung: keine Verschlüsselung, kein ZIP64, keine Mehrteil-Archive, Entry-Anzahl und entpackte Gesamtgröße begrenzt,
// Namen streng geprüft (kein "..", kein führendes "/", kein "\\", keine Steuerzeichen), Prüfsumme und Größen müssen stimmen.
export const ZIP_MAX_ENTRIES = 64;
export const ZIP_MAX_TOTAL = 12 * 1024 * 1024;
const enc = new TextEncoder(), dec = new TextDecoder('utf-8', { fatal: true });

const TABLE = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
export function crc32(u8) { let c = 0xFFFFFFFF; for (let i = 0; i < u8.length; i++) c = TABLE[(c ^ u8[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; }

export function safeEntryName(n) {
  if (!n || n.length > 200 || n.startsWith('/') || n.endsWith('/') || n.includes('\\') || /[\x00-\x1f\x7f]/.test(n) || /^[a-zA-Z]:/.test(n)) return false;
  return n.split('/').every((p) => p && p !== '.' && p !== '..');
}

/** files: [{name, data:Uint8Array}] -> Uint8Array (feste Zeit 1980-01-01 für reproduzierbare Archive). */
export function writeZip(files) {
  const parts = [], central = []; let offset = 0;
  for (const f of files) {
    if (!safeEntryName(f.name)) throw new Error('Ungültiger Dateiname: ' + f.name);
    const name = enc.encode(f.name), crc = crc32(f.data);
    const lh = new DataView(new ArrayBuffer(30));
    lh.setUint32(0, 0x04034b50, true); lh.setUint16(4, 20, true); lh.setUint16(6, 0x0800, true); lh.setUint16(8, 0, true);
    lh.setUint16(10, 0, true); lh.setUint16(12, 0x21, true); lh.setUint32(14, crc, true); lh.setUint32(18, f.data.length, true); lh.setUint32(22, f.data.length, true); lh.setUint16(26, name.length, true);
    parts.push(new Uint8Array(lh.buffer), name, f.data);
    const ch = new DataView(new ArrayBuffer(46));
    ch.setUint32(0, 0x02014b50, true); ch.setUint16(4, 20, true); ch.setUint16(6, 20, true); ch.setUint16(8, 0x0800, true); ch.setUint16(10, 0, true);
    ch.setUint16(12, 0, true); ch.setUint16(14, 0x21, true); ch.setUint32(16, crc, true); ch.setUint32(20, f.data.length, true); ch.setUint32(24, f.data.length, true); ch.setUint16(28, name.length, true); ch.setUint32(42, offset, true);
    central.push(new Uint8Array(ch.buffer), name);
    offset += 30 + name.length + f.data.length;
  }
  const cdSize = central.reduce((s, p) => s + p.length, 0);
  const end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true); end.setUint16(8, files.length, true); end.setUint16(10, files.length, true); end.setUint32(12, cdSize, true); end.setUint32(16, offset, true);
  const all = [...parts, ...central, new Uint8Array(end.buffer)];
  const out = new Uint8Array(all.reduce((s, p) => s + p.length, 0)); let o = 0;
  for (const p of all) { out.set(p, o); o += p.length; }
  return out;
}

async function inflate(raw, expected) {
  const ds = new DecompressionStream('deflate-raw');
  const w = ds.writable.getWriter(); w.write(raw).catch(() => {}); w.close().catch(() => {});
  const r = ds.readable.getReader(), chunks = []; let n = 0;
  for (;;) { const { done, value } = await r.read(); if (done) break; n += value.length; if (n > expected) { await r.cancel(); throw new Error('ZIP: Eintrag größer als angegeben'); } chunks.push(value); }
  const out = new Uint8Array(n); let o = 0; for (const c of chunks) { out.set(c, o); o += c.length; }
  return out;
}

/** -> Map name -> Uint8Array. Wirft bei jeder Unstimmigkeit. */
export async function readZip(buf) {
  const u8 = buf instanceof Uint8Array ? buf : new Uint8Array(buf);
  if (u8.length > ZIP_MAX_TOTAL + 1024 * 1024) throw new Error('ZIP zu groß');
  const v = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
  let e = -1; for (let i = u8.length - 22; i >= Math.max(0, u8.length - 22 - 65535); i--) if (v.getUint32(i, true) === 0x06054b50) { e = i; break; }
  if (e < 0) throw new Error('Kein gültiges ZIP');
  const count = v.getUint16(e + 10, true), cdSize = v.getUint32(e + 12, true), cdOff = v.getUint32(e + 16, true);
  if (v.getUint16(e + 4, true) !== 0 || v.getUint16(e + 6, true) !== 0 || v.getUint16(e + 8, true) !== count) throw new Error('Mehrteilige ZIPs werden nicht unterstützt');
  if (count === 0xFFFF || cdOff === 0xFFFFFFFF) throw new Error('ZIP64 wird nicht unterstützt');
  if (count > ZIP_MAX_ENTRIES) throw new Error('ZIP enthält zu viele Einträge');
  if (cdOff + cdSize > e) throw new Error('ZIP beschädigt');
  const out = new Map(); let p = cdOff, total = 0;
  for (let i = 0; i < count; i++) {
    if (p + 46 > u8.length || v.getUint32(p, true) !== 0x02014b50) throw new Error('ZIP beschädigt');
    const flags = v.getUint16(p + 8, true), method = v.getUint16(p + 10, true), crc = v.getUint32(p + 16, true), csize = v.getUint32(p + 20, true), usize = v.getUint32(p + 24, true);
    const nl = v.getUint16(p + 28, true), xl = v.getUint16(p + 30, true), cl = v.getUint16(p + 32, true), lo = v.getUint32(p + 42, true);
    if (flags & 1) throw new Error('Verschlüsselte ZIPs werden nicht unterstützt');
    const name = dec.decode(u8.subarray(p + 46, p + 46 + nl));
    p += 46 + nl + xl + cl;
    if (name.endsWith('/')) continue; // Verzeichniseintrag
    if (!safeEntryName(name)) throw new Error('Unzulässiger Pfad im ZIP: ' + name.slice(0, 40));
    if (out.has(name)) throw new Error('Doppelter Eintrag im ZIP');
    total += usize; if (total > ZIP_MAX_TOTAL) throw new Error('ZIP entpackt zu groß');
    if (lo + 30 > u8.length || v.getUint32(lo, true) !== 0x04034b50) throw new Error('ZIP beschädigt');
    const start = lo + 30 + v.getUint16(lo + 26, true) + v.getUint16(lo + 28, true);
    if (start + csize > cdOff) throw new Error('ZIP beschädigt');
    const raw = u8.subarray(start, start + csize);
    let data;
    if (method === 0) { if (csize !== usize) throw new Error('ZIP beschädigt'); data = raw.slice(); }
    else if (method === 8) data = await inflate(raw, usize);
    else throw new Error('Nicht unterstützte Kompression im ZIP');
    if (data.length !== usize || crc32(data) !== crc) throw new Error('ZIP: Prüfsumme stimmt nicht');
    out.set(name, data);
  }
  return out;
}
