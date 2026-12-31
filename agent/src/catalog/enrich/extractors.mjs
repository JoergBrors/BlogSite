// Deterministische Extraktion für die Anreicherung (ADR-CATALOG-024): HTML-Metadaten, Open Graph, JSON-LD, Artikeltext, feste Kennungsmuster,
// Link-Erkennung. Keine Skripte, keine frei wählbaren Ausdrücke, begrenzte Eingabegröße. Jeder Wert bekommt eine Herkunft (Provenance).
import { htmlToDoc } from '../extract.mjs';
import { KEY_TYPES } from '../lookup.mjs';

export const MAX_INPUT = 600_000;
export const IDENT = Object.freeze({
  cve: KEY_TYPES.cve,
  ghsa: KEY_TYPES.ghsa,
  adv: KEY_TYPES.adv, // Microsoft-Advisory-Kennung (F-22)
  cwe: { re: /\bCWE-\d{1,5}\b/gi, norm: (v) => v.toUpperCase() },
  mitre_attack: { re: /\bT\d{4}(?:\.\d{3})?\b/g, norm: (v) => v },
});
const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };
const dec = (s) => String(s ?? '').replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e) => { if (e[0] === '#') { const c = e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10); return c > 0 && c < 0x10ffff ? String.fromCodePoint(c) : ' '; } return ENT[e] ?? m; });
const iso = (v) => { if (!v) return null; const t = Date.parse(String(v)); return Number.isFinite(t) ? new Date(t).toISOString() : null; };

/** Kennungen aus Text (nach Typ, normalisiert, ohne Duplikate, höchstens `limit` je Typ) samt Gesamtzahl: kürzen ist erlaubt, stilles Kürzen nicht (F-18). */
export function findIdentifiersDetailed(text, types = ['cve', 'ghsa'], limit = 50) {
  const ids = {}, truncated = {}; const s = String(text ?? '').slice(0, MAX_INPUT);
  for (const t of types) {
    const def = IDENT[t]; if (!def) continue;
    const seen = new Set();
    for (const m of s.match(def.re) ?? []) { seen.add(def.norm(m)); if (seen.size >= 5000) break; } // Zählgrenze: Schutz gegen Texte voller Kennungen
    ids[t] = [...seen].slice(0, limit);
    if (seen.size > limit) truncated[t] = { found: seen.size, kept: limit };
  }
  return { ids, truncated };
}
/** Wie findIdentifiersDetailed, liefert nur die Listen (bestehende Aufrufer). */
export const findIdentifiers = (text, types = ['cve', 'ghsa'], limit = 50) => findIdentifiersDetailed(text, types, limit).ids;
/** Kurzform für MCP/LLM: „cve 50 von 83; ghsa 50 von 60“; leer wenn nichts gekürzt wurde. */
export const truncationNote = (truncated) => Object.entries(truncated ?? {}).map(([t, v]) => `${t} ${v.kept} von ${v.found}`).join('; ');
export const isIdentifier = (type, v) => { const d = IDENT[type]; if (!d) return false; const m = String(v).match(d.re); return !!m && m.length === 1 && m[0] === String(v); };

