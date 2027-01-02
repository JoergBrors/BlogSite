// Adapter html.table (ADR-CATALOG-031, M5): deterministische Tabellenextraktion aus HTML – generisch, ohne Seiten- oder GMM-Logik.
// Bausteine: Tokenizer → Zellgitter (rowspan/colspan) → Kopfzeilen (auch mehrzeilig) → Spaltenzuordnung per Alias → typisierte, validierte Zeilen.
// Zeilenfehler verwerfen nur die Zeile (mit Grund), nie die Tabelle; jede Zeile trägt Herkunft (Tabelle, Zeile). Werte werden nie erfunden: unlesbar ⇒ Fehler.
export const VERSION = '2';
export const LIMITS = Object.freeze({ maxTables: 30, maxRows: 5000, maxCols: 60, maxCells: 100_000, maxBytes: 2_000_000 });
export const TYPES = Object.freeze(['string', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'duration', 'url', 'enum']);

const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', auml: 'ä', ouml: 'ö', uuml: 'ü', Auml: 'Ä', Ouml: 'Ö', Uuml: 'Ü', szlig: 'ß', ndash: '–', mdash: '—', shy: '' };
export const decode = (s) => s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e) => { if (e[0] === '#') { const n = e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return Number.isFinite(n) && n > 0 && n < 0x110000 ? String.fromCodePoint(n) : ''; } return ENT[e] ?? m; });
const clean = (s) => decode(s.replace(/<[^>]*>/g, ' ')).replace(/\s+/g, ' ').trim();
const attr = (tag, n) => { const m = new RegExp(`\\b${n}\\s*=\\s*("([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i').exec(tag); return m ? decode(m[2] ?? m[3] ?? m[4] ?? '') : null; };
const span = (tag, n) => Math.max(1, Math.min(50, parseInt(attr(tag, n) ?? '1', 10) || 1));

/** Alle Tabellen (Kopf, Zeilen, Umfeld); Verschachteltes wird als Text der äußeren Zelle gelesen. */
export function parseTables(html, lim = {}) {
  const L = { ...LIMITS, ...lim }; const src = String(html ?? '').slice(0, L.maxBytes).replace(/<!--[\s\S]*?-->/g, '').replace(/<(script|style)\b[\s\S]*?<\/\1>/gi, '');
  const out = []; const re = /<table\b([^>]*)>([\s\S]*?)<\/table>/gi; let m; let cells = 0;
  while ((m = re.exec(src)) && out.length < L.maxTables) {
    const before = src.slice(Math.max(0, m.index - 1500), m.index); const hs = [...before.matchAll(/<h([1-4])\b[^>]*>([\s\S]*?)<\/h\1>/gi)]; const heading = hs.length ? clean(hs.at(-1)[2]) : null;
    const cap = /<caption\b[^>]*>([\s\S]*?)<\/caption>/i.exec(m[2]); const body = m[2];
    const grid = []; const pend = []; const headRows = new Set(); const rowRe = /<tr\b([^>]*)>([\s\S]*?)(?=<tr\b|<\/tr>|$)/gi; let rm; let r = 0; let issues = 0;
    const sections = [...body.matchAll(/<(thead|tbody|tfoot)\b[^>]*>([\s\S]*?)<\/\1>/gi)]; const headText = sections.filter((x) => x[1].toLowerCase() === 'thead').map((x) => x[2]).join('');
    const headStart = new Set(); if (headText) { let c = 0; const hr = /<tr\b/gi; while (hr.exec(headText)) c++; for (let i = 0; i < c; i++) headStart.add(i); }
    while ((rm = rowRe.exec(body)) && r < L.maxRows) {
      const row = []; let col = 0; const cr = /<(td|th)\b([^>]*)>([\s\S]*?)(?=<(?:td|th)\b|<\/tr>|<tr\b|$)/gi; let cm; let allTh = true; let n = 0;
      const fill = () => { while (pend[col]?.left > 0) { row[col] = { ...pend[col].cell, spanned: true }; pend[col].left--; col++; } };
      fill();
      while ((cm = cr.exec(rm[2]))) {
        fill(); const th = cm[1].toLowerCase() === 'th'; if (!th) allTh = false; const cs = span(cm[2], 'colspan'), rs = span(cm[2], 'rowspan'); const text = clean(cm[3].replace(/<\/(td|th)>[\s\S]*$/i, '')); const a = /<a\b[^>]*href\s*=\s*["']([^"']+)["']/i.exec(cm[3]);
        if (++cells > L.maxCells) return out; n++;
        for (let k = 0; k < cs && col < L.maxCols; k++, col++) { const cell = { text, th, href: a ? decode(a[1]) : null, spanned: k > 0 }; row[col] = cell; if (rs > 1) pend[col] = { left: rs - 1, cell }; else pend[col] = undefined; }
      }
      fill(); if (!n) continue; if (headStart.has(r) || (allTh && r < 4)) headRows.add(r); grid.push(row); r++;
    }
    const hdrRows = [...headRows].filter((i) => i < grid.length).sort((a, b) => a - b); const width = Math.max(0, ...grid.map((g) => g.length));
    const header = Array.from({ length: width }, (_, c) => { const parts = []; for (const i of hdrRows) { const t = grid[i][c]?.text; if (t && !parts.includes(t)) parts.push(t); } return parts.join(' '); });
    const rows = grid.filter((_, i) => !hdrRows.includes(i)).map((g) => Array.from({ length: width }, (_, c) => g[c]?.text ?? ''));
    const links = grid.filter((_, i) => !hdrRows.includes(i)).map((g) => Array.from({ length: width }, (_, c) => g[c]?.href ?? null));
    out.push({ index: out.length, id: attr(m[1], 'id'), class: attr(m[1], 'class'), caption: cap ? clean(cap[1]) : null, heading, header, rows, links, width, headerRows: hdrRows.length, issues });
  }
  return out;
}

const norm = (s) => String(s ?? '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/** Tabelle wählen: id, class (Teilwort), heading/caption (Teilstring), header (enthält alle Spaltennamen), index. Mehrdeutig ⇒ erste Übereinstimmung + Hinweis. */
export function selectTable(tables, sel = {}) {
  let c = tables;
  if (sel.id != null) c = c.filter((t) => t.id === sel.id);
  if (sel.class != null) c = c.filter((t) => String(t.class ?? '').split(/\s+/).includes(sel.class));
  if (sel.heading != null) c = c.filter((t) => norm(`${t.heading ?? ''} ${t.caption ?? ''}`).includes(norm(sel.heading)));
  if (sel.headingAny?.length) c = c.filter((t) => sel.headingAny.some((h) => norm(`${t.heading ?? ''} ${t.caption ?? ''}`).includes(norm(h))));
  if (sel.headerHasAny?.length) c = c.filter((t) => sel.headerHasAny.some((h) => norm(h) && t.header.some((x) => norm(x).includes(norm(h)))));
  if (sel.minColumns != null) c = c.filter((t) => t.width >= sel.minColumns);
  if (sel.headerHas?.length) c = c.filter((t) => sel.headerHas.every((h) => t.header.some((x) => norm(x).includes(norm(h)))));
  if (sel.index != null) c = c.filter((t) => t.index === sel.index);
  return { table: c[0] ?? null, matches: c.length };
}

// ---- Werte ----
export function parseDecimal(raw, locale = 'auto') {
  let s = String(raw).trim().replace(/[\s\u00a0]/g, ''); if (!/^[+-]?[\d.,]+$/.test(s)) return { error: 'not_a_number' };
  const dot = s.includes('.'), com = s.includes(',');
  if (dot && com) { const dec = s.lastIndexOf(',') > s.lastIndexOf('.') ? ',' : '.'; s = dec === ',' ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, ''); }
  else if (com) { if ((s.match(/,/g) ?? []).length > 1) return { error: 'ambiguous_number' }; s = s.replace(',', '.'); }
  else if (dot) { const multi = (s.match(/\./g) ?? []).length > 1 || /^[+-]?\d{1,3}\.\d{3}$/.test(s); if (multi) { if (locale === 'de') s = s.replace(/\./g, ''); else if (locale === 'en' && (s.match(/\./g) ?? []).length === 1) { /* Dezimalpunkt */ } else return { error: 'ambiguous_number' }; } }
  const n = Number(s); return Number.isFinite(n) ? { value: n } : { error: 'not_a_number' };
}
const pad = (n) => String(n).padStart(2, '0');
export function parseDate(raw) {
  const s = String(raw).trim(); let y, mo, d, h = null, mi = null;
  let m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec(s); if (m) [, y, mo, d, h, mi] = m; else if ((m = /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:,?\s+(\d{1,2}):(\d{2}))?$/.exec(s))) { [, d, mo, y, h, mi] = m; } else return { error: 'not_a_date' };
  const dt = new Date(Date.UTC(+y, +mo - 1, +d)); if (dt.getUTCFullYear() !== +y || dt.getUTCMonth() !== +mo - 1 || dt.getUTCDate() !== +d) return { error: 'invalid_date' };
  return { date: `${y}-${pad(mo)}-${pad(d)}`, datetime: h != null ? `${y}-${pad(mo)}-${pad(d)}T${pad(h)}:${mi}:00` : null };
}
/** Dauer (mm:ss,ttt | h:mm:ss | ss,ttt) → Millisekunden. */
export function parseDuration(raw) {
  const m = /^(?:(\d+):)?(\d{1,2}):(\d{2})(?:[.,](\d{1,3}))?$|^(\d+)[.,](\d{1,3})$/.exec(String(raw).trim()); if (!m) return { error: 'not_a_duration' };
  if (m[5] != null) return { value: Number(m[5]) * 1000 + Number(m[6].padEnd(3, '0')) };
  const h = m[1] != null ? +m[1] : 0; if (+m[3] > 59 || (m[1] != null && +m[2] > 59)) return { error: 'not_a_duration' };
  return { value: ((h * 60 + +m[2]) * 60 + +m[3]) * 1000 + (m[4] ? Number(m[4].padEnd(3, '0')) : 0) };
}
/** Feldnormalisierung für Zeichenfelder (gleiche Schritte wie src/Catalog/FactSchemas.php normalizeText). */
export const NORMALIZE_OPS = ['trim', 'collapse_space', 'lower', 'upper'];
export const applyNormalize = (v, ops = []) => ops.reduce((s, op) => (op === 'trim' ? s.trim() : op === 'collapse_space' ? s.replace(/[\s\u00a0]+/g, ' ').trim() : op === 'lower' ? s.toLowerCase() : op === 'upper' ? s.toUpperCase() : s), v);
/** Konfigurierbare Transformationen vor der Typumwandlung (Reihenfolge wie angegeben; Grenzen: kein Code, Muster ≤ 80 Zeichen, Eingabe ≤ 400 Zeichen). */
export const TRANSFORM_OPS = ['trim', 'collapse_space', 'lower', 'upper', 'replace', 'strip_prefix', 'strip_suffix', 'extract'];
export function applyTransform(v, ops = []) {
  let s = String(v ?? '').slice(0, 400);
  for (const o of ops) {
    const op = typeof o === 'string' ? o : o?.op;
    if (op === 'trim') s = s.trim(); else if (op === 'collapse_space') s = s.replace(/[\s\u00a0]+/g, ' ').trim(); else if (op === 'lower') s = s.toLowerCase(); else if (op === 'upper') s = s.toUpperCase();
    else if (op === 'replace' && typeof o.find === 'string' && o.find) s = s.split(o.find).join(String(o.with ?? ''));
    else if (op === 'strip_prefix' && typeof o.value === 'string' && o.value && s.startsWith(o.value)) s = s.slice(o.value.length).trim();
    else if (op === 'strip_suffix' && typeof o.value === 'string' && o.value && s.endsWith(o.value)) s = s.slice(0, -o.value.length).trim();
    else if (op === 'extract' && typeof o.pattern === 'string' && o.pattern.length <= 80) { let m = null; try { m = new RegExp(o.pattern, 'u').exec(s); } catch { m = null; } s = m ? String(m[Number.isInteger(o.group) ? o.group : m.length > 1 ? 1 : 0] ?? '') : ''; }
  }
  return s;
}
const EXPECTED = { string: 'Text', integer: 'ganze Zahl', decimal: 'Dezimalzahl', boolean: 'Ja/Nein', date: 'Datum', datetime: 'Datum mit Uhrzeit', duration: 'Dauer mm:ss,ttt', url: 'https-URL', enum: 'Aufzählungswert' };
/** Feldbezogener Fehler für den Quality Report: Feld, Code, erwarteter Typ, begrenzter Beispielwert (nie mehr als 40 Zeichen, nie Rohzeilen). */
export const fieldError = (name, code, col, sample) => ({ field: name, code, expected: col?.type === 'enum' && col.values ? `${EXPECTED.enum}: ${col.values.slice(0, 6).join('|')}` : EXPECTED[col?.type ?? 'string'] ?? col?.type ?? 'string', sample: sample == null ? null : String(sample).slice(0, 40) });
export function coerce(raw, col, locale = 'auto') {
  const s = (col.transform?.length ? applyTransform(String(raw ?? '').trim(), col.transform) : String(raw ?? '')).trim(); if (s === '' || /^[-–—]$/.test(s)) return { empty: true };
  switch (col.type ?? 'string') {
    case 'string': return { value: applyNormalize(s, col.normalize) };
    case 'integer': { const r = parseDecimal(s, locale); if (r.error) return r; return Number.isInteger(r.value) ? r : { error: 'not_an_integer' }; }
    case 'decimal': return parseDecimal(s, locale);
    case 'boolean': { const v = norm(s); if (['ja', 'yes', 'true', 'wahr', '1', 'x'].includes(v)) return { value: true }; if (['nein', 'no', 'false', 'falsch', '0'].includes(v)) return { value: false }; return { error: 'not_a_boolean' }; }
    case 'date': { const r = parseDate(s); return r.error ? r : { value: r.date }; }
    case 'datetime': { const r = parseDate(s); if (r.error) return r; return r.datetime ? { value: r.datetime } : { error: 'no_time' }; }
    case 'duration': { const r = parseDuration(s); return r.error ? r : { value: r.value }; }
    case 'url': { try { const u = new URL(s); return u.protocol === 'https:' ? { value: u.href } : { error: 'not_https' }; } catch { return { error: 'not_a_url' }; } }
    case 'enum': { const hit = (col.values ?? []).find((v) => norm(v) === norm(s)); return hit !== undefined ? { value: hit } : { error: 'not_in_enum' }; }
    default: return { error: 'unknown_type' };
  }
}

/**
 * Tabelle gemäß Spezifikation lesen.
 * @param {string} html
 * @param {{select?:object, columns:{name:string, from?:string[], type?:string, required?:boolean, values?:string[]}[], locale?:string, skipRowIf?:string, maxRows?:number}} spec
 * @returns {{status:'ok'|'partial'|'no_table'|'no_columns', table?:object, headerMap?:object, rows:object[], rejected:object[], counts:object, issues:string[]}}
 */
export function extractTable(html, spec, lim = {}) {
  const tables = parseTables(html, lim); const { table, matches } = selectTable(tables, spec.select ?? {}); const issues = [];
  if (!table) return { status: 'no_table', rows: [], rejected: [], counts: { tables: tables.length, found: 0, valid: 0, invalid: 0 }, issues: tables.length ? ['no_match'] : ['no_tables'] };
  if (matches > 1) issues.push('multiple_tables_matched');
  const headerMap = {}; const used = new Set(); const missing = [];
  const byName = (ref, loose) => { const n = norm(ref); if (!n) return -1; let i = table.header.findIndex((h, k) => !used.has(k) && norm(h) === n); if (i < 0 && loose) i = table.header.findIndex((h, k) => !used.has(k) && norm(h).endsWith(n)); return i; }; // leere Kopfzellen („#“) passen nie auf Namen: dafür gibt es `position`
  const byRef = (ref, loose) => (Number.isInteger(ref) ? (ref >= 1 && ref <= table.width ? ref - 1 : -1) : byName(ref, loose));
  for (const col of spec.columns) {
    let idxs;
    if (col.join?.length) idxs = col.join.map((r) => byRef(r, col.loose === true));
    else if (Number.isInteger(col.position)) idxs = [byRef(col.position)];
    else { let i = -1; for (const r of [col.name, ...(col.from ?? [])]) { i = byName(r, false); if (i >= 0) break; } if (i < 0 && col.loose === true) for (const r of [col.name, ...(col.from ?? [])]) { i = byName(r, true); if (i >= 0) break; } idxs = [i]; }
    if (idxs.some((i) => i < 0)) { if (col.required) missing.push(col.name); continue; }
    idxs.forEach((i) => used.add(i)); headerMap[col.name] = idxs.length === 1 ? idxs[0] : idxs;
  }
  if (missing.length) return { status: 'no_columns', table: meta(table), headerMap, rows: [], rejected: [], counts: { tables: tables.length, found: table.rows.length, valid: 0, invalid: 0 }, issues: [...issues, ...missing.map((m) => `missing_column:${m}`)] };
  const rows = []; const rejected = []; const max = Math.min(spec.maxRows ?? LIMITS.maxRows, LIMITS.maxRows); const skip = spec.skipRowIf ? new RegExp(spec.skipRowIf, 'i') : null;
  table.rows.slice(0, max).forEach((raw, i) => {
    if (raw.every((c) => c === '') || (skip && skip.test(raw.join(' ')))) return;
    const values = {}; const errs = []; const fields = []; const cellOf = (h) => (Array.isArray(h) ? h.map((k) => raw[k] ?? '').filter((x) => x !== '').join(spec.columns.find((c) => headerMap[c.name] === h)?.separator ?? ' ') : raw[h]);
    for (const col of spec.columns) {
      if (!(col.name in headerMap)) continue; const cell = cellOf(headerMap[col.name]); const c = coerce(cell, col, spec.locale);
      if (c.error) { errs.push(`${col.name}:${c.error}`); fields.push(fieldError(col.name, c.error, col, cell)); } else if (c.empty) { if (col.required) { errs.push(`${col.name}:missing`); fields.push(fieldError(col.name, 'missing', col, cell)); } else values[col.name] = null; } else values[col.name] = c.value;
    }
    if (errs.length) rejected.push({ row: i + 1, reason: errs, fields, raw: raw.slice(0, 12).map((x) => x.slice(0, 80)) });
    else rows.push({ values, provenance: { table: table.index, tableId: table.id, row: i + 1, cells: Object.fromEntries(Object.entries(headerMap).map(([k, c]) => [k, (Array.isArray(c) ? c.map((j) => raw[j]).join(' ') : raw[c])?.slice(0, 120)])) } });
  });
  if (table.rows.length > max) issues.push('truncated_rows');
  return { status: rejected.length ? 'partial' : 'ok', table: meta(table), headerMap, rows, rejected, counts: { tables: tables.length, found: table.rows.length, valid: rows.length, invalid: rejected.length }, issues };
}
const meta = (t) => ({ index: t.index, id: t.id, class: t.class, caption: t.caption, heading: t.heading, header: t.header, width: t.width });
