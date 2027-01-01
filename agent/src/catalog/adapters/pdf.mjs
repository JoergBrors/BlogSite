// Adapter pdf.text / pdf.table (ADR-CATALOG-031, M6): eigener, bewusst kleiner PDF-Textleser ohne Abhängigkeit (nur node:zlib).
// Sicherheit: keine Skript-/Aktions-Auswertung (JavaScript, Launch, URI, EmbeddedFiles werden nie ausgeführt oder verfolgt), harte Grenzen für Bytes,
// Objekte, Streams, Dekompressionsfaktor und Laufzeit; verschlüsselte oder nur aus Bildern bestehende Dokumente ⇒ eindeutiger Status statt Raten.
// Nicht unterstützt (ehrlich gemeldet): Verschlüsselung, Objektströme/Xref-Ströme (PDF ≥1.5 komprimiert), Schriften ohne WinAnsi/ASCII-Kodierung (ToUnicode/CID), OCR.
import { inflateSync } from 'node:zlib';
export const VERSION = '1';
export const LIMITS = Object.freeze({ maxBytes: 5_000_000, maxObjects: 20_000, maxStreamBytes: 2_000_000, maxInflateRatio: 50, maxPages: 100, maxRunMs: 5000, maxItems: 200_000 });

const WIN = { 0x80: '€', 0x82: '‚', 0x84: '„', 0x85: '…', 0x91: '‘', 0x92: '’', 0x93: '“', 0x94: '”', 0x96: '–', 0x97: '—' };
const latin = (b) => { let s = ''; for (const c of b) s += c < 0x80 || c >= 0xa0 ? String.fromCharCode(c) : (WIN[c] ?? '�'); return s; };

function unescapeLiteral(src) { // (…) mit \n \r \t \b \f \( \) \\ \ddd und Zeilenfortsetzung
  const o = []; for (let i = 0; i < src.length; i++) { const ch = src[i]; if (ch !== 0x5c) { o.push(ch); continue; } const n = src[++i];
    if (n === 0x6e) o.push(10); else if (n === 0x72) o.push(13); else if (n === 0x74) o.push(9); else if (n === 0x62) o.push(8); else if (n === 0x66) o.push(12);
    else if (n >= 0x30 && n <= 0x37) { let v = n - 0x30; for (let k = 0; k < 2 && src[i + 1] >= 0x30 && src[i + 1] <= 0x37; k++) v = v * 8 + (src[++i] - 0x30); o.push(v & 255); }
    else if (n === 0x0d) { if (src[i + 1] === 0x0a) i++; } else if (n === 0x0a) { /* Fortsetzung */ } else if (n !== undefined) o.push(n); }
  return Buffer.from(o);
}

/** Objekte (`n g obj … endobj`) einer nicht-inkrementellen Datei; spätere Definitionen überschreiben frühere (Aktualisierungen). */
function scanObjects(buf, L, t0) {
  const objs = new Map(); const re = /(\d{1,7})\s+(\d{1,5})\s+obj\b/g; const txt = buf.toString('latin1'); let m;
  while ((m = re.exec(txt))) {
    if (objs.size >= L.maxObjects) return { objs, truncated: true }; if (Date.now() - t0 > L.maxRunMs) return { objs, truncated: true };
    const start = m.index + m[0].length; const end = txt.indexOf('endobj', start); if (end < 0) break;
    const body = txt.slice(start, end); let stream = null; const si = body.indexOf('stream');
    if (si >= 0) { let s = start + si + 6; if (txt[s] === '\r') s++; if (txt[s] === '\n') s++; const e = txt.indexOf('endstream', s); if (e > s) stream = buf.subarray(s, Math.min(e, s + L.maxStreamBytes + 1)); }
    objs.set(+m[1], { dict: si >= 0 ? body.slice(0, si) : body, stream }); re.lastIndex = end + 6;
  }
  return { objs, truncated: false };
}
const ref = (s, key) => { const m = new RegExp(`/${key}\\s+(\\d+)\\s+\\d+\\s+R`).exec(s); return m ? +m[1] : null; };
function streamBytes(o, L, warn) {
  if (!o?.stream) return null; if (o.stream.length > L.maxStreamBytes) { warn('stream_too_large'); return null; }
  const f = /\/Filter\s*(\[[^\]]*\]|\/\w+)/.exec(o.dict)?.[1] ?? ''; if (!f) return o.stream;
  if (/ASCII85|LZW|RunLength|DCT|JPX|CCITT|JBIG2/.test(f) && !/FlateDecode/.test(f)) { warn('filter_unsupported'); return null; }
  if ((f.match(/\/\w+/g) ?? []).length > 1) { warn('filter_chain_unsupported'); return null; }
  try { const out = inflateSync(o.stream, { maxOutputLength: L.maxStreamBytes * 4 }); if (out.length > Math.max(1, o.stream.length) * L.maxInflateRatio && out.length > 100_000) { warn('inflate_ratio'); return null; } return out; } catch { warn('inflate_failed'); return null; }
}

