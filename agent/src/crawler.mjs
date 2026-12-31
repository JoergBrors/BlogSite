// Crawler-Profil (ADR-CONNECT-005/ADR-AGENT-001): holt ausschließlich die in der Agentendefinition genannten https-Quellen.
// Erlaubt sind nur exakt diese Hosts (keine Wildcards), öffentliche Adressen (SSRF-/Rebinding-Schutz), begrenzte Größe und Anzahl.
// Inhalte sind unvertrauenswürdige Daten und werden nie als Anweisung verwendet; sie werden hier nur abgerufen und von Markup befreit.
import { governedFetch } from './gateway/fetch-governor.mjs';

export const MAX_SOURCES = 10;
export const MAX_BYTES = 500_000;

export const stripMarkup = (html) => String(html).replace(/<(script|style)[\s\S]*?<\/\1>/gi, ' ').replace(/<[^>]*>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();

/** @returns {Promise<Array<{url:string, ok:boolean, status?:number, bytes?:number, text?:string, error?:string, untrusted:true}>>} */
export async function crawl(def, { fetchImpl, resolve, timeoutMs = 10000 } = {}) {
  const urls = (def.sources ?? []).slice(0, MAX_SOURCES);
  const hosts = [...new Set(urls.map((u) => { try { return new URL(u).hostname.toLowerCase(); } catch { return null; } }).filter(Boolean))];
  const out = [];
  for (const url of urls) {
    try {
      const r = await governedFetch(url, { purpose: 'crawl', allowHosts: hosts, resolve, fetchImpl, timeoutMs, maxBytes: MAX_BYTES, headers: { accept: 'text/html,text/plain,application/json' } });
      const text = r.status < 400 ? stripMarkup(r.text).slice(0, 60_000) : '';
      out.push({ url, ok: r.status < 400, status: r.status, bytes: Buffer.byteLength(r.text), text, untrusted: true });
    } catch (e) { out.push({ url, ok: false, error: String(e.message).slice(0, 100), untrusted: true }); }
  }
  return out;
}
