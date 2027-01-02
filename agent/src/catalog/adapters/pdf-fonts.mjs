// PDF-Schriftdekodierung (P1 PDF Extraction Quality): ToUnicode-CMaps, CID-Schriften (Identity-H/V, 1–4-Byte-Codes), Encoding mit /Differences,
// Glyphennamen → Unicode. Keine Abhängigkeit. Unbekannte Codes werden NIE still entfernt: sie ergeben U+FFFD und werden gezählt (Qualitätsmessung).
export const REPLACEMENT = '\uFFFD';
const WIN = { 0x80: '€', 0x82: '‚', 0x83: 'ƒ', 0x84: '„', 0x85: '…', 0x86: '†', 0x87: '‡', 0x88: 'ˆ', 0x89: '‰', 0x8a: 'Š', 0x8b: '‹', 0x8c: 'Œ', 0x8e: 'Ž', 0x91: '‘', 0x92: '’', 0x93: '“', 0x94: '”', 0x95: '•', 0x96: '–', 0x97: '—', 0x98: '˜', 0x99: '™', 0x9a: 'š', 0x9b: '›', 0x9c: 'œ', 0x9e: 'ž', 0x9f: 'Ÿ' };
const MAC = 'ÄÅÇÉÑÖÜáàâäãåçéèêëíìîïñóòôöõúùûü†°¢£§•¶ß®©™´¨≠ÆØ∞±≤≥¥µ∂∑∏π∫ªºΩæø¿¡¬√ƒ≈∆«»… ÀÃÕŒœ–—“”‘’÷◊ÿŸ⁄€‹›ﬁﬂ‡·‚„‰ÂÊÁËÈÍÎÏÌÓÔ\uF8FFÒÚÛÙıˆ˜¯˘˙˚¸˝˛ˇ';
const GLYPHS = { space: ' ', exclam: '!', quotedbl: '"', numbersign: '#', dollar: '$', percent: '%', ampersand: '&', quotesingle: "'", parenleft: '(', parenright: ')', asterisk: '*', plus: '+', comma: ',', hyphen: '-', minus: '−', period: '.', slash: '/', zero: '0', one: '1', two: '2', three: '3', four: '4', five: '5', six: '6', seven: '7', eight: '8', nine: '9', colon: ':', semicolon: ';', less: '<', equal: '=', greater: '>', question: '?', at: '@', bracketleft: '[', backslash: '\\', bracketright: ']', asciicircum: '^', underscore: '_', grave: '`', braceleft: '{', bar: '|', braceright: '}', asciitilde: '~', endash: '–', emdash: '—', quoteleft: '‘', quoteright: '’', quotedblleft: '“', quotedblright: '”', quotesinglbase: '‚', quotedblbase: '„', bullet: '•', ellipsis: '…', Euro: '€', germandbls: 'ß', adieresis: 'ä', odieresis: 'ö', udieresis: 'ü', Adieresis: 'Ä', Odieresis: 'Ö', Udieresis: 'Ü', eacute: 'é', egrave: 'è', ecircumflex: 'ê', aacute: 'á', agrave: 'à', acircumflex: 'â', oacute: 'ó', ograve: 'ò', ocircumflex: 'ô', uacute: 'ú', ugrave: 'ù', ucircumflex: 'û', iacute: 'í', ntilde: 'ñ', ccedilla: 'ç', section: '§', degree: '°', copyright: '©', registered: '®', trademark: '™', paragraph: '¶', multiply: '×', divide: '÷', fi: 'ﬁ', fl: 'ﬂ', ff: 'ﬀ', ffi: 'ﬃ', ffl: 'ﬄ', nbspace: '\u00a0', sfthyphen: '\u00ad', periodcentered: '·', guillemotleft: '«', guillemotright: '»' };
for (const c of 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') GLYPHS[c] = c;

/** Glyphenname → Text; null = unbekannt (gNN, cidNN, glyphNN sind KEINE Unicode-Angaben). */
export function glyphToUnicode(name) {
  if (GLYPHS[name] != null) return GLYPHS[name];
  let m = /^uni([0-9A-Fa-f]{4})$/.exec(name); if (m) return String.fromCodePoint(parseInt(m[1], 16));
  m = /^u([0-9A-Fa-f]{4,6})$/.exec(name); if (m) { const cp = parseInt(m[1], 16); return cp <= 0x10ffff ? String.fromCodePoint(cp) : null; }
  const base = name.split('.')[0]; return base !== name && base ? glyphToUnicode(base) : null;
}
const baseEncoding = (name) => (code) => { if (name === 'MacRomanEncoding') return code >= 0x80 ? MAC[code - 0x80] ?? null : String.fromCharCode(code); return code < 0x80 || code >= 0xa0 ? String.fromCharCode(code) : (WIN[code] ?? null); };

const hexToStr = (h) => { const b = Buffer.from(h.length % 2 ? `${h}0` : h, 'hex'); let s = ''; for (let i = 0; i + 1 < b.length; i += 2) { let c = (b[i] << 8) | b[i + 1]; if (c >= 0xd800 && c < 0xdc00 && i + 3 < b.length) { const d = (b[i + 2] << 8) | b[i + 3]; c = 0x10000 + ((c - 0xd800) << 10) + (d - 0xdc00); i += 2; } s += String.fromCodePoint(c); } if (b.length === 1) s = String.fromCharCode(b[0]); return s; };

/**
 * ToUnicode-CMap lesen: codespacerange (Byte-Längen), bfchar, bfrange (auch Array-Form). Fehlerhafte Zeilen zählen in `errors`, brechen nichts ab.
 * @returns {{codespace:{lo:number,hi:number,len:number}[], map:Map<number,string>, errors:number}}
 */
export function parseCMap(bytes, { maxEntries = 100_000 } = {}) {
  const s = Buffer.from(bytes).toString('latin1'); const codespace = []; const map = new Map(); let errors = 0;
  for (const blk of s.matchAll(/begincodespacerange([\s\S]*?)endcodespacerange/g)) for (const m of blk[1].matchAll(/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/g)) codespace.push({ lo: parseInt(m[1], 16), hi: parseInt(m[2], 16), len: Math.ceil(m[1].length / 2) });
  for (const blk of s.matchAll(/beginbfchar([\s\S]*?)endbfchar/g)) for (const m of blk[1].matchAll(/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/g)) { if (map.size >= maxEntries) break; try { map.set(parseInt(m[1], 16), hexToStr(m[2])); } catch { errors++; } }
  for (const blk of s.matchAll(/beginbfrange([\s\S]*?)endbfrange/g)) {
    for (const m of blk[1].matchAll(/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]*>|\[[^\]]*\])/g)) {
      const lo = parseInt(m[1], 16), hi = parseInt(m[2], 16); if (!(hi >= lo) || hi - lo > 0xffff) { errors++; continue; }
      try {
        if (m[3].startsWith('[')) { let c = lo; for (const a of m[3].matchAll(/<([0-9A-Fa-f]*)>/g)) { if (c > hi || map.size >= maxEntries) break; map.set(c++, hexToStr(a[1])); } }
        else { const start = hexToStr(m[3].slice(1, -1)); const cps = [...start]; const last = cps.pop(); for (let c = lo; c <= hi && map.size < maxEntries; c++) map.set(c, cps.join('') + String.fromCodePoint(last.codePointAt(0) + (c - lo))); }
      } catch { errors++; }
    }
  }
  return { codespace, map, errors };
}

