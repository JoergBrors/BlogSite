// SSRF-Schutz für ausgehende MCP-/HTTP-Aufrufe (ADR-CONNECT-005 Nr. 3): Host-Erlaubnisliste, Sperre privater,
// Loopback-, Link-Local- und Metadaten-Adressen nach DNS-Auflösung und bei jeder Umleitung.
import { lookup } from 'node:dns/promises';
import { isIP } from 'node:net';

export function isBlockedIp(ip) {
  let a = String(ip).toLowerCase().replace(/^\[|\]$/g, '');
  const m = /^::ffff:(\d+\.\d+\.\d+\.\d+)$/.exec(a); if (m) a = m[1];
  const h = /^::ffff:([0-9a-f]{1,4}):([0-9a-f]{1,4})$/.exec(a); // IPv4-mapped in Hex-Schreibweise
  if (h) { const x = parseInt(h[1], 16), y = parseInt(h[2], 16); a = `${x >> 8}.${x & 255}.${y >> 8}.${y & 255}`; }
  if (isIP(a) === 4) {
    const [p, q] = a.split('.').map(Number);
    return p === 0 || p === 10 || p === 127 || (p === 100 && q >= 64 && q <= 127) || (p === 169 && q === 254) || (p === 172 && q >= 16 && q <= 31) ||
      (p === 192 && q === 168) || (p === 192 && q === 0) || (p === 198 && (q === 18 || q === 19)) || p >= 224;
  }
  if (isIP(a) === 6) return a === '::' || a === '::1' || /^f[cd]/.test(a) || /^fe[89ab]/.test(a) || /^ff/.test(a) || a.startsWith('64:ff9b') || a.startsWith('2001:db8');
  return true; // unbekanntes Format: sperren
}

/** Prüft eine URL; liefert die geprüften Adressen. `allowHosts`: exakte Hostnamen oder `*.domain`. */
export async function assertUrlAllowed(raw, { allowHosts = [], resolve = (h) => lookup(h, { all: true }), allowHttp = false } = {}) {
  let u; try { u = new URL(raw); } catch { throw new Error('Ungültige URL'); }
  if (u.protocol !== 'https:' && !(allowHttp && u.protocol === 'http:')) throw new Error('Nur HTTPS erlaubt');
  if (u.username || u.password) throw new Error('Zugangsdaten in der URL nicht erlaubt');
  const host = u.hostname.toLowerCase().replace(/^\[|\]$/g, '');
  const ok = allowHosts.some((p) => { const q = p.toLowerCase(); return q.startsWith('*.') ? host.endsWith(q.slice(1)) && host.length > q.length - 1 : host === q; });
  if (!ok) throw new Error('Host nicht in der Erlaubnisliste');
  const addrs = isIP(host) ? [{ address: host }] : await resolve(host);
  if (!addrs.length) throw new Error('Host nicht auflösbar');
  for (const a of addrs) if (isBlockedIp(a.address)) throw new Error('Zieladresse gesperrt (privat/lokal/Metadaten)');
  return { url: u, addresses: addrs.map((a) => a.address) };
}

/** fetch mit Prüfung jedes Umleitungsschritts (max. 3), Zeit- und Größenlimit. */
export async function safeFetch(raw, { allowHosts, resolve, allowHttp, fetchImpl = fetch, timeoutMs = 15000, maxBytes = 1_000_000, ...init } = {}) {
  let url = raw;
  for (let hop = 0; hop <= 3; hop++) {
    await assertUrlAllowed(url, { allowHosts, resolve, allowHttp });
    const res = await fetchImpl(url, { ...init, redirect: 'manual', signal: AbortSignal.timeout(timeoutMs) });
    if (res.status >= 300 && res.status < 400 && res.headers?.get?.('location')) { url = new URL(res.headers.get('location'), url).href; continue; }
    const buf = Buffer.from(await res.arrayBuffer());
    if (buf.length > maxBytes) throw new Error('Antwort zu groß');
    return { status: res.status, headers: res.headers, text: buf.toString('utf8') };
  }
  throw new Error('Zu viele Umleitungen');
}