/** Seiten in Lesereihenfolge (Kids-Baum, begrenzt und zyklensicher); Rückfall: alle /Type /Page in Dateireihenfolge. */
function pageList(objs, L) {
  const root = [...objs.entries()].find(([, o]) => /\/Type\s*\/Catalog\b/.test(o.dict)); const pages = []; const seen = new Set();
  const walk = (id, depth) => { if (depth > 20 || seen.has(id) || pages.length >= L.maxPages) return; seen.add(id); const o = objs.get(id); if (!o) return;
    if (/\/Type\s*\/Pages\b/.test(o.dict) || /\/Kids\b/.test(o.dict)) { const kids = /\/Kids\s*\[([^\]]*)\]/.exec(o.dict)?.[1] ?? ''; for (const k of kids.matchAll(/(\d+)\s+\d+\s+R/g)) walk(+k[1], depth + 1); } else pages.push({ id, o }); };
  const pr = root ? ref(root[1].dict, 'Pages') : null; if (pr) walk(pr, 0);
  if (!pages.length) for (const [id, o] of objs) if (/\/Type\s*\/Page\b(?!s)/.test(o.dict) && pages.length < L.maxPages) pages.push({ id, o });
  return pages;
}
function contentIds(o) { const c = /\/Contents\s*(\[[^\]]*\]|\d+\s+\d+\s+R)/.exec(o.dict)?.[1] ?? ''; return [...c.matchAll(/(\d+)\s+\d+\s+R/g)].map((x) => +x[1]); }

