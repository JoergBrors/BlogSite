// Quellformate → flache Einträge (ADR-CATALOG-003). Feldpfade sind kontrolliert (a.b[0].c); kein Ausdruck, kein Code.
import { parseXml, child, childrenOf } from './xml.mjs';

const clean = (s, max = 4000) => String(s ?? '').replace(/<(script|style)[\s\S]*?<\/\1>/gi, ' ').replace(/<[^>]*>/g, ' ').replace(/&nbsp;/g, ' ').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '').replace(/\s+/g, ' ').trim().slice(0, max);

export function getPath(obj, path) {
  let cur = obj;
  for (const t of String(path).replace(/\[(\d{1,4})\]/g, '.$1').split('.').filter(Boolean)) {
    if (cur == null || typeof cur !== 'object' || t === '__proto__' || t === 'constructor' || t === 'prototype') return undefined;
    cur = Object.hasOwn(cur, t) ? cur[t] : undefined;
  }
  return cur;
}

const text = (el) => (el ? el.text.trim() : '');
function feedEntries(xml) {
  const root = parseXml(xml);
  if (root.name === 'feed') { // Atom
    return childrenOf(root, 'entry').map((e) => {
      const links = childrenOf(e, 'link'); const alt = links.find((l) => (l.attrs.rel ?? 'alternate') === 'alternate') ?? links[0];
      return { id: text(child(e, 'id')), title: text(child(e, 'title')), link: alt?.attrs.href ?? '', summary: text(child(e, 'summary')) || text(child(e, 'content')), published: text(child(e, 'published')), updated: text(child(e, 'updated')), categories: childrenOf(e, 'category').map((c) => c.attrs.term ?? '').filter(Boolean) };
    });
  }
  const ch = root.name === 'rss' ? child(root, 'channel') : root.name === 'rdf:RDF' ? root : null; // RSS 2.0 / RSS 1.0
  if (!ch) throw Object.assign(new Error('Kein RSS/Atom'), { code: 'format' });
  return childrenOf(ch, 'item').map((e) => ({ id: text(child(e, 'guid')) || text(child(e, 'dc:identifier')), title: text(child(e, 'title')), link: text(child(e, 'link')), summary: text(child(e, 'description')) || text(child(e, 'content:encoded')),
    published: text(child(e, 'pubDate')) || text(child(e, 'dc:date')), updated: text(child(e, 'atom:updated')), categories: childrenOf(e, 'category').map(text).filter(Boolean) }));
}

const DELIMS = { ',': ',', ';': ';', tab: '\t', auto: 'auto' };
const fmtErr = (msg, code = 'format') => Object.assign(new Error(msg), { code });

/** Trennzeichen aus der Kopfzeile (außerhalb von Anführungszeichen) bestimmen; mehrdeutig oder keines = Fehler. */
export function detectDelimiter(src) {
  const line = String(src).replace(/^\uFEFF/, '').split(/\r?\n/).find((l) => l.trim() !== '') ?? '';
  const n = { ',': 0, ';': 0, '\t': 0 }; let q = false;
  for (const c of line) { if (c === '"') q = !q; else if (!q && c in n) n[c]++; }
  const found = Object.entries(n).filter(([, v]) => v > 0).sort((a, b) => b[1] - a[1]);
  if (!found.length) throw fmtErr('CSV: kein Trennzeichen (Komma, Semikolon, Tabulator) in der Kopfzeile erkennbar', 'delimiter_unknown');
  if (found.length > 1 && found[0][1] === found[1][1]) throw fmtErr(`CSV: Trennzeichen mehrdeutig (${found.map(([k, v]) => `${k === '\t' ? 'Tab' : k} ×${v}`).join(', ')}); „delimiter“ der Quelle festlegen`, 'delimiter_ambiguous');
  return found[0][0];
}

