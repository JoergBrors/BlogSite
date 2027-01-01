// Deep Link Fetcher (ADR-CATALOG-015): ruft eine Referenz nur gemäß Link-Richtlinie des Catalogs ab (Hosts/Pfade/Typen/Größe). Jede Weiterleitung wird erneut gegen die Hostliste geprüft (safeFetch).
import { createHash } from 'node:crypto';
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { htmlToDoc, textToDoc, jsonToDoc, contentKind } from './extract.mjs';
import { extractFacts } from './facts.mjs';
import { classifyPage } from './enrich/extractors.mjs';
import { parsePdf, VERSION as PDF_V } from './adapters/pdf.mjs';
import { parseTables, VERSION as TABLE_V } from './adapters/html-table.mjs';

const TRACKING = /^(utm_[a-z]+|fbclid|gclid|mc_eid|mc_cid|ref_src)$/i;
/** Einheitliche Normalisierung für Link-Kandidaten: nur https ohne Zugangsdaten, ohne Fragment und Tracking-Parameter. Gleiche Regel im Worker, im Dry-Run und vor dem Abruf (sonst gelten Duplikate als verschiedene Dokumente). @returns {string|null} */
export function normalizeLink(raw, base) {
  let u; try { u = new URL(String(raw).trim(), base); } catch { return null; } // relative Adressen nur mit Basis (ADR-CATALOG-031)
  if (u.protocol !== 'https:' || u.username || u.password || !u.hostname) return null;
  u.hash = ''; for (const k of [...u.searchParams.keys()]) if (TRACKING.test(k)) u.searchParams.delete(k);
  u.hostname = u.hostname.replace(/\.$/, '').toLowerCase();
  return u.href;
}

/** Hash der Link-Richtlinie (Hosts, Pfade, Typen, Grenzen): Änderungen machen gespeicherte Abrufergebnisse ungültig (Cache-Invalidierung). */
export function linkPolicyHash(p) {
  const s = (a) => [...(a ?? [])].map(String).sort();
  const base = { e: p?.enabled === true, h: s(p?.hosts), p: s(p?.paths), t: s(p?.types ?? ['html', 'json', 'text']), l: p?.maxLinks ?? 2, b: p?.maxBytes ?? 1_000_000 };
  const ext = {}; // neue Felder nur wenn gesetzt: alte Richtlinien behalten ihren Hash (keine Invalidierung)
  if (p?.exactPaths?.length) ext.x = s(p.exactPaths); if (p?.exclude?.length) ext.n = s(p.exclude); if (p?.excludePatterns?.length) ext.xp = s(p.excludePatterns); if (p?.prefer?.length) ext.pf = p.prefer.map((x) => `${x.match}:${x.weight}`).sort(); if (p?.classify) ext.cl = JSON.stringify(p.classify); for (const [k, f] of [['maxDepth', 'd'], ['maxRequests', 'r'], ['maxTotalBytes', 'tb'], ['maxRunSeconds', 's']]) if (p?.[k] != null) ext[f] = p[k];
  return createHash('sha256').update(JSON.stringify({ ...base, ...ext })).digest('hex').slice(0, 12);
}

/** Prüfung einer Adresse gegen die Richtlinie – dieselbe Regel wie serverseitig (Host exakt, Pfad als Präfix; leere Pfadliste = alle Pfade). @returns {string|null} Fehlercode oder null */
/** Dateiendungen, die nie als Dokument abgerufen werden (Bilder, Medien, Archive, Skripte, Office): Ausschluss VOR dem HTTP-Abruf (Spiegel: LinkPolicy::MEDIA_EXTENSIONS). PDF nur, wenn die Richtlinie den Typ pdf erlaubt. */
export const MEDIA_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'avif', 'heic', 'mp3', 'wav', 'ogg', 'mp4', 'webm', 'mov', 'avi', 'mkv', 'zip', 'gz', 'tar', '7z', 'rar', 'exe', 'msi', 'dmg', 'css', 'js', 'map', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];
export function policyCheck(policy, url) {
  let u; try { u = new URL(url); } catch { return 'invalid'; }
  if (u.protocol !== 'https:' || u.username || u.password) return 'invalid';
  if (!(policy?.enabled && (policy.hosts ?? []).includes(u.hostname.toLowerCase()))) return 'host_not_allowed';
  const path = u.pathname; const ext = /\.([a-z0-9]{1,5})$/i.exec(path)?.[1]?.toLowerCase(); if (ext && MEDIA_EXTENSIONS.includes(ext)) return 'media_excluded'; if (ext === 'pdf' && !(policy.types ?? []).includes('pdf')) return 'type_not_allowed';
  if ((policy.exclude ?? []).some((x) => path.startsWith(x))) return 'excluded'; // Ausschlüsse gewinnen immer
  const low = path.toLowerCase(); if ((policy.excludePatterns ?? []).some((x) => low.includes(x))) return 'excluded_pattern';
  const pre = policy.paths ?? []; const exact = policy.exactPaths ?? []; const trim = (x) => x.replace(/\/+$/, '');
  if ((pre.length || exact.length) && !exact.some((e) => trim(path) === trim(e)) && !pre.some((p) => path.startsWith(p))) return 'path_not_allowed';
  return null;
}