/** Inhaltsstrom → Textelemente {x, y, text, size}. Operatoren: BT/ET, Tf, Td, TD, Tm, T*, TL, Tj, TJ, ', ". Mehr wird nicht interpretiert. */
function textItems(content, L, t0) {
  const out = []; const toks = tokenize(content); const st = []; let x = 0, y = 0, lx = 0, ly = 0, lead = 0, size = 12; const push = (b) => { if (b.length) { const text = latin(b); if (text.trim()) out.push({ x, y, text, size }); } };
  for (const t of toks) {
    if (out.length > L.maxItems || Date.now() - t0 > L.maxRunMs) break;
    if (t.k !== 'op') { st.push(t); if (st.length > 64) st.shift(); continue; }
    const n = (i) => Number(st.at(i)?.v ?? 0);
    switch (t.v) {
      case 'BT': x = y = lx = ly = 0; break;
      case 'Tf': size = Math.abs(n(-1)) || size; break;
      case 'Tm': lx = x = n(-2); ly = y = n(-1); break;
      case 'Td': lx += n(-2); ly += n(-1); x = lx; y = ly; break;
      case 'TD': lead = -n(-1); lx += n(-2); ly += n(-1); x = lx; y = ly; break;
      case 'TL': lead = n(-1); break;
      case 'T*': ly -= lead; x = lx; y = ly; break;
      case 'Tj': { const s = st.at(-1); if (s?.k === 'str') push(s.v); break; }
      case "'": case '"': { ly -= lead; x = lx; y = ly; const s = st.at(-1); if (s?.k === 'str') push(s.v); break; }
      case 'TJ': { const a = st.at(-1); if (a?.k === 'arr') { let buf = Buffer.alloc(0), cx = x; for (const e of a.v) { if (e.k === 'str') buf = Buffer.concat([buf, e.v]); else if (Number(e.v) < -200 && buf.length) { push(buf); buf = Buffer.alloc(0); } } push(buf); x = cx; } break; }
      default: break;
    }
    st.length = 0;
  }
  return out;
}
function tokenize(buf) { // minimal: Zahlen, (Strings), <Hex>, [Arrays], /Namen, Operatoren
  const out = []; let i = 0; const n = buf.length; const ws = (c) => c === 32 || c === 10 || c === 13 || c === 9 || c === 12 || c === 0;
  const lit = () => { let d = 1; const s = i + 1; let j = s; while (j < n && d > 0) { const c = buf[j]; if (c === 0x5c) j++; else if (c === 0x28) d++; else if (c === 0x29) d--; j++; } i = j; return unescapeLiteral(buf.subarray(s, j - 1)); };
  const item = () => { const c = buf[i]; if (c === 0x28) return { k: 'str', v: lit() };
    if (c === 0x3c && buf[i + 1] !== 0x3c) { const e = buf.indexOf(0x3e, i); const hex = buf.subarray(i + 1, e < 0 ? n : e).toString('latin1').replace(/\s+/g, ''); i = e < 0 ? n : e + 1; return { k: 'str', v: Buffer.from(hex.length % 2 ? hex + '0' : hex, 'hex') }; }
    return null; };
  while (i < n) { const c = buf[i]; if (ws(c)) { i++; continue; } if (c === 0x25) { while (i < n && buf[i] !== 10 && buf[i] !== 13) i++; continue; }
    if (c === 0x5b) { i++; const a = []; while (i < n && buf[i] !== 0x5d) { if (ws(buf[i])) { i++; continue; } const it = item(); if (it) a.push(it); else { const s = i; while (i < n && !ws(buf[i]) && buf[i] !== 0x5d && buf[i] !== 0x28 && buf[i] !== 0x3c) i++; if (i === s) i++; else a.push({ k: 'num', v: buf.subarray(s, i).toString('latin1') }); } } i++; out.push({ k: 'arr', v: a }); continue; }
    const it = item(); if (it) { out.push(it); continue; }
    if (c === 0x2f) { const s = i++; while (i < n && !ws(buf[i]) && !'/[]()<>'.includes(String.fromCharCode(buf[i]))) i++; out.push({ k: 'name', v: buf.subarray(s, i).toString('latin1') }); continue; }
    const s = i; while (i < n && !ws(buf[i]) && !'/[]()<>'.includes(String.fromCharCode(buf[i]))) i++; if (i === s) { i++; continue; }
    const w = buf.subarray(s, i).toString('latin1'); out.push(/^[+-]?(\d+\.?\d*|\.\d+)$/.test(w) ? { k: 'num', v: w } : { k: 'op', v: w }); }
  return out;
}

/**
 * PDF lesen. @param {Buffer|Uint8Array} data @returns {{status:'ok'|'not_pdf'|'encrypted'|'not_extractable'|'too_large'|'unsupported'|'partial', pages:{n:number, items:{x:number,y:number,text:string,size:number}[], text:string}[], meta:{title:string|null, producer:string|null}, warnings:string[], text:string}}
 */
