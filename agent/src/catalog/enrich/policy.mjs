// URL-Richtlinie der Anreicherung (ADR-CATALOG-024): identisch für Testlabor und Lauf. Nur https, nur ausdrücklich erlaubte Hosts der Regel,
// jede Weiterleitung wird über safeFetch erneut geprüft (Allowlist, private/lokale Adressen, DNS-Pinning); Größe, Zeit, Weiterleitungen und Inhaltstyp sind begrenzt.
import { governedFetch } from '../../gateway/fetch-governor.mjs';
import { retryAfterOf } from '../../gateway/retry-after.mjs';
import { classifyError, diagnose, httpCode, TRANSPORT_CODES } from '../../gateway/transport.mjs';

/** Transportcode → bisheriger Code (Kompatibilität der Verbraucher); die genaue Ursache steht in `transport`. */
const LEGACY = { ssrf_blocked: 'blocked', host_not_allowed: 'blocked', invalid_url: 'blocked', too_large: 'too_large', too_many_redirects: 'too_many_redirects', robots_disallowed: 'robots_disallowed' };
const backoffMs = (i) => Math.round(400 * 2 ** i * (0.5 + Math.random()));

const ACCEPT = 'text/html,application/xhtml+xml,application/json;q=0.9,text/plain;q=0.8';

/**
 * @returns {Promise<{code:string,status?:number,contentType?:string,text?:string,bytes?:number,url?:string,ms?:number,etag?:string|null,lm?:string|null}>}
 * Codes: ok, invalid, host_not_allowed, blocked, too_large, too_many_redirects, network, rate_limited, http_<n>, type_not_allowed
 */
export async function fetchPolicy(rawUrl, http, { fetchImpl, resolve, observe, gate, headers = {}, purpose, retries = 2, retryStatus = false, sleep = (ms) => new Promise((r) => setTimeout(r, ms)), deadline = null } = {}) {
  let u; try { u = new URL(String(rawUrl)); } catch { return { code: 'invalid' }; }
  if (u.protocol !== 'https:' || u.username || u.password) return { code: 'invalid' };
  const hosts = (http?.allowedHosts ?? []).map((h) => String(h).toLowerCase());
  if (!hosts.includes(u.hostname.toLowerCase())) return { code: 'host_not_allowed' };
  const t0 = Date.now(); let r; let attempts = 0; let lastBytes = 0;
  const obs = (ev) => { if (!ev.error) lastBytes = ev.bytes ?? 0; observe?.(ev); };
  for (;;) { // begrenzte Wiederholungen mit Backoff nur bei vorübergehenden Fehlern; Sicherheitsverletzungen und Budgetende nie
    attempts++;
    try {
      r = await governedFetch(u.href, { purpose: purpose ?? 'enrichment', allowHosts: hosts, resolve, fetchImpl, observe: obs, gate, timeoutMs: (http.timeoutSeconds ?? 20) * 1000, maxBytes: http.maxBytes ?? 500_000, maxRedirects: http.maxRedirects ?? 2, headers: { accept: ACCEPT, ...headers } });
    } catch (e) {
      const c = classifyError(e);
      if (c.retryable && attempts <= retries && !(deadline && Date.now() + backoffMs(attempts - 1) > deadline)) { await sleep(backoffMs(attempts - 1)); continue; }
      return { code: LEGACY[c.code] ?? 'network', ms: Date.now() - t0, transport: diagnose({ url: u.href, classified: c, bytes: lastBytes, ms: Date.now() - t0, attempts }) };
    }
    if (retryStatus && r.status >= 500 && attempts <= retries && !(deadline && Date.now() + backoffMs(attempts - 1) > deadline)) { await sleep(backoffMs(attempts - 1)); continue; }
    break;
  }
  const ms = Date.now() - t0;
  const tp = (code, extra = {}) => ({ transport: diagnose({ url: u.href, classified: { code, ...(TRANSPORT_CODES[code] ?? TRANSPORT_CODES.network), causes: [] }, status: r.status, bytes: Buffer.byteLength(r.text ?? ''), ms, attempts, ...extra }) });
  const hdr = {}; for (const n of ['link', 'www-authenticate', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'ratelimit-limit', 'ratelimit-remaining', 'last-modified', 'etag']) { try { const v = r.headers?.get?.(n); if (v) hdr[n] = String(v).slice(0, 300); } catch { /* ignorieren */ } } // Probe-Hinweise (Pagination, Rate Limit, Authentifizierung)
  const ra = retryAfterOf(r); const raf = ra !== null ? { retryAfterMs: ra } : {}; // F-19
  if (r.status === 429) return { code: 'rate_limited', status: 429, ms, ...raf, ...tp('rate_limited') };
  if (r.status >= 400) return { code: `http_${r.status}`, status: r.status, ms, hdr, ...raf, ...tp(httpCode(r.status)) };
  const contentType = String(r.headers?.get?.('content-type') ?? '').split(';')[0].trim().toLowerCase();
  if (!(http.allowedContentTypes ?? ['text/html']).includes(contentType)) return { code: 'type_not_allowed', status: r.status, contentType, ms, ...tp('type_not_allowed') };
  if (!String(r.text ?? '').trim()) return { code: 'empty_response', status: r.status, contentType, ms, bytes: 0, ...tp('empty_response') };
  const g = (n) => { try { return r.headers?.get?.(n) ?? null; } catch { return null; } };
  return { code: 'ok', attempts, status: r.status, contentType, text: r.text, bytes: Buffer.byteLength(r.text), url: r.url ?? u.href, ms, hdr, etag: g('etag'), lm: g('last-modified') };
}
