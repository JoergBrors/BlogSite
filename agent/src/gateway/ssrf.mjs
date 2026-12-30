// SSRF-Schutz für ausgehende MCP-/HTTP-Aufrufe (ADR-CONNECT-005 Nr. 3): Host-Erlaubnisliste, Sperre privater,
// Loopback-, Link-Local- und Metadaten-Adressen nach DNS-Auflösung und bei jeder Umleitung.
import { lookup } from 'node:dns/promises';
import { isIP } from 'node:net';
import http from 'node:http';
import https from 'node:https';
import { gunzipSync, inflateSync, brotliDecompressSync } from 'node:zlib';

export function isBlockedIp(ip) {
  let a = String(ip).toLowerCase().replace(/^\[|\]$/g, '');
  const m = /^::ffff:(\d+\.\d+\.\d+\.\d+)$/.exec(a); if (m) a = m[1];
  const h = /^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/.exec(a); // IPv4-mapped in Hex-Schreibweise
  if (h) { const x = parseInt(h[1], 16), y = parseInt(h[2], 16); a = `${x >> 8}.${x & 255}.${y >> 8}.${y & 255}`; }
  if (isIP(a) === 4) {
    const [p, q, r] = a.split('.').map(Number);
    return p === 0 || p === 10 || p === 127 || (p === 100 && q >= 64 && q <= 127) || (p === 169 && q === 254) || (p === 172 && q >= 16 && q <= 31) ||
      (p === 192 && q === 168) || (p === 192 && q === 0 && (r === 0 || r === 2)) || (p === 198 && (q === 18 || q === 19)) || p >= 224;
  }
  if (isIP(a) === 6) return a === '::' || a === '::1' || /^f[cd]/.test(a) || /^fe[89ab]/.test(a) || /^ff/.test(a) || a.startsWith('64:ff9b') || a.startsWith('2001:db8');
  return true; // unbekanntes Format: sperren
}

/** Prüft eine URL; liefert die geprüften Adressen. `allowHosts`: exakte Hostnamen oder `*.domain`. */
export async function assertUrlAllowed(raw, { allowHosts = [], resolve = (h) => lookup(h, { all: true }), allowHttp = false, localAllow = [] } = {}) {
  let u; try { u = new URL(raw); } catch { throw new Error('Ungültige URL'); }
  // Ausdrücklich lokal freigegebene Ziele (exakt "host:port" aus der lokalen mcp.json, nie vom Server): einziger Weg zu privaten/Loopback-Adressen, auch per http.
  if ((u.protocol === 'http:' || u.protocol === 'https:') && !u.username && !u.password && u.port && localAllow.some((l) => String(l).toLowerCase() === `${u.hostname.toLowerCase()}:${u.port}`)) {
    const h = u.hostname.toLowerCase();
    const a = isIP(h.replace(/^\[|\]$/g, '')) ? [{ address: h.replace(/^\[|\]$/g, '') }] : await resolve(h);
    if (!a.length) throw new Error('Host nicht auflösbar');
    return { url: u, addresses: a.map((x) => x.address), local: true };
  }
  if (u.protocol !== 'https:' && !(allowHttp && u.protocol === 'http:')) throw new Error('Nur HTTPS erlaubt');
  if (u.username || u.password) throw new Error('Zugangsdaten in der URL nicht erlaubt');
  const host = u.hostname.toLowerCase().replace(/^\[|\]$/g, '');
  const ok = allowHosts.some((p) => { const q = p.toLowerCase(); return q.startsWith('*.') ? host.endsWith(q.slice(1)) && host.length > q.length - 1 : host === q; });
  if (!ok) throw new Error('Host nicht in der Erlaubnisliste');
  const addrs = isIP(host) ? [{ address: host }] : await resolve(host);
  if (!addrs.length) throw new Error('Host nicht auflösbar');
  for (const a of addrs) if (isBlockedIp(a.address)) throw new Error('Zieladresse gesperrt (privat/lokal/Metadaten)');
  return { url: u, addresses: addrs.map((a) => a.address), local: false };
}