export function parsePdf(data, lim = {}) {
  const L = { ...LIMITS, ...lim }; const t0 = Date.now(); const warnings = []; const warn = (w) => { if (!warnings.includes(w)) warnings.push(w); };
  const buf = Buffer.from(data); const none = (status) => ({ status, pages: [], meta: { title: null, producer: null }, warnings, text: '' });
  if (buf.length > L.maxBytes) return none('too_large'); if (buf.subarray(0, 1024).indexOf('%PDF-') < 0) return none('not_pdf');
  const { objs, truncated } = scanObjects(buf, L, t0); if (truncated) warn('object_limit_or_time');
  if (/\/Encrypt\b/.test(buf.toString('latin1', Math.max(0, buf.length - 2048)))) return none('encrypted');
  if ([...objs.values()].some((o) => /\/Type\s*\/ObjStm\b/.test(o.dict))) { warn('object_streams_unsupported'); if (![...objs.values()].some((o) => /\/Type\s*\/Page\b(?!s)/.test(o.dict))) return none('unsupported'); }
  const info = [...objs.values()].find((o) => /\/(Title|Producer)\s*\(/.test(o.dict)); const lit = (k) => { const m = new RegExp(`/${k}\\s*\\(((?:\\\\.|[^\\\\)])*)\\)`).exec(info?.dict ?? ''); return m ? latin(unescapeLiteral(Buffer.from(m[1], 'latin1'))) : null; };
  const pages = pageList(objs, L).map((p, i) => { const items = []; for (const id of contentIds(p.o)) { const b = streamBytes(objs.get(id), L, warn); if (b) items.push(...textItems(b, L, t0)); } return { n: i + 1, items, text: pageText(items), hasImage: contentIds(p.o).some((id) => /\bDo\b/.test(streamBytes(objs.get(id), L, () => {})?.toString('latin1') ?? '')) }; });
  const text = pages.map((p) => p.text).join('\n\f\n').trim();
  const meta = { title: lit('Title'), producer: lit('Producer') };
  if (!pages.length) return { ...none('unsupported'), meta };
  if (!text) { warn(pages.some((p) => p.hasImage) ? 'image_only' : 'no_text'); return { status: 'not_extractable', pages: pages.map(({ hasImage, ...p }) => p), meta, warnings, text: '' }; } // gescannt: OCR ist nicht Teil dieses Adapters
  return { status: warnings.some((w) => w !== 'image_only') ? 'partial' : 'ok', pages: pages.map(({ hasImage, ...p }) => p), meta, warnings, text };
}

/** Elemente zeilenweise gruppieren (gleiche y innerhalb Toleranz), Zeilen von oben nach unten, Zellen von links nach rechts. */
export function groupLines(items, tol = 2) {
  const rows = []; for (const it of [...items].sort((a, b) => b.y - a.y || a.x - b.x)) { const r = rows.find((q) => Math.abs(q.y - it.y) <= tol); if (r) r.cells.push(it); else rows.push({ y: it.y, cells: [it] }); }
  return rows.map((r) => ({ y: r.y, cells: r.cells.sort((a, b) => a.x - b.x) }));
}
const pageText = (items) => groupLines(items).map((r) => r.cells.map((c) => c.text).join(' ')).join('\n');

/**
 * Tabelle (best effort) aus Textpositionen: Zeilen per y, Spalten per x-Ausrichtung der Kopfzeile. Keine erfundenen Werte: nicht zuordenbare Zeilen werden verworfen.
 * @returns {{status:'ok'|'no_table'|'partial', header:string[], rows:string[][], rejected:{line:number,reason:string}[]}}
 */
export function pdfTable(page, { headerStart = null, tol = 2, colTol = 12 } = {}) {
  const lines = groupLines(page.items ?? [], tol); const hi = lines.findIndex((l) => l.cells.length >= 2 && (headerStart == null || norm(l.cells[0].text).startsWith(norm(headerStart))));
  if (hi < 0) return { status: 'no_table', header: [], rows: [], rejected: [] };
  const header = lines[hi].cells; const xs = header.map((c) => c.x); const rows = []; const rejected = [];
  lines.slice(hi + 1).forEach((l, i) => { const row = header.map(() => ''); let bad = false; for (const c of l.cells) { const k = xs.findIndex((x) => Math.abs(x - c.x) <= colTol); if (k < 0) { bad = true; break; } row[k] = row[k] ? `${row[k]} ${c.text}` : c.text; } if (bad) rejected.push({ line: i + 1, reason: 'column_unaligned' }); else if (row.some(Boolean)) rows.push(row); });
  return { status: rejected.length ? 'partial' : 'ok', header: header.map((c) => c.text), rows, rejected };
}
const norm = (s) => String(s ?? '').toLowerCase().trim();
