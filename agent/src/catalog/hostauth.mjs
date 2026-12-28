// Host-gebundene Zugangsdaten für Catalog-Abrufe (ADR-CATALOG-020): Schlüssel stehen nur in der Umgebung des Agents (agent.env),
// nie in einem Catalog, und werden ausschließlich an den fest zugeordneten Host gesendet. Catalogs können keine Variablennamen wählen.
const HOSTS = { 'services.nvd.nist.gov': { env: 'NVD_API_KEY', header: 'apiKey', re: /^[A-Za-z0-9-]{20,64}$/, minIntervalMs: 1500 } }; // NVD: ohne Schlüssel 5, mit Schlüssel 50 Anfragen je 30 s (gleitend, je Schlüssel); 1,5 s = höchstens 20 je 30 s, Reserve für Wiederholungen/weitere Instanzen

const entry = (url, env) => { let h; try { const u = new URL(url); if (u.protocol !== 'https:') return null; h = HOSTS[u.hostname.toLowerCase()]; } catch { return null; } const v = h ? String(env[h.env] ?? '').trim() : ''; return h && h.re.test(v) ? { h, v } : null; };

/** Zusätzliche Header für die Adresse (leer ohne hinterlegten Schlüssel). */
export function authHeaders(url, env = process.env) { const e = entry(url, env); return e ? { [e.h.header]: e.v } : {}; }

/** Kürzeste zulässige Pause zwischen Abrufen: mit Schlüssel niedriger als ohne (nur wenn der Catalog nichts Kürzeres verlangt). */
export function effectiveInterval(url, configuredMs, env = process.env) { const e = entry(url, env); return e ? Math.min(configuredMs, e.h.minIntervalMs) : configuredMs; }

export function hasAuth(url, env = process.env) { return entry(url, env) !== null; }