/** meta-Tags, Open Graph, canonical, <title> (nur Werte, keine Tags). */
export function htmlMeta(html) {
  const h = String(html).slice(0, MAX_INPUT); const meta = {};
  for (const m of h.matchAll(/<meta\b[^>]{0,1000}>/gi)) {
    const t = m[0]; const k = /\b(?:name|property)\s*=\s*["']([^"']{1,60})["']/i.exec(t)?.[1]; const c = /\bcontent\s*=\s*["']([^"']*)["']/i.exec(t)?.[1];
    if (k && c != null && !(k.toLowerCase() in meta)) meta[k.toLowerCase()] = dec(c).trim().slice(0, 500);
  }
  const canonical = /<link\b[^>]*\brel\s*=\s*["']canonical["'][^>]*>/i.exec(h)?.[0];
  const href = canonical ? /\bhref\s*=\s*["']([^"']+)["']/i.exec(canonical)?.[1] : null;
  const title = dec(/<title[^>]*>([\s\S]{0,400}?)<\/title>/i.exec(h)?.[1] ?? '').replace(/\s+/g, ' ').trim();
  return { meta, canonical: href ? dec(href) : null, title };
}

const ART = /^(News|Tech|Blog|Scholarly|Report)?Article$|^BlogPosting$|^Report$/;
/** Artikelfelder aus JSON-LD (nur bekannte Artikeltypen). */
export function jsonLd(html) {
  const h = String(html).slice(0, MAX_INPUT);
  for (const m of h.matchAll(/<script\b[^>]{0,200}?type\s*=\s*["']application\/ld\+json["'][^>]{0,200}>([\s\S]{0,100000}?)<\/script>/gi)) {
    let j; try { j = JSON.parse(m[1]); } catch { continue; }
    const nodes = []; const walk = (x, d = 0) => { if (!x || typeof x !== 'object' || d > 4) return; if (Array.isArray(x)) return x.slice(0, 20).forEach((y) => walk(y, d + 1)); nodes.push(x); if (x['@graph']) walk(x['@graph'], d + 1); };
    walk(j);
    for (const n of nodes) {
      const ty = [].concat(n['@type'] ?? []).map(String);
      if (!ty.some((t) => ART.test(t))) continue;
      const au = [].concat(n.author ?? []).map((a) => (typeof a === 'string' ? a : a?.name)).filter(Boolean).join(', ');
      return { title: n.headline ? String(n.headline).slice(0, 300) : null, description: n.description ? String(n.description).slice(0, 500) : null, author: au ? au.slice(0, 200) : null, publishedAt: iso(n.datePublished), updatedAt: iso(n.dateModified) };
    }
  }
  return null;
}

/** https-Links im Hauptinhalt (main/article, sonst ganze Seite ohne Navigation), absolut, ohne Fragment, ohne Duplikate. */
export function extractLinks(html, baseUrl, limit = 30) {
  let h = String(html).slice(0, MAX_INPUT).replace(/<!--[\s\S]*?-->/g, ' ');
  const main = /<(main|article)\b[^>]{0,500}>([\s\S]{0,300000}?)<\/\1>/i.exec(h); h = main ? main[2] : h.replace(/<(nav|header|footer|aside|form)\b[\s\S]{0,50000}?<\/\1>/gi, ' ');
  const out = new Set();
  for (const m of h.matchAll(/<a\b[^>]*?\bhref\s*=\s*(["'])(.*?)\1/gi)) {
    let u; try { u = new URL(dec(m[2]).trim(), baseUrl); } catch { continue; }
    if (u.protocol !== 'https:' || u.username || u.password) continue;
    u.hash = ''; out.add(u.href.slice(0, 500)); if (out.size >= limit) break;
  }
  return [...out];
}

/**
 * Artikel/Referenzseite: Metadaten, JSON-LD, Textauszug, Kennungen, Links – mit Herkunft je Feld.
 * @param {string} html @param {string} url @param {{title?:boolean,description?:boolean,articleBody?:boolean,author?:boolean,publishedAt?:boolean,updatedAt?:boolean,references?:boolean,identifiers?:string[]}} ex
 */
/**
 * Seitenklassifikation (kein Fachartikel): leere JavaScript-Hülle, Anmeldeseite, Challenge/Bot-Schutz, Einwilligungsseite. Reine Erkennung – keine Umgehung.
 * Nur bei wenig sichtbarem Text (echte Artikel mit Cookie-Hinweis bleiben Artikel). Liefert einen Fehlercode oder null.
 * Codes: challenge · login_required · consent_wall · js_required (alle dauerhaft: der Inhalt ist ohne Browser/Anmeldung nicht verfügbar).
 */
export function classifyPage(html, text, title = '', hasArticleLd = false) {
  const h = String(html).slice(0, MAX_INPUT); const len = String(text ?? '').trim().length; const t = String(title).toLowerCase();
  const head = `${t} ${String(text ?? '').slice(0, 600).toLowerCase()}`;
  if (len < 2000 && (/just a moment|attention required|checking your browser|verify you are (a )?human|enable javascript and cookies to continue|performing security verification|ddos protection by/.test(head) || /cf-chl|chl_page|orchestrate\/(chl|jsch)|px-captcha|captcha-delivery/i.test(h) && len < 600)) return 'challenge';
  if (len < 1500 && (/<input\b[^>]*\btype\s*=\s*["']?password/i.test(h) || /^(sign in|log ?in|anmelden|einloggen|connexion)\b/.test(t))) return 'login_required';
  if (len < 1500 && (/before you continue|consent|cookie (settings|preferences|policy)|datenschutz.?einstellungen|accept (all )?cookies/.test(head) && /cookie|consent|einwilligung|datenschutz/.test(head))) return 'consent_wall';
  const noscript = [...h.matchAll(/<noscript\b[^>]*>([\s\S]{0,2000}?)<\/noscript>/gi)].map((x) => x[1]).join(' ');
  const scripts = [...h.matchAll(/<script\b([^>]*)>/gi)].filter((x) => !/application\/(ld\+json|json)/i.test(x[1])).length; // Datenblöcke zählen nicht als Programm
  const root = /<(div|main|section)\b[^>]*\bid\s*=\s*["'](root|app|__next|__nuxt|app-root)["']|<(app-root|ng-app)\b|\bng-app\b/i.test(h);
  if (((len < 60 || (len < 150 && root)) && scripts >= 1 && !hasArticleLd) || (len < 400 && /enable javascript|javascript (is|must be) (required|enabled)|requires javascript|you need to enable javascript/i.test(`${noscript} ${head}`))) return 'js_required';
  return null;
}

export function extractArticle(html, url, ex, rule = '') {
  const prov = []; const data = {}; const meta = htmlMeta(html); const ld = jsonLd(html); const m = meta.meta;
  const put = (field, cands) => { for (const [v, method] of cands) if (v) { data[field] = v; prov.push({ field, method, source: url, rule, value: String(v).slice(0, 80) }); return; } };
  if (ex.title !== false) put('title', [[ld?.title, 'json-ld'], [m['og:title'], 'meta:og:title'], [m['twitter:title'], 'meta:twitter:title'], [meta.title, 'html:title']]);
  if (ex.description !== false) put('description', [[ld?.description, 'json-ld'], [m['og:description'], 'meta:og:description'], [m.description, 'meta:description']]);
  if (ex.author !== false) put('author', [[ld?.author, 'json-ld'], [m.author, 'meta:author']]);
  if (ex.publishedAt !== false) put('publishedAt', [[ld?.publishedAt, 'json-ld'], [iso(m['article:published_time']), 'meta:article:published_time'], [iso(m['og:article:published_time']), 'meta:og:article:published_time'], [iso(m['date']), 'meta:date'], [iso(m['dcterms.created'] ?? m['dc.date'] ?? m['dcterms.date']), 'meta:dcterms'], [iso(m['ms.date']), 'meta:ms.date'], [iso(m.publish_date ?? m.pubdate), 'meta:publish_date']]);
  if (ex.updatedAt !== false) put('updatedAt', [[ld?.updatedAt, 'json-ld'], [iso(m['article:modified_time']), 'meta:article:modified_time'], [iso(m['og:updated_time']), 'meta:og:updated_time'], [iso(m.updated_at), 'meta:updated_at'], [iso(m['dcterms.modified']), 'meta:dcterms.modified']]);
  if (meta.canonical) { try { const c = new URL(meta.canonical, url); if (c.protocol === 'https:') { data.canonicalUrl = c.href.slice(0, 500); prov.push({ field: 'canonicalUrl', method: 'link:canonical', source: url, rule }); } } catch { /* ungültig: ignorieren */ } }
  const doc = htmlToDoc(html);
  const text = doc.sections.map((s) => `${s.h}\n${s.t}`).join('\n');
  if (ex.articleBody === true && text.trim()) { data.articleBody = text.slice(0, 2000); prov.push({ field: 'articleBody', method: 'article:text(excerpt 2000)', source: url, rule }); } // nur Auszug, kein Volltext
  const { ids: idents, truncated } = findIdentifiersDetailed(`${data.title ?? ''}\n${data.description ?? ''}\n${text}`, ex.identifiers ?? ['cve', 'ghsa']);
  const cut = truncationNote(truncated); if (cut) { data.identifiersIncomplete = cut; data.identifiersTotal = Object.fromEntries(Object.entries(truncated).map(([t, v]) => [t, v.found])); prov.push({ field: 'identifiersIncomplete', method: 'regex:fixed (gekürzt)', source: url, rule, value: cut }); } // F-18: Kürzung ausdrücklich kennzeichnen
  for (const [t, vs] of Object.entries(idents)) for (const v of vs) prov.push({ field: `identifiers.${t}`, method: 'regex:fixed', source: url, rule, value: v });
  let references = [];
  if (ex.references !== false) { references = extractLinks(html, url).filter((l) => l !== url); for (const r of references) prov.push({ field: 'references', method: 'link', source: url, rule, value: r.slice(0, 80) }); }
  return { data, identifiers: idents, references, provenance: prov, text, pageClass: classifyPage(html, text, meta.title, !!ld) };
}
