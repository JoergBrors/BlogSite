// Einheitliche Fetch Policy (ADR-CATALOG-030, AP14): EIN Weg für alle ausgehenden Abrufe von Quellenprüfung, Dry-Run, Catalog, Lookup, Enrichment, Deep Link und Entdeckung.
// Baut auf safeFetch (SSRF, Allowlist, DNS-Pinning, Größe, Zeit, Weiterleitungen) und hostauth (hostgebundene Schlüssel) auf und ergänzt:
//  · transparenter, versionierter User-Agent mit Zweck · hostbezogene Pausen · Retry-After-Sperre je Host · robots.txt (RFC 9309) · kurzlebiger Cache (Cache-Control)
//  · harte Obergrenzen für Zeit, Größe und Weiterleitungen · Zähler je Host und Zweck.
// Mit eingespeister fetch-Funktion (Tests, Fixtures, Replay) laufen Pausen, robots.txt und Cache NICHT (es gibt kein Netz); UA, Zweck, Grenzen und Schlüsselbindung gelten immer.
import { readFileSync } from 'node:fs';
import { safeFetch } from './ssrf.mjs';
import { parseRetryAfter, MAX_INLINE_WAIT_MS } from './retry-after.mjs';
import { authHeaders, effectiveInterval } from '../catalog/hostauth.mjs';

export const PURPOSES = Object.freeze(['probe', 'dryrun', 'catalog', 'lookup', 'enrichment', 'deeplink', 'discovery', 'crawl']);
export const CAPS = Object.freeze({ timeoutMs: 60_000, maxBytes: 10_000_000, maxRedirects: 5 });
export const DEFAULTS = Object.freeze({ minIntervalMs: 1000, robots: 'enforce', robotsTtlMs: 24 * 3_600_000, robotsErrorTtlMs: 600_000, cacheMaxAgeCapMs: 600_000, cacheEntries: 100, cacheMaxBytes: 512_000 });
export const AGENT_VERSION = (() => { try { return String(JSON.parse(readFileSync(new URL('../../package.json', import.meta.url), 'utf8')).version ?? '0'); } catch { return '0'; } })();
export const userAgent = (purpose) => `BlogSite-Agent/${AGENT_VERSION} (+purpose=${PURPOSES.includes(purpose) ? purpose : 'unspecified'})`;
const AGENT_TOKEN = 'blogsite-agent';

/** robots.txt (RFC 9309) auswerten: Gruppe des Agenten, sonst „*“; längste passende Regel gewinnt, Allow gewinnt bei Gleichstand. */
export function parseRobots(text) {
  const groups = []; let cur = null; let lastWasAgent = false;
  for (const raw of String(text ?? '').slice(0, 500_000).split(/\r?\n/)) {
    const line = raw.replace(/#.*$/, '').trim(); const m = /^([A-Za-z-]+)\s*:\s*(.*)$/.exec(line); if (!m) continue;
    const k = m[1].toLowerCase(), v = m[2].trim();
    if (k === 'user-agent') { if (!cur || !lastWasAgent) { cur = { agents: [], rules: [] }; groups.push(cur); } cur.agents.push(v.toLowerCase()); lastWasAgent = true; continue; }
    lastWasAgent = false; if (!cur) continue;
    if (k === 'allow' || k === 'disallow') cur.rules.push({ allow: k === 'allow', path: v });
  }
  const own = groups.filter((g) => g.agents.some((a) => (a !== '*' && a.length > 0 && AGENT_TOKEN.startsWith(a)))); const star = groups.filter((g) => g.agents.includes('*'));
  return { rules: (own.length ? own : star).flatMap((g) => g.rules), specific: own.length > 0 };
}
const rx = (p) => new RegExp('^' + p.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\\\$$/, '$'));
export function robotsAllows(parsed, pathAndQuery) {
  let best = null;
  for (const r of parsed.rules) { if (r.path === '' || !rx(r.path).test(pathAndQuery)) continue; if (!best || r.path.length > best.path.length || (r.path.length === best.path.length && r.allow)) best = r; }
  return !best || best.allow;
}