/** CSV lesen. delimiter: ',' (Standard), ';', 'tab' oder 'auto'. Ungültiges Trennzeichen, nicht geschlossene Anführungszeichen und – mit Komma als Standard – eine Kopfzeile, die offensichtlich anders getrennt ist, werden gemeldet. */
export function parseCsv(src, maxRows = 5000, delimiter = ',') {
  if (!(delimiter in DELIMS)) throw fmtErr('CSV: ungültiges Trennzeichen „' + String(delimiter).slice(0, 10) + '“ (erlaubt: , ; tab auto)', 'delimiter_invalid');
  const d = delimiter === 'auto' ? detectDelimiter(src) : DELIMS[delimiter];
  const rows = []; let row = [], f = '', q = false;
  const s = String(src).replace(/^\uFEFF/, '');
  for (let i = 0; i < s.length && rows.length <= maxRows; i++) {
    const c = s[i];
    if (q) { if (c === '"') { if (s[i + 1] === '"') { f += '"'; i++; } else q = false; } else f += c; }
    else if (c === '"') q = true; else if (c === d) { row.push(f); f = ''; } else if (c === '\n' || c === '\r') { if (c === '\r' && s[i + 1] === '\n') i++; row.push(f); f = ''; if (row.some((x) => x !== '')) rows.push(row); row = []; } else f += c;
  }
  if (q) throw fmtErr('CSV: Anführungszeichen nicht geschlossen', 'format');
  if (f !== '' || row.length) { row.push(f); rows.push(row); }
  const [head, ...rest] = rows; if (!head) return [];
  if (delimiter === ',' && head.length === 1 && /[;\t]/.test(head[0])) throw fmtErr('CSV: Kopfzeile enthält ' + (head[0].includes(';') ? 'Semikolon' : 'Tabulator') + ', aber das Trennzeichen der Quelle ist das Komma; „delimiter“ der Quelle setzen', 'delimiter_mismatch');
  return rest.slice(0, maxRows).map((r) => Object.fromEntries(head.map((h, i) => [h.trim(), r[i] ?? ''])));
}