/**
 * Schriftbeschreibung aus Wörterbuchtexten. `res(dictText,key)` löst Wert (direkt oder per Verweis) auf; `stream(id)` liefert Streambytes.
 * @returns {{name:string, kind:'simple'|'cid'|'type3', decodable:boolean, cause:string|null, cmap:object|null, enc:((c:number)=>string|null)|null, diff:Map<number,string>, wide:boolean, subset:boolean}}
 */
export function describeFont(name, dict, { get, stream, resolveDict }) {
  const subtype = /\/Subtype\s*\/(\w+)/.exec(dict)?.[1] ?? ''; const base = /\/BaseFont\s*\/([^\s/<>\[\]()]+)/.exec(dict)?.[1] ?? '';
  const f = { name, base, kind: subtype === 'Type0' ? 'cid' : subtype === 'Type3' ? 'type3' : 'simple', decodable: true, cause: null, cmap: null, enc: null, diff: new Map(), wide: false, subset: /^[A-Z]{6}\+/.test(base), codes: 0, undecoded: 0 };
  const tu = /\/ToUnicode\s+(\d+)\s+\d+\s+R/.exec(dict)?.[1];
  if (tu) { const b = stream(+tu); if (b) { f.cmap = parseCMap(b); if (!f.cmap.map.size) { f.cmap = null; f.cause = 'tounicode_empty'; } } else f.cause = 'tounicode_unreadable'; }
  if (f.kind === 'cid') {
    const enc = /\/Encoding\s*\/([\w-]+)/.exec(dict)?.[1] ?? ''; f.wide = true;
    if (f.cmap?.codespace.length) f.cmap.len = Math.max(...f.cmap.codespace.map((c) => c.len)); else f.cmap && (f.cmap.len = 2);
    if (!f.cmap) { f.decodable = false; f.cause = f.cause ?? (/^Identity-[HV]$/.test(enc) ? 'cid_without_tounicode' : 'cid_encoding_unsupported'); }
    return f;
  }
  const encVal = get(dict, 'Encoding'); let baseName = ''; let diffText = '';
  if (encVal) { const nm = /^\s*\/(\w+)/.exec(encVal)?.[1]; if (nm) baseName = nm; else { baseName = /\/BaseEncoding\s*\/(\w+)/.exec(encVal)?.[1] ?? ''; diffText = /\/Differences\s*\[([^\]]*)\]/.exec(encVal)?.[1] ?? ''; } }
  f.enc = baseEncoding(baseName);
  let code = 0; for (const t of diffText.matchAll(/(\d+)|\/([^\s/\[\]<>()]+)/g)) { if (t[1] != null) code = +t[1]; else { const u = glyphToUnicode(t[2]); f.diff.set(code, u); if (u == null) f.unnamed = (f.unnamed ?? 0) + 1; code++; } }
  if (f.kind === 'type3' && !f.cmap && !f.diff.size) { f.decodable = false; f.cause = 'type3_without_tounicode'; }
  if (f.subset && !f.cmap && !f.diff.size && !baseName) { f.cause = f.cause ?? 'subset_font_without_encoding'; } // Teilmengen-Schrift ohne Encoding: Latin-1-Annahme nur als Rückfall, Qualität misst das
  return f;
}