/** Schickt die Anfrage an genau die zuvor geprüfte Adresse (DNS-Pinning): verhindert DNS-Rebinding zwischen Prüfung und Verbindung. TLS prüft weiter den Hostnamen. */
export function pinnedFetch(url, { address, method = 'GET', headers = {}, body, signal } = {}) {
  const u = new URL(url); const lib = u.protocol === 'https:' ? https : http;
  return new Promise((res, rej) => {
    const req = lib.request({ protocol: u.protocol, hostname: u.hostname.replace(/^\[|\]$/g, ''), port: u.port || undefined, path: u.pathname + u.search, method, headers, signal,
      servername: isIP(u.hostname) ? undefined : u.hostname, lookup: (_h, o, cb) => (o?.all ? cb(null, [{ address, family: isIP(address) }]) : cb(null, address, isIP(address))) }, (r) => {
      const chunks = []; let n = 0;
      r.on('data', (c) => { n += c.length; if (n > 5_000_000) { r.destroy(new Error('Antwort zu groß')); } else chunks.push(c); });
      r.on('end', () => {
        const h = new Headers(); for (const [k, v] of Object.entries(r.headers)) if (v !== undefined) h.set(k, Array.isArray(v) ? v.join(', ') : String(v));
        let buf = Buffer.concat(chunks); const enc = String(r.headers['content-encoding'] ?? '').toLowerCase();
        if (enc && enc !== 'identity' && buf.length) { // manche Server komprimieren ungefragt; Ausgabe ist gegen Dekompressionsbomben begrenzt
          try { const o = { maxOutputLength: 5_000_000 }; buf = enc === 'gzip' || enc === 'x-gzip' ? gunzipSync(buf, o) : enc === 'deflate' ? inflateSync(buf, o) : enc === 'br' ? brotliDecompressSync(buf, o) : (() => { throw new Error('x'); })(); h.delete('content-encoding'); h.delete('content-length'); }
          catch { return rej(new Error('Antwort nicht lesbar (Kompression)')); }
        }
        res(new Response([204, 205, 304].includes(r.statusCode) || (r.statusCode >= 300 && r.statusCode < 400) ? null : buf, { status: r.statusCode, headers: h }));
      });
      r.on('error', rej);
    });
    req.on('error', rej); if (body) req.write(body); req.end();
  });
}

/** Zeichensatz aus Content-Type, sonst aus <meta charset>/XML-Deklaration (erste 2 KB); Standard UTF-8; unbekannte Bezeichnungen fallen auf UTF-8 zurück. */
export function decodeBody(buf, headers) {
  let label = /charset\s*=\s*["']?([\w.:-]{1,40})/i.exec(String(headers?.get?.('content-type') ?? ''))?.[1];
  if (!label) { const head = buf.subarray(0, 2048).toString('latin1'); label = /<meta[^>]+charset\s*=\s*["']?\s*([\w.:-]{1,40})/i.exec(head)?.[1] ?? /^\s*<\?xml[^>]+encoding\s*=\s*["']([\w.:-]{1,40})["']/i.exec(head)?.[1]; }
  if (label && !/^utf-?8$/i.test(label)) { try { return new TextDecoder(label.toLowerCase()).decode(buf); } catch { /* unbekannt: UTF-8 */ } }
  return buf.toString('utf8');
}

/** fetch mit Prüfung jedes Umleitungsschritts (max. 3), Zeit- und Größenlimit. */
export async function safeFetch(raw, { allowHosts, resolve, allowHttp, localAllow, fetchImpl, timeoutMs = 15000, maxBytes = 1_000_000, maxRedirects = 3, ...init } = {}) {
  let url = raw;
  for (let hop = 0; hop <= maxRedirects; hop++) {
    const chk = await assertUrlAllowed(url, { allowHosts, resolve, allowHttp, localAllow });
    const signal = AbortSignal.timeout(timeoutMs);
    if (hop > 0 && (init.headers?.apiKey || init.headers?.['X-API-Key']) && new URL(url).hostname !== new URL(raw).hostname) { const { apiKey, 'X-API-Key': xk, ...rest } = init.headers; init = { ...init, headers: rest }; } // Host-Schlüssel folgen keiner Umleitung auf einen anderen Host
    // Ohne eingespeiste fetch-Funktion (Produktion) wird an die geprüfte IP gepinnt; Tests dürfen fetchImpl setzen.
    const res = fetchImpl ? await fetchImpl(url, { ...init, redirect: 'manual', signal }) : await pinnedFetch(url, { ...init, address: chk.addresses[0], signal });
    if (res.status >= 300 && res.status < 400 && res.headers?.get?.('location')) { url = new URL(res.headers.get('location'), url).href; continue; }
    const buf = Buffer.from(await res.arrayBuffer());
    if (buf.length > maxBytes) throw new Error('Antwort zu groß');
    return { status: res.status, headers: res.headers, text: decodeBody(buf, res.headers), url };
  }
  throw new Error('Zu viele Umleitungen');
}