/** @param {{now?:()=>number, sleep?:(ms:number)=>Promise<void>, env?:object, config?:object, force?:boolean, rawFetch?:Function}} o */
export function createGovernor(o = {}) {
  const now = o.now ?? Date.now, sleep = o.sleep ?? ((ms) => new Promise((r) => setTimeout(r, ms))), env = o.env ?? process.env, cfg = { ...DEFAULTS, ...(o.config ?? {}) };
  const raw = o.rawFetch ?? safeFetch;
  const lastAt = new Map(), cooldown = new Map(), robots = new Map(), cache = new Map(), chain = new Map(), stat = {};
  const bump = (host, purpose, k, n = 1) => { const s = (stat[host] ??= {}); const p = (s[purpose] ??= { requests: 0, cacheHits: 0, robotsBlocked: 0, cooldownHits: 0, waitedMs: 0, errors: 0 }); p[k] += n; };

  async function robotsFor(origin, host, resolve) {
    const hit = robots.get(origin); if (hit && hit.until > now()) return hit;
    let entry;
    try {
      const r = await raw(origin + '/robots.txt', { allowHosts: [host], resolve, timeoutMs: 10_000, maxBytes: 500_000, maxRedirects: 3, headers: { accept: 'text/plain', 'user-agent': userAgent('crawl') } });
      if (r.status >= 200 && r.status < 300) entry = { parsed: parseRobots(r.text), status: r.status, until: now() + cfg.robotsTtlMs };
      else if (r.status >= 400 && r.status < 500) entry = { parsed: { rules: [], specific: false }, status: r.status, until: now() + cfg.robotsTtlMs }; // 4xx: keine Beschränkung (RFC 9309 §2.3.1.3)
      else entry = { parsed: { rules: [{ allow: false, path: '/' }], specific: false }, status: r.status, until: now() + cfg.robotsErrorTtlMs, unreachable: true }; // 5xx: vorsichtig sperren, bald erneut prüfen
    } catch { entry = { parsed: { rules: [{ allow: false, path: '/' }], specific: false }, status: 0, until: now() + cfg.robotsErrorTtlMs, unreachable: true }; }
    robots.set(origin, entry); return entry;
  }

  /** Eine Anfrage je Host zur Zeit, mit Mindestabstand (Warteschlange je Host). */
  const paced = (host, gap, purpose, fn) => { const prev = chain.get(host) ?? Promise.resolve(); const run = prev.catch(() => {}).then(async () => { const wait = (lastAt.get(host) ?? -Infinity) + gap - now(); if (wait > 0) { await sleep(wait); bump(host, purpose, 'waitedMs', wait); } try { return await fn(); } finally { lastAt.set(host, now()); } }); chain.set(host, run); return run; };

  /**
   * Wie safeFetch, plus `purpose` (Pflicht, sonst „unspecified“) und `auth` (Schlüsselbindung je Quelle). Rückgabe wie safeFetch; bei Sperre/Robots: Antwort 429 bzw. Fehler mit `code`.
   * Fehlercodes (Error.code): robots_disallowed.
   */
  async function fetchGoverned(url, { purpose, auth, headers = {}, timeoutMs = 15_000, maxBytes = 1_000_000, maxRedirects = 3, cacheTtlMs, ...rest } = {}) {
    let u; try { u = new URL(String(url)); } catch { throw new Error('Nur HTTPS erlaubt'); }
    if ((u.protocol !== 'https:' && !rest.allowHttp && !rest.localAllow) || u.username || u.password) throw new Error(u.username || u.password ? 'Zugangsdaten in der Adresse nicht erlaubt' : 'Nur HTTPS erlaubt'); // vor jedem Netzzugriff (auch robots.txt)
    const host = u.hostname.toLowerCase(); const p = PURPOSES.includes(purpose) ? purpose : 'unspecified'; const live = o.force === true || (!rest.fetchImpl && !rest.allowHttp && !rest.localAllow); // Test-/Fixture-Pfade (eingespeiste Funktion, http, lokal) haben kein öffentliches Netz
    const h = { ...headers }; delete h['user-agent']; delete h['User-Agent'];
    const hdrs = { ...h, 'user-agent': userAgent(p), ...authHeaders(u.href, env, auth) }; // hostgebunden: nur der Host des Schlüssels erhält ihn; bei Umleitung entfernt safeFetch ihn
    const lim = { timeoutMs: Math.min(timeoutMs, CAPS.timeoutMs), maxBytes: Math.min(maxBytes, CAPS.maxBytes), maxRedirects: Math.min(maxRedirects, CAPS.maxRedirects) };
    bump(host, p, 'requests', 0);
    if (!live) { bump(host, p, 'requests'); return raw(u.href, { ...rest, ...lim, headers: hdrs }); }
    const cd = cooldown.get(host); if (cd && cd > now()) { bump(host, p, 'cooldownHits'); return { status: 429, headers: new Headers({ 'retry-after': String(Math.ceil((cd - now()) / 1000)) }), text: '', url: u.href, governed: 'cooldown' }; }
    const ck = `${u.href}|${hdrs.accept ?? ''}`; const ch = cache.get(ck); if (ch && ch.until > now() && (rest.method ?? 'GET') === 'GET') { bump(host, p, 'cacheHits'); return { ...ch.res, governed: 'cache' }; }
    if (cfg.robots === 'enforce' && !/\/robots\.txt$/.test(u.pathname)) {
      const rb = await robotsFor(u.origin, host, rest.resolve);
      if (!robotsAllows(rb.parsed, u.pathname + u.search)) { bump(host, p, 'robotsBlocked'); throw Object.assign(new Error(rb.unreachable ? 'robots.txt nicht erreichbar: Abruf vorsorglich unterlassen' : 'robots.txt verbietet den Abruf'), { code: 'robots_disallowed' }); }
    }
    const gap = effectiveInterval(u.href, cfg.minIntervalMs, env, auth);
    const res = await paced(host, gap, p, async () => { bump(host, p, 'requests'); try { return await raw(u.href, { ...rest, ...lim, allowHosts: rest.allowHosts, headers: hdrs }); } catch (e) { bump(host, p, 'errors'); throw e; } });
    if (res.status === 429 || res.status === 503) { const ra = parseRetryAfter(res.headers?.get?.('retry-after'), now()); if (ra !== null) cooldown.set(host, now() + ra); }
    if (res.status === 200 && (rest.method ?? 'GET') === 'GET') { // Cache nur für ausdrücklich zwischenspeicherbare Antworten
      const cc = String(res.headers?.get?.('cache-control') ?? '').toLowerCase(); const ma = /max-age=(\d{1,7})/.exec(cc);
      const ttl = cacheTtlMs ?? (ma && !/no-store|no-cache|private/.test(cc) ? Math.min(Number(ma[1]) * 1000, cfg.cacheMaxAgeCapMs) : 0);
      if (ttl > 0 && Buffer.byteLength(res.text ?? '') <= cfg.cacheMaxBytes) { cache.set(ck, { until: now() + ttl, res }); while (cache.size > cfg.cacheEntries) cache.delete(cache.keys().next().value); }
    }
    return res;
  }
  return { fetch: fetchGoverned, robotsFor, stats: () => structuredClone(stat), cooldownUntil: (host) => cooldown.get(host) ?? null, reset: () => { for (const m of [lastAt, cooldown, robots, cache, chain]) m.clear(); for (const k of Object.keys(stat)) delete stat[k]; } };
}

/** Nutzungsbedingungen je Quelle (deklarativ: terms_url/attribution der Definition); fehlend heißt „nicht angegeben“, nie „erlaubt“. Kein Ersatz für die Prüfung durch einen Menschen. */
export function termsReport(def) {
  return (def?.sources ?? []).map((s) => ({ source: s.id, termsUrl: s.terms_url ?? null, attribution: s.attribution ?? null, declared: !!(s.terms_url || s.attribution) }));
}

let shared = null;
/** Gemeinsame Instanz des Prozesses (alle Module nutzen dieselben Pausen, Sperren und Zähler). */
export const governor = () => (shared ??= createGovernor());
export const setGovernor = (g) => { shared = g; };
export const governedFetch = (url, opts) => governor().fetch(url, opts);
export { MAX_INLINE_WAIT_MS };
