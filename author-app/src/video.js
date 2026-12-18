// Gleiche Regeln wie src/Editorial/VideoLink.php: nur HTTPS, feste Anbieter-Hosts, geprüfte IDs.
const YT = /^[A-Za-z0-9_-]{11}$/;
export function parseVideo(input) {
  let u;
  try { u = new URL(String(input).trim()); } catch { return null; }
  if (u.protocol !== 'https:' || u.username || u.password || u.port) return null;
  const host = u.hostname.toLowerCase(), path = u.pathname;
  let start = 0;
  for (const k of ['t', 'start']) { const v = u.searchParams.getAll(k); if (v.length && /^(\d{1,5})s?$/.test(v[0])) start = Math.min(86400, parseInt(v[0], 10)); }
  if (['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'].includes(host)) {
    const v = u.searchParams.getAll('v');
    if (path === '/watch' && v.length === 1 && YT.test(v[0])) return { provider: 'youtube', id: v[0], start };
    const m = /^\/(?:embed|shorts|live)\/([A-Za-z0-9_-]{11})$/.exec(path);
    return m ? { provider: 'youtube', id: m[1], start } : null;
  }
  if (host === 'youtu.be') { const m = /^\/([A-Za-z0-9_-]{11})$/.exec(path); return m ? { provider: 'youtube', id: m[1], start } : null; }
  if (host === 'vimeo.com' || host === 'www.vimeo.com') { const m = /^\/(\d{6,12})$/.exec(path); return m ? { provider: 'vimeo', id: m[1], start: 0 } : null; }
  if (host === 'player.vimeo.com') { const m = /^\/video\/(\d{6,12})$/.exec(path); return m ? { provider: 'vimeo', id: m[1], start: 0 } : null; }
  return null;
}
export const isHttps = (s) => { try { return new URL(s).protocol === 'https:'; } catch { return false; } };
