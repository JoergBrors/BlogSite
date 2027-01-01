// Catalog-Engine (ADR-CATALOG-003/004): Abruf (SSRF-geschützt) → Parse → Map → Filter → Normalize → Dedupe. Ergebnisse sind unvertrauenswürdige Daten.
import { retryAfterOf, MAX_INLINE_WAIT_MS, withJitter } from '../gateway/retry-after.mjs';
import { extractFacts } from './facts.mjs';
import { createHash } from 'node:crypto';
import { classifyError, diagnose, httpCode, TRANSPORT_CODES } from '../gateway/transport.mjs';
import { governedFetch } from '../gateway/fetch-governor.mjs';
import { parseSource, normalizeItem, applyFilters } from './adapters.mjs';

export const MAX_BODY = 5_000_000, MAX_RECORDS = 200, MAX_RECORDS_LIMIT = 500; // je Quelle über source.maxRecords bis 500 anhebbar (F-02), sonst 200
const ACCEPT = { rss: 'application/rss+xml, application/xml, text/xml', atom: 'application/atom+xml, application/xml, text/xml', json: 'application/json', csv: 'text/csv, text/plain' };
const sha = (s) => createHash('sha256').update(s).digest('hex').slice(0, 16);

/**
 * @param {{id:string,type:string,url:string,trust?:string,rules?:{map?:object,filter?:object[],items?:string}}} source
 * @param {{fetchOpts?:object, prevShape?:string|null, now?:()=>number}} o
 * @returns {Promise<{code:string, records:object[], shape:string|null, drift:boolean, dropped:number}>}
 */
/** `memo` (Map je Zyklus): dieselbe Quelle (Typ+URL) in mehreren Catalogs wird nur einmal abgerufen (ADR-CATALOG-013). */
export async function runSource(source, { fetchOpts: fo = {}, prevShape = null, memo = null, cond = null, sleep = (ms) => new Promise((r) => setTimeout(r, ms)), retries = 2, retry429 = true } = {}) {
  const { memo: _m, ...fetchOpts } = fo;
  const t0 = Date.now(); const res = { code: 'ok', records: [], shape: null, drift: false, dropped: 0, total: 0, dups: 0, filtered: 0, invalid: 0, ms: 0 };
  let u; try { u = new URL(source.url); } catch { return { ...res, code: 'invalid' }; }
  if (source.lookup && /[{}]|%7B/i.test(source.url)) return { ...res, code: 'lookup_needs_key' }; // Lookup-Quellen werden nur mit einer Kennung abgerufen (lookup.mjs)
  let r;
  const mk = `${source.type}|${source.url}|${cond?.etag ?? ''}|${cond?.lm ?? ''}`; // Bedingungen gehören zum Schlüssel: ein neuer Catalog ohne Stand bekommt nie ein fremdes 304
  try { const once = () => governedFetch(source.url, { purpose: source.lookup ? 'lookup' : 'catalog', auth: source.auth, allowHosts: [u.hostname, u.hostname.startsWith('www.') ? u.hostname.slice(4) : 'www.' + u.hostname], timeoutMs: 15000, maxBytes: MAX_BODY, headers: { accept: ACCEPT[source.type] ?? '*/*', 'accept-encoding': 'gzip, br', ...(cond?.etag ? { 'if-none-match': cond.etag } : {}), ...(cond?.lm ? { 'if-modified-since': cond.lm } : {}) }, ...fetchOpts });
    const backoff = (i) => Math.round(500 * 2 ** i * (0.5 + Math.random())); // Backoff mit Jitter
    const call = async () => { for (let i = 0; ; i++) { try { const x = await once(); if ((x.status === 429 ? retry429 : x.status >= 500) && i < retries) { const ra = retryAfterOf(x); if (ra !== null && ra > MAX_INLINE_WAIT_MS) return x; /* zu lang: nicht im Lauf warten, Sperrzeit wird gespeichert */ await sleep(ra !== null ? withJitter(ra) : backoff(i)); continue; } return x; } catch (e) { if (i >= retries || e?.code === 'robots_disallowed' || /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten|zu groß|too large|maxBytes/i.test(String(e.message))) throw e; await sleep(backoff(i)); } } };
    if (memo) { if (!memo.has(mk)) memo.set(mk, call()); r = await memo.get(mk); } else r = await call(); }
  catch (e) { const c = classifyError(e); return { ...res, code: e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten/.test(String(e.message)) ? 'blocked' : /zu groß|too large|maxBytes/i.test(String(e.message)) ? 'too_large' : 'network', transport: diagnose({ url: source.url, classified: c, ms: Date.now() - t0 }) }; }
  const hv = (n) => { try { return r.headers?.get?.(n) ?? null; } catch { return null; } };
  res.etag = hv('etag'); res.lm = hv('last-modified');
  if (r.status === 304) return { ...res, code: 'not_modified', ms: Date.now() - t0 };
  const ra = retryAfterOf(r); const raf = ra !== null ? { retryAfterMs: ra } : {}; // F-19: Wartezeit des Servers für die gespeicherte Wiederholung
  if (r.status === 429) return { ...res, code: 'rate_limited', ...raf };
  if (r.status >= 400) return { ...res, code: `http_${r.status}`, ...raf, transport: diagnose({ url: source.url, classified: { code: httpCode(r.status), ...(TRANSPORT_CODES[httpCode(r.status)] ?? {}), causes: [] }, status: r.status, ms: Date.now() - t0 }) };
  if (!String(r.text ?? '').trim()) return { ...res, code: 'empty_response', transport: diagnose({ url: source.url, classified: { code: 'empty_response', ...TRANSPORT_CODES.empty_response, causes: [] }, status: r.status, bytes: 0, ms: Date.now() - t0 }) };
  let parsed;
  try { parsed = parseSource(source.type, r.text, source.lookup ? { ...(source.rules ?? {}), single: true } : (source.rules ?? {})); } catch (e) { return { ...res, code: e.code ?? 'format' }; }
  res.total = parsed.items.length; const shape = sha(parsed.shape.join('|')); res.shape = shape; res.drift = prevShape != null && prevShape !== shape;
  const feed = source.type === 'rss' || source.type === 'atom';
  const seen = new Set(); const out = [];
  for (const it of parsed.items) {
    const rec = normalizeItem(it, source, source.rules?.map ?? {}, { feed, detectLinks: source.rules?.detectLinks === true });
    if (!rec) { res.dropped++; res.invalid++; continue; }
    const fx = extractFacts(rec); if (fx.length) rec.facts = fx;
    if (!applyFilters(rec, source.rules?.filter ?? [])) { res.dropped++; res.filtered++; continue; }
    if (seen.has(rec.external_id)) { res.dropped++; res.dups++; continue; } seen.add(rec.external_id); out.push(rec);
  }
  if (parsed.items.length && !out.length && res.dropped === parsed.items.length && !(source.rules?.filter ?? []).length) return { ...res, code: 'schema' }; // Zuordnung liefert nichts (z. B. Feld umbenannt)
  out.sort((a, b) => String(b.published_at ?? '').localeCompare(String(a.published_at ?? '')));
  const cap = Number.isInteger(source.maxRecords) && source.maxRecords >= 1 ? Math.min(source.maxRecords, MAX_RECORDS_LIMIT) : MAX_RECORDS;
  res.records = out.slice(0, cap); res.ms = Date.now() - t0; return res;
}
