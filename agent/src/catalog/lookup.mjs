// Lookup-Quellen (ADR-CATALOG-016): reichern Einträge anhand einer Kennung an (z. B. CVE → NVD/EPSS). Die Quelle ist reine Daten:
// eine https-Adresse mit genau einem Platzhalter {key}, ein benannter Kennungstyp (kein freier regulärer Ausdruck), Limits und die übliche Feldzuordnung.
import { runSource } from './engine.mjs';
import { effectiveInterval } from './hostauth.mjs';

/** Erlaubte Kennungstypen: feste Muster (keine frei wählbaren regulären Ausdrücke → kein ReDoS). */
export const KEY_TYPES = Object.freeze({
  cve: { re: /\bCVE-\d{4}-\d{4,7}\b/gi, norm: (v) => v.toUpperCase(), sample: 'CVE-2024-3094' },
  ghsa: { re: /\bGHSA(?:-[2-9cfghjmpqrvwx]{4}){3}\b/gi, norm: (v) => 'GHSA' + v.slice(4).toLowerCase(), sample: 'GHSA-jfh8-c2jp-5v3q' },
  adv: { re: /\bADV\d{6}\b/gi, norm: (v) => v.toUpperCase(), sample: 'ADV260003' },
});
export const LOOKUP_DEFAULTS = Object.freeze({ batch: 1, maxPerRun: 20, minIntervalMs: 1000, cacheDays: 7 });

/** Kennungen aus Datensätzen (neueste zuerst), ohne Duplikate. */
export function extractKeys(records, keyType, limit = 500) {
  const t = KEY_TYPES[keyType]; if (!t) return [];
  const seen = new Set(), out = [];
  const sorted = [...records].sort((a, b) => String(b.published_at ?? b.updated_at ?? '').localeCompare(String(a.published_at ?? a.updated_at ?? '')));
  for (const r of sorted) {
    for (const f of [r.external_id, r.title, r.summary, ...Object.values(r.attributes ?? {})]) { // auch Kennzahlen (z. B. attr:cve der GitHub-Advisories)
      for (const m of String(f ?? '').match(t.re) ?? []) { const k = t.norm(m); if (!seen.has(k)) { seen.add(k); out.push(k); if (out.length >= limit) return out; } }
    }
  }
  return out;
}

/** Adresse für eine oder mehrere Kennungen; null bei ungültiger Kennung. */
export function buildUrl(source, keys) {
  const t = KEY_TYPES[source.lookup?.keyType]; if (!t || !keys.length) return null;
  for (const k of keys) { t.re.lastIndex = 0; const m = t.re.exec(k); if (!m || m[0] !== k) return null; }
  return source.url.replace('{key}', keys.map(encodeURIComponent).join(','));
}

/** Kennungen, die (wieder) abzurufen sind: noch nie abgerufen oder Zwischenspeicher abgelaufen (Erfolge `cacheDays`, Fehlschläge ein Tag). */
export function dueKeys(source, keys, done = {}, now = Date.now) {
  const o = { ...LOOKUP_DEFAULTS, ...(source.lookup ?? {}) }, t = now(), day = 86_400_000;
  return keys.filter((k) => { const d = done[k]; return !d || t - d.at >= (d.ok ? o.cacheDays * day : day); });
}

/**
 * Ruft die Quelle für die Kennungen ab (in Paketen, mit Pause zwischen den Abrufen und Obergrenze je Lauf).
 * `done` (Objekt kennung → {at, ok}) ist der Zwischenspeicher: Erfolge gelten `cacheDays`, Fehlschläge einen Tag.
 * @returns {Promise<{records:object[], tried:number, ok:number, failed:number, codes:Record<string,number>}>}
 */
export async function runLookup(source, keys, { done = {}, now = Date.now, sleep = (ms) => new Promise((r) => setTimeout(r, ms)), fetchOpts = {} } = {}) {
  const o = { ...LOOKUP_DEFAULTS, ...(source.lookup ?? {}) };
  const t = now();
  const todo = dueKeys(source, keys, done, now).slice(0, o.maxPerRun);
  const out = { records: [], tried: todo.length, ok: 0, failed: 0, codes: {} }; // retryAfterMs: Wartezeit des Servers (Retry-After), wenn vorhanden
  let lastNotFound = false;
  for (let i = 0; i < todo.length; i += o.batch) {
    const chunk = todo.slice(i, i + o.batch);
    const url = buildUrl(source, chunk); if (!url) { out.failed += chunk.length; out.codes.invalid = (out.codes.invalid ?? 0) + 1; continue; }
    if (i > 0) { const iv = effectiveInterval(source.url, o.minIntervalMs, process.env, source.auth); await sleep(lastNotFound ? Math.min(iv, 250) : iv); } // nach „nicht vorhanden“ (404) nur kurze Pause
    const res = await runSource({ ...source, url }, { fetchOpts, retries: 1, retry429: false });
    out.codes[res.code] = (out.codes[res.code] ?? 0) + 1;
    lastNotFound = res.code === 'http_404';
    if (res.code === 'ok' || res.code === 'not_modified') {
      const got = new Set(res.records.map((r) => r.external_id));
      for (const r of res.records) out.records.push({ ...r, classification: 'lookup' }); // Anreicherung wird in der Auswahl den Haupteinträgen zugeordnet
      for (const k of chunk) done[k] = { at: t, ok: got.has(k) || res.records.length > 0 }; out.ok += chunk.length;
    } else {
      if (res.code === 'rate_limited' || res.code === 'http_403') { out.failed += chunk.length; if (res.retryAfterMs != null) out.retryAfterMs = res.retryAfterMs; break; } // Limit erreicht (HTTP 429/403): sofort anhalten, nichts erneut senden; Kennungen bleiben offen und kommen beim nächsten Lauf dran
      for (const k of chunk) done[k] = { at: t, ok: false }; out.failed += chunk.length;
    }
  }
  return out;
}
