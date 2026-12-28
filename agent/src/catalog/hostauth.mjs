// Host-gebundene Zugangsdaten für Catalog-Abrufe (ADR-CATALOG-020/022): Schlüssel stehen nur in der Umgebung des Agents (agent.env),
// nie in einem Catalog. Der Catalog nennt nur den NAMEN der Variable (source.auth.envVar, z. B. NVD_API_KEY) und den Header.
// Gesendet wird nur, wenn der Host der Abrufadresse in <NAME>_HOSTS (agent.env, kommagetrennt) steht – für NVD_API_KEY gilt ersatzweise services.nvd.nist.gov.
const DEFAULT_HOSTS = { NVD_API_KEY: ['services.nvd.nist.gov'] };
const LEGACY = { envVar: 'NVD_API_KEY', header: 'apiKey' }; // Catalogs ohne auth-Angabe für den NVD-Host
const NAME = /^[A-Z][A-Z0-9_]{1,30}_API_KEY$/, VALUE = /^[A-Za-z0-9._~-]{16,128}$/, HEADERS = ['apiKey', 'X-API-Key'];
const MIN_MS = { 'services.nvd.nist.gov': 1500 }; // NVD: ohne Schlüssel 5, mit Schlüssel 50 Anfragen je 30 s; 1,5 s = höchstens 20 je 30 s

const entry = (url, env, auth) => {
  let host; try { const u = new URL(url); if (u.protocol !== 'https:') return null; host = u.hostname.toLowerCase(); } catch { return null; }
  const a = auth ?? (DEFAULT_HOSTS.NVD_API_KEY.includes(host) ? LEGACY : null);
  if (!a || !NAME.test(String(a.envVar)) || !HEADERS.includes(a.header)) return null;
  const hosts = String(env[a.envVar + '_HOSTS'] ?? '').split(',').map((x) => x.trim().toLowerCase()).filter(Boolean);
  if (!(hosts.length ? hosts : DEFAULT_HOSTS[a.envVar] ?? []).includes(host)) return null;
  const v = String(env[a.envVar] ?? '').trim();
  return VALUE.test(v) ? { header: a.header, v, host } : null;
};

/** Zusätzliche Header für die Adresse (leer ohne hinterlegten Schlüssel). */
export function authHeaders(url, env = process.env, auth = null) { const e = entry(url, env, auth); return e ? { [e.header]: e.v } : {}; }

/** Kürzeste zulässige Pause zwischen Abrufen: mit Schlüssel niedriger als ohne (nur wenn der Catalog nichts Kürzeres verlangt). */
export function effectiveInterval(url, configuredMs, env = process.env, auth = null) { const e = entry(url, env, auth); return e && MIN_MS[e.host] ? Math.min(configuredMs, MIN_MS[e.host]) : configuredMs; }

export function hasAuth(url, env = process.env, auth = null) { return entry(url, env, auth) !== null; }
