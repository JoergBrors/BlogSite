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
  if (p?.exactPaths?.length) ext.x = s(p.exactPaths); if (p?.exclude?.length) ext.n = s(p.exclude); for (const [k, f] of [['maxDepth', 'd'], ['maxRequests', 'r'], ['maxTotalBytes', 'tb'], ['maxRunSeconds', 's']]) if (p?.[k] != null) ext[f] = p[k];
  return createHash('sha256').update(JSON.stringify({ ...base, ...ext })).digest('hex').slice(0, 12);
}

/** Prüfung einer Adresse gegen die Richtlinie – dieselbe Regel wie serverseitig (Host exakt, Pfad als Präfix; leere Pfadliste = alle Pfade). @returns {string|null} Fehlercode oder null */
export function policyCheck(policy, url) {
  let u; try { u = new URL(url); } catch { return 'invalid'; }
  if (u.protocol !== 'https:' || u.username || u.password) return 'invalid';
  if (!(policy?.enabled && (policy.hosts ?? []).includes(u.hostname.toLowerCase()))) return 'host_not_allowed';
  const path = u.pathname; if ((policy.exclude ?? []).some((x) => path.startsWith(x))) return 'excluded'; // Ausschlüsse gewinnen immer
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
  const list = (urls ?? []).map((x, i) => (typeof x === 'string' ? { url: x, score: 0, i } : x && typeof x.url === 'string' ? { url: x.url, score: Number(x.score) || 0, i } : null)).filter(Boolean).sort((a, b) => b.score - a.score || a.i - b.i); // Relevanz zuerst, sonst Eingangsreihenfolge
  for (const { url: raw } of list) {
    candidates++;
    const n = normalizeLink(raw, o.base); if (!n) { bump('invalid'); continue; }
    if (seen.has(n)) { bump('duplicate'); continue; } seen.add(n);
    const c = policyCheck(policy, n); if (c) { bump(c); continue; }
    if (eligible.length >= (policy.maxLinks ?? 2)) { bump('limit'); continue; }
    eligible.push(n);
  }
  return { eligible, skipped, candidates };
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
  return { code: 'ok', doc: { url: u.href, title: d.title, type, hash: createHash('sha256').update(r.text).digest('hex'), sections: d.sections, facts, extraction: 'ok', adapterVersion: type === 'html' ? TABLE_V : '1', bytes, ...(tables.length ? { tables } : {}) }, bytes, ...(type === 'html' ? { links: extractHtmlLinks(r.text, u.href, { max: 60 }), raw: r.text } : {}) };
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
