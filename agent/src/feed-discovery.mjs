// Feed-Erkennung und Vorschau (ADR-PLATFORM-011): läuft nur auf der Runtime, mit SSRF-Schutz (DNS-Pinning, nur https, nur der angegebene Host).
import { governedFetch } from './gateway/fetch-governor.mjs';

const dec = (s) => s.replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, '$1').replace(/<[^>]+>/g, '').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;|&apos;/g, "'").replace(/&amp;/g, '&').replace(/\s+/g, ' ').trim();
const first = (x, re) => { const m = re.exec(x); return m ? dec(m[1]) : ''; };

/** Titel + bis zu fünf Eintragstitel eines RSS-/Atom-Dokuments; null, wenn es kein Feed ist. */
export function parseFeed(xml) {
  const isRss = /<rss[\s>]|<rdf:RDF[\s>]/i.test(xml), isAtom = /<feed[\s>]/i.test(xml);
  if (!isRss && !isAtom) return null;
  const re = isAtom ? /<entry[\s>][\s\S]*?<\/entry>/gi : /<item[\s>][\s\S]*?<\/item>/gi;
  const items = [...xml.matchAll(re)].map((m) => ({ title: first(m[0], /<title[^>]*>([\s\S]*?)<\/title>/i).slice(0, 120) })).filter((i) => i.title);
  const head = xml.replace(re, '');
  return { title: first(head, /<title[^>]*>([\s\S]*?)<\/title>/i).slice(0, 120), count: items.length, preview: items.slice(0, 5) };
}

export function findFeedLinks(html, base) {
  const out = [];
  for (const m of html.matchAll(/<link\b[^>]*>/gi)) {
    const t = m[0];
    if (!/rel\s*=\s*["']?alternate/i.test(t) || !/type\s*=\s*["']?application\/(rss|atom)\+xml/i.test(t)) continue;
    const h = /href\s*=\s*["']([^"']+)["']/i.exec(t); if (!h) continue;
    try { const u = new URL(h[1].replace(/&amp;/g, '&'), base); if (u.protocol === 'https:') out.push({ url: u.href, title: first(t, /title\s*=\s*["']([^"']*)["']/i).slice(0, 80) }); } catch { /* ungültig */ }
  }
  return [...new Map(out.map((x) => [x.url, x])).values()].slice(0, 10);
}

/** @returns {Promise<{code:string, data?:object}>} Codes: ok, no_feed, blocked, network, bad_url */
export async function discoverFeed(raw, opts = {}) {
  let u; try { u = new URL(raw); } catch { return { code: 'bad_url' }; }
  if (u.protocol !== 'https:') return { code: 'bad_url' };
  const host = u.hostname.toLowerCase(), allowHosts = [host, host.startsWith('www.') ? host.slice(4) : 'www.' + host];
  const get = async (url) => { try { return await governedFetch(url, { purpose: 'discovery', allowHosts, headers: { accept: 'application/rss+xml, application/atom+xml, text/html;q=0.8' }, maxBytes: 600_000, ...opts }); } catch (e) { return { err: /gesperrt|Erlaubnisliste|Nur HTTPS|auflösbar/.test(String(e?.message)) ? 'blocked' : 'network' }; } };
  const r = await get(u.href);
  if (r.err) return { code: r.err };
  const direct = parseFeed(r.text);
  if (direct) return { code: 'ok', data: { feeds: [{ url: u.href, title: direct.title }], ...direct } };
  const links = findFeedLinks(r.text, u.href);
  if (!links.length) return { code: 'no_feed' };
  const p = await get(links[0].url);
  const pf = p.err ? null : parseFeed(p.text);
  return { code: 'ok', data: { feeds: links, ...(pf ?? {}) } };
}
