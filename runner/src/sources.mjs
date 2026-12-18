// Quellenzugriff nur über Allowlist (SSRF-Schutz). Inhalte sind nicht vertrauenswürdig (Prompt-Injection): sie werden nur als Daten übergeben.
const IPV4 = /^\d{1,3}(\.\d{1,3}){3}$/;

export function isAllowedSource(urlString, allowlist) {
  let u;
  try { u = new URL(urlString); } catch { return false; }
  if (u.protocol !== 'https:' || u.username || u.password || (u.port && u.port !== '443')) return false;
  const h = u.hostname.toLowerCase();
  if (IPV4.test(h) || h.includes(':') || h === 'localhost' || h.endsWith('.localhost') || h.endsWith('.internal') || h.endsWith('.local')) return false;
  return allowlist.some((a) => h === a || h.endsWith('.' + a));
}

/** Holt eine Quelle: Weiterleitungen werden einzeln gegen die Allowlist geprüft, Größe und Zeit sind begrenzt. */
export async function fetchSource(url, allowlist, { fetchImpl = fetch, maxBytes = 2 * 1024 * 1024, signal } = {}) {
  let cur = url;
  for (let hop = 0; hop < 4; hop++) {
    if (!isAllowedSource(cur, allowlist)) throw Object.assign(new Error('Quelle nicht erlaubt'), { code: 'invalid_output', retryable: false });
    const r = await fetchImpl(cur, { redirect: 'manual', signal, headers: { accept: 'text/html,text/plain,application/json' } });
    if (r.status >= 300 && r.status < 400 && r.headers.get('location')) { cur = new URL(r.headers.get('location'), cur).href; continue; }
    if (!r.ok) throw Object.assign(new Error('Quelle nicht erreichbar'), { code: r.status === 429 ? 'provider_rate_limited' : 'provider_error', retryable: r.status === 429 || r.status >= 500 });
    const buf = new Uint8Array(await r.arrayBuffer());
    if (buf.length > maxBytes) throw Object.assign(new Error('Quelle zu groß'), { code: 'invalid_output', retryable: false });
    return new TextDecoder().decode(buf);
  }
  throw Object.assign(new Error('Zu viele Weiterleitungen'), { code: 'invalid_output', retryable: false });
}