/** Bytes einer Zeichenkette mit einer Schrift dekodieren. @returns {{text:string, codes:number, undecoded:number}} */
export function decodeWith(font, bytes) {
  let text = ''; let codes = 0; let undecoded = 0; const bad = () => { undecoded++; text += REPLACEMENT; };
  if (!font) { for (const c of bytes) { codes++; const u = baseEncoding('')(c); if (u == null) bad(); else text += u; } return { text, codes, undecoded }; }
  if (font.kind === 'cid') {
    if (!font.cmap) { for (let i = 0; i + 1 < bytes.length; i += 2) { codes++; bad(); } return { text, codes, undecoded }; }
    const len = font.cmap.len || 2; for (let i = 0; i + len <= bytes.length; i += len) { let c = 0; for (let k = 0; k < len; k++) c = (c << 8) | bytes[i + k]; codes++; const u = font.cmap.map.get(c); if (u == null) bad(); else text += u; }
    return { text, codes, undecoded };
  }
  for (const c of bytes) {
    codes++; let u = font.cmap?.map.get(c); if (u == null && font.diff.has(c)) u = font.diff.get(c); if (u == null && !font.diff.has(c) && !font.cmap) u = font.decodable ? font.enc(c) : null;
    if (u == null && font.cmap && !font.diff.has(c)) u = font.decodable ? font.enc(c) : null; // ToUnicode ohne Eintrag: Grundencoding als Rückfall (z. B. Leerzeichen)
    if (u == null) bad(); else text += u;
  }
  return { text, codes, undecoded };
}