/**
 * Link-Kandidaten eines Datensatzes wählen: zuerst normalisieren und gegen die Richtlinie prüfen, erst danach auf maxLinks begrenzen
 * (sonst verbrauchen Seitenrahmen-Links fremder Hosts die Grenze und es bleibt kein zulässiger Link übrig).
 * @param {object} policy @param {string[]} urls in Prioritätsreihenfolge (canonical_url, Belege, Anreicherungs-Referenzen) @param {{excludeUrl?:string}} [o]
 * @returns {{eligible:string[], skipped:Record<string,number>, candidates:number}}
 */
export function selectLinks(policy, urls, o = {}) {
  const skipped = {}; const seen = new Set(); const eligible = []; const bump = (k) => { skipped[k] = (skipped[k] ?? 0) + 1; }; let candidates = 0;
  const pref = (policy?.prefer ?? []); const boost = (url, text) => { let s = 0; const hay = `${(() => { try { return new URL(url, o.base).pathname; } catch { return String(url); } })()} ${text ?? ''}`.toLowerCase(); for (const p of pref) if (hay.includes(p.match)) s += p.weight; return s; }; // Priorisierung nach Textbausteinen in Pfad und Linktext
  const list = (urls ?? []).map((x, i) => (typeof x === 'string' ? { url: x, score: boost(x, ''), i } : x && typeof x.url === 'string' ? { url: x.url, score: (Number(x.score) || 0) + boost(x.url, x.text), i, text: x.text } : null)).filter(Boolean).sort((a, b) => b.score - a.score || a.i - b.i); // Relevanz zuerst, sonst Eingangsreihenfolge
  const xp = policy?.excludePatterns ?? [];
  for (const { url: raw, text } of list) {
    candidates++;
    if (text && xp.some((x) => String(text).toLowerCase().includes(x))) { bump('excluded_pattern'); continue; } // andere Klasse laut Linktext
    const n = normalizeLink(raw, o.base); if (!n) { bump('invalid'); continue; }
    if (seen.has(n)) { bump('duplicate'); continue; } seen.add(n);
    const c = policyCheck(policy, n); if (c) { bump(c); continue; } // ausgeschlossene Klassen/Pfade zählen nie auf das Budget (maxLinks)
    if (eligible.length >= (policy.maxLinks ?? 2)) { bump('limit'); continue; }
    eligible.push(n);
  }
  return { eligible, skipped, candidates };
}

/**
 * Dokumentklassifikation aus der Link-Richtlinie (`classify`): Dokumenttyp und Klasse über Textbausteine in Pfad/Titel, Saison als erste Jahreszahl 19xx/20xx in Pfad, sonst Titel.
 * Unbekanntes bleibt weggelassen (nie geraten). @returns {{docType?:string, docClass?:string, season?:number}}
 */
