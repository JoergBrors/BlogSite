// URL-Richtlinie der Anreicherung (ADR-CATALOG-024): identisch für Testlabor und Lauf. Nur https, nur ausdrücklich erlaubte Hosts der Regel,
// jede Weiterleitung wird über safeFetch erneut geprüft (Allowlist, private/lokale Adressen, DNS-Pinning); Größe, Zeit, Weiterleitungen und Inhaltstyp sind begrenzt.
import { governedFetch } from '../../gateway/fetch-governor.mjs';
import { retryAfterOf } from '../../gateway/retry-after.mjs';

const ACCEPT = 'text/html,application/xhtml+xml,application/json;q=0.9,text/plain;q=0.8';

/**
 * @returns {Promise<{code:string,status?:number,contentType?:string,text?:string,bytes?:number,url?:string,ms?:number,etag?:string|null,lm?:string|null}>}
 * Codes: ok, invalid, host_not_allowed, blocked, too_large, too_many_redirects, network, rate_limited, http_<n>, type_not_allowed
 */
export async function fetchPolicy(rawUrl, http, { fetchImpl, resolve, headers = {}, purpose } = {}) {
  let u; try { u = new URL(String(rawUrl)); } catch { return { code: 'invalid' }; }
  if (u.protocol !== 'https:' || u.username || u.password) return { code: 'invalid' };
  const hosts = (http?.allowedHosts ?? []).map((h) => String(h).toLowerCase());
  if (!hosts.includes(u.hostname.toLowerCase())) return { code: 'host_not_allowed' };
  const t0 = Date.now(); let r;
  try {
    r = await governedFetch(u.href, { purpose: purpose ?? 'enrichment', allowHosts: hosts, resolve, fetchImpl, timeoutMs: (http.timeoutSeconds ?? 20) * 1000, maxBytes: http.maxBytes ?? 500_000, maxRedirects: http.maxRedirects ?? 2, headers: { accept: ACCEPT, ...headers } });
  } catch (e) {
    const m = String(e?.message ?? e);
    return { code: e?.code === 'robots_disallowed' ? 'robots_disallowed' : /Erlaubnisliste|gesperrt|Nur HTTPS|Zugangsdaten|nicht auflösbar/.test(m) ? 'blocked' : /zu groß/i.test(m) ? 'too_large' : /Umleitungen/.test(m) ? 'too_many_redirects' : 'network', ms: Date.now() - t0 };
  }
  const ms = Date.now() - t0;
  const hdr = {}; for (const n of ['link', 'www-authenticate', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'ratelimit-limit', 'ratelimit-remaining', 'last-modified', 'etag']) { try { const v = r.headers?.get?.(n); if (v) hdr[n] = String(v).slice(0, 300); } catch { /* ignorieren */ } } // Probe-Hinweise (Pagination, Rate Limit, Authentifizierung)
  const ra = retryAfterOf(r); const raf = ra !== null ? { retryAfterMs: ra } : {}; // F-19
  if (r.status === 429) return { code: 'rate_limited', status: 429, ms, ...raf };
  if (r.status >= 400) return { code: `http_${r.status}`, status: r.status, ms, hdr, ...raf };
  const contentType = String(r.headers?.get?.('content-type') ?? '').split(';')[0].trim().toLowerCase();
  if (!(http.allowedContentTypes ?? ['text/html']).includes(contentType)) return { code: 'type_not_allowed', status: r.status, contentType, ms };
  const g = (n) => { try { return r.headers?.get?.(n) ?? null; } catch { return null; } };
  return { code: 'ok', status: r.status, contentType, text: r.text, bytes: Buffer.byteLength(r.text), url: r.url ?? u.href, ms, hdr, etag: g('etag'), lm: g('last-modified') };
}