/** OPML → [{title, url}] (nur https). */
export function parseOpml(xml) {
  const out = []; const walk = (el) => { for (const c of el.children) { if (c.name === 'outline') { const u = c.attrs.xmlUrl ?? c.attrs.url; if (u && /^https:\/\//.test(u)) out.push({ title: c.attrs.title ?? c.attrs.text ?? u, url: u }); walk(c); } else walk(c); } };
  walk(parseXml(xml)); return out.slice(0, 500);
}

/** @returns {{items:object[], shape:string[]}} flache Einträge + Feldnamen (für Drift-Erkennung) */
export function parseSource(type, body, rules = {}) {
  let items;
  if (type === 'rss' || type === 'atom') items = feedEntries(body);
  else if (type === 'json') {
    let j; try { j = JSON.parse(body); } catch { throw Object.assign(new Error('Kein JSON'), { code: 'format' }); }
    if (typeof j === 'string' && /^\s*[\[{]/.test(j)) { try { j = JSON.parse(j); } catch { throw Object.assign(new Error('Kein JSON'), { code: 'format' }); } } // doppelt kodierte Antwort (JSON-Text als String), z. B. Red Hat Security Data API
    const list = rules.items ? getPath(j, rules.items) : j;
    if (rules.single && !Array.isArray(list) && list && typeof list === 'object') return { items: [list], shape: Object.keys(list).sort() }; // Lookup-Quellen: eine Antwort = ein Eintrag
    if (!Array.isArray(list)) throw Object.assign(new Error('Keine Eintragsliste (Pfad zur Liste fehlt)'), { code: 'schema' });
    items = list.filter((x) => x && typeof x === 'object').slice(0, 5000);
  } else if (type === 'csv') items = parseCsv(body, 5000, rules.delimiter ?? ',');
  else throw Object.assign(new Error('Format nicht unterstützt'), { code: 'unsupported' });
  const shape = items.length ? Object.keys(items[0]).sort() : [];
  return { items, shape };
}

const FEED_MAP = { external_id: 'id', title: 'title', summary: 'summary', canonical_url: 'link', published_at: 'published', updated_at: 'updated', classification: 'categories[0]', products: 'categories' };

/** Eintrag → normalisierter Datensatz (Datenmodell ADR-CATALOG-011); null = unbrauchbar. */
export function normalizeItem(item, source, map = {}, { feed = false, detectLinks = false } = {}) {
  const m = { ...(feed ? FEED_MAP : {}), ...map };
  const pick = (p) => { for (const a of String(p).split('|')) { const v = getPath(item, a); if (v != null && v !== '' && !(Array.isArray(v) && !v.length)) return v; } return undefined; }; // „a|b|c“: erster nichtleerer Pfad
  const get = (t) => { const v = m[t] ? pick(m[t]) : undefined; return Array.isArray(v) ? v.map(String).join(', ') : v == null ? '' : typeof v === 'object' ? '' : String(v); };
  const title = clean(get('title'), 300); if (!title) return null;
  let url = get('canonical_url').trim(); if (!/^https:\/\/[^\s<>"]{4,490}$/.test(url)) url = '';
  const date = (v) => { // Datum immer UTC; „TT.MM.JJJJ“ ist tagesfolgend (nie vom Zeitzonen-/Monatsraten der Laufzeit abhängig), mehrdeutige „a/b/JJJJ“ und Zonenloses werden nicht geraten
    const s = String(v ?? '').trim(); if (!s) return null;
    const de = /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/.exec(s);
    if (de) { const [, d, m, y, hh = '0', mi = '0', ss = '0'] = de; const t = Date.UTC(+y, +m - 1, +d, +hh, +mi, +ss); const o = new Date(t); return o.getUTCDate() === +d && o.getUTCMonth() === +m - 1 && +hh < 24 && +mi < 60 ? o.toISOString() : null; }
    if (/^\d{1,2}\/\d{1,2}\/\d{2,4}/.test(s)) return null;
    const naive = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(s); // ohne Zone: als UTC lesen
    // CERT-EU liefert RFC822 mit expliziter CET/CEST-Zone. Nur diese beiden eindeutigen Endungen übersetzen, keine andere Zone raten.
    const zoned = s.replace(/\s(CET|CEST)$/, (_, zone) => zone === 'CET' ? ' +0100' : ' +0200');
    const t = Date.parse(naive ? s.replace(' ', 'T') + 'Z' : zoned); return Number.isFinite(t) ? new Date(t).toISOString() : null; };
  const attributes = {}; // Zielfelder attr:<name> (Kennzahlen wie CVSS/EPSS), höchstens 8, nur Skalare
  for (const t of Object.keys(m)) { const a = /^attr:([a-z][a-z0-9_]{0,19})$/.exec(t); if (a && Object.keys(attributes).length < 8) { const v = get(t); if (v !== '') attributes[a[1]] = clean(v, 120); } }
  const evidence = []; // Verweise: Zielfeld references (Pfad[].feld) und – bei detectLinks – https-Adressen aus der Zusammenfassung
  if (m.references) { const [base, sub] = String(m.references).split('[].'); const list = getPath(item, base); for (const x of Array.isArray(list) ? list : []) { const v = sub ? getPath(x, sub) : x; if (typeof v === 'string' && /^https:\/\/[^\s<>"]{4,490}$/.test(v)) evidence.push(v); } }
  if (detectLinks) for (const v of String(get('summary')).match(/https:\/\/[^\s<>"')\]]{4,300}/g) ?? []) evidence.push(v.replace(/[.,;:]+$/, ''));
  const ev = [...new Set(evidence)].slice(0, 10);
  return { ...(Object.keys(attributes).length ? { attributes } : {}), ...(ev.length ? { evidence: ev } : {}), external_id: clean(get('external_id'), 190) || (url || title), title, summary: clean(get('summary')), canonical_url: url, published_at: date(get('published_at')), updated_at: date(get('updated_at')), effective_at: date(get('effective_at')),
    vendor: clean(get('vendor'), 80), products: clean(get('products'), 300), classification: clean(get('classification'), 40), trust_level: source.trust ?? 'unknown' };
}

export function applyFilters(rec, filters = []) {
  for (const f of filters) {
    const hay = String(rec[f.field] ?? '').toLowerCase(), v = String(f.value).toLowerCase();
    const hit = f.op === 'contains' ? hay.includes(v) : f.op === 'not_contains' ? !hay.includes(v) : f.op === 'equals' ? hay === v : new RegExp(`(^|[^\\p{L}\\p{N}])${v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}($|[^\\p{L}\\p{N}])`, 'u').test(hay);
    if (!hit) return false;
  }
  return true;
}