export const docCtx = (doc) => ({ heading: doc?.sections?.[0]?.h ?? '', caption: (doc?.tables ?? []).map((t) => t.heading ?? t.caption ?? '').join(' ') });
export function classifyDoc(policy, url, title = '', ctx = {}) {
  const c = policy?.classify; if (!c) return {}; let path = ''; try { path = new URL(url).pathname; } catch { /* ohne Pfad */ }
  const parts = { url: path, title, heading: ctx.heading ?? '', caption: ctx.caption ?? '' }; const from = c.from?.length ? c.from : ['url', 'title']; const hay = from.map((k) => parts[k] ?? '').join(' ').toLowerCase(); const out = {};
  for (const [k, f] of [['docType', 'docType'], ['class', 'docClass']]) {
    const hits = [...new Set(Object.entries(c[k] ?? {}).filter(([m]) => hay.includes(m)).map(([, v]) => v))];
    if (k === 'class' && c.multiClass && hits.length > 1) out.docClass = c.multiClass; // klassenübergreifendes Dokument: als solches ausweisen, nie eine Klasse raten
    else if (hits.length) out[f] = hits[0];
  }
  if (c.season) { // Saison nie aus Upload-Ordnern (/uploads/2024/05/) oder mehrdeutig ableiten: nur ein eindeutiges Jahr in den gewählten Quellen
    const re = /(?:^|[^0-9])((?:19|20)\d{2})(?![0-9])/g; const ys = new Set();
    for (const k of from) { const t = k === 'url' ? path.replace(/\/uploads\/\d{4}\/\d{2}\//gi, '/') : parts[k]; for (const m of String(t).matchAll(re)) ys.add(Number(m[1])); }
    if (c.seasonPattern) { try { const m = new RegExp(c.seasonPattern, 'i').exec(`${path} ${title}`); if (m?.[1]) { ys.clear(); ys.add(Number(m[1])); } } catch { /* ungültig: ignoriert */ } }
    if (ys.size === 1) out.season = [...ys][0]; else if (ys.size > 1) out.seasonAmbiguous = [...ys].sort();
  }
  return out;
}

/** @returns {Promise<{code:string, doc?:{url,title,type,hash,sections,facts}}>} Codes: ok, invalid, host_not_allowed, path_not_allowed, type_not_allowed, blocked, too_large, network, http_<n>, format */
export async function fetchReference(url, policy, { fetchImpl, resolve, observe, gate, purpose } = {}) {
  const bad = policyCheck(policy, url); if (bad) return { code: bad };
  const u = new URL(url); let r;
  try { r = await governedFetch(u.href, { purpose: purpose ?? 'deeplink', allowHosts: policy.hosts, resolve, fetchImpl, ...(observe ? { observe } : {}), ...(gate ? { gate } : {}), timeoutMs: 15000, maxBytes: policy.maxBytes ?? 1_000_000, headers: { accept: `text/html,application/json,text/plain,text/markdown${(policy.types ?? []).includes('pdf') ? ',application/pdf' : ''}` } }); }
  catch (e) { return { code: e?.fixture || /fixture_missing/.test(String(e?.message)) ? 'fixture_missing' : e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten/.test(String(e.message)) ? 'blocked' : /zu groß/i.test(String(e.message)) ? 'too_large' : 'network' }; }
  if (r.status >= 400) return { code: `http_${r.status}` };
  const ct = r.headers?.get?.('content-type'); const type = /application\/pdf/i.test(ct ?? '') ? 'pdf' : contentKind(ct); // PDF nur, wenn die Richtlinie den Typ ausdrücklich erlaubt
  if (!type || !(policy.types ?? ['html', 'json', 'text']).includes(type)) return { code: 'type_not_allowed' };
  if (type === 'pdf') { // eigener Minimal-Parser (ADR-CATALOG-031): gescannt/verschlüsselt/zu groß ⇒ eindeutiger Code, nie erfundener Text
    const p = parsePdf(r.body ?? Buffer.alloc(0), { maxBytes: policy.maxBytes ?? 1_000_000 }); const map = { not_extractable: 'not_extractable', encrypted: 'encrypted', too_large: 'too_large', not_pdf: 'format', unsupported: 'pdf_unsupported' };
    if (map[p.status]) return { code: map[p.status], bytes: r.body?.length ?? 0 };
    const sections = p.pages.filter((x) => x.text).map((x) => ({ h: `Seite ${x.n}`, t: x.text.slice(0, 20_000) })); if (!sections.length) return { code: 'not_extractable', bytes: r.body?.length ?? 0 };
    return { code: 'ok', doc: { url: u.href, title: p.meta.title || u.pathname.split('/').pop() || u.hostname, type: 'pdf', hash: createHash('sha256').update(r.body).digest('hex'), sections, facts: [], extraction: p.status === 'partial' ? 'partial' : 'ok', adapterVersion: PDF_V, bytes: r.body.length, pages: p.pages.length }, bytes: r.body.length, rawPdf: r.body };
  }
  const d = type === 'html' ? htmlToDoc(r.text) : type === 'json' ? jsonToDoc(r.text) : textToDoc(r.text, type === 'markdown');
  if (!d || !d.sections.length) return { code: 'format' };
  if (type === 'html') { const cls = classifyPage(r.text, d.sections.map((x) => `${x.h} ${x.t}`).join('\n'), d.title, /"@type"\s*:\s*"(News)?Article"/i.test(r.text)); if (cls) return { code: cls }; } // JS-Hülle, Anmeldung, Challenge, Einwilligung: nie als Dokument ablegen (F-24)
  const facts = extractFacts({ title: d.title, summary: d.sections.slice(0, 8).map((s) => s.t).join('\n').slice(0, 6000), canonical_url: u.href });
  const tables = type === 'html' ? parseTables(r.text, { maxTables: 10 }).map((t) => ({ heading: t.heading, header: t.header, rowCount: t.rows.length, rows: t.rows.slice(0, 20) })) : []; // Tabellenstruktur statt Fließtext (M8)
  const bytes = Buffer.byteLength(r.text);
  return { code: 'ok', doc: { url: u.href, title: d.title, type, hash: createHash('sha256').update(r.text).digest('hex'), sections: d.sections, truncation: d.truncation, facts, extraction: d.truncation?.truncated ? 'partial' : 'ok', adapterVersion: type === 'html' ? TABLE_V : '1', bytes, ...(tables.length ? { tables } : {}) }, bytes, ...(type === 'html' ? { links: extractHtmlLinks(r.text, u.href, { max: 60 }), raw: r.text } : {}) };
}

/**
 * Link-Kandidaten aus einer HTML-Seite (ADR-CATALOG-031): relative Adressen werden gegen `<base href>` bzw. die Seitenadresse aufgelöst; Links in Navigation, Kopf-/Fußbereich und
 * Randspalten zählen weniger als Links im Inhalt; PDF-Adressen und Links mit Text gewinnen. Reine Funktion, kein Netz.
 * @returns {{url:string, text:string, score:number, region:'content'|'chrome'}[]} nach Relevanz sortiert, ohne Duplikate
 */
export function extractHtmlLinks(html, pageUrl, { max = 200 } = {}) {
  const src = String(html ?? '').replace(/<!--[\s\S]*?-->/g, '').replace(/<(script|style)\b[\s\S]*?<\/\1>/gi, ''); let base = pageUrl;
  const b = /<base\b[^>]*\bhref\s*=\s*["']([^"']+)["']/i.exec(src); if (b) { try { base = new URL(b[1], pageUrl).href; } catch { /* Basis ungültig: Seitenadresse */ } }
  const chrome = []; for (const m of src.matchAll(/<(nav|header|footer|aside)\b[\s\S]*?<\/\1>/gi)) chrome.push([m.index, m.index + m[0].length]);
  const out = []; const seen = new Set();
  for (const m of src.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/gi)) {
    const h = /\bhref\s*=\s*("([^"]*)"|'([^']*)')/i.exec(m[1]); if (!h) continue; const n = normalizeLink((h[2] ?? h[3]).replace(/&amp;/g, '&'), base); if (!n || seen.has(n)) continue; seen.add(n);
    const text = m[2].replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 120); const inChrome = chrome.some(([a, z]) => m.index >= a && m.index < z);
    const score = (inChrome ? 0 : 2) + (text.length > 3 ? 1 : 0) + (/\.pdf($|\?)/i.test(n) ? 1 : 0); out.push({ url: n, text, score, region: inChrome ? 'chrome' : 'content' });
  }
  return out.map((x, i) => ({ ...x, i })).sort((a, b) => b.score - a.score || a.i - b.i).slice(0, max).map(({ i, ...x }) => x);
}
