// Retry-After (RFC 9110 §10.2.3): Sekunden oder HTTP-Datum. Rein und begrenzt – kein Server darf den Agenten beliebig lange stilllegen.
export const MAX_INLINE_WAIT_MS = 30_000; // so lange wird innerhalb eines Laufs höchstens gewartet; länger → Wiederholung wird gespeichert (Queue/Quelle)
export const MAX_PERSIST_WAIT_MS = 24 * 3_600_000; // Obergrenze der gespeicherten Sperrzeit
/** @returns {number|null} Wartezeit in ms (0…MAX_PERSIST_WAIT_MS) oder null, wenn kein/ungültiger Header */
export function parseRetryAfter(value, now = Date.now()) {
  if (value == null) return null; const v = String(value).trim(); if (!v) return null;
  let ms;
  if (/^\d{1,9}$/.test(v)) ms = Number(v) * 1000;
  else { const t = Date.parse(v); if (!Number.isFinite(t) || !/[A-Za-z]/.test(v)) return null; ms = t - now; }
  return Math.max(0, Math.min(MAX_PERSIST_WAIT_MS, Math.round(ms)));
}
/** Header aus einer Antwort lesen (Headers-Objekt oder Map) – nur für 429/503. */
export function retryAfterOf(res, now = Date.now()) {
  if (!res || (res.status !== 429 && res.status !== 503)) return null;
  let h = null; try { h = res.headers?.get?.('retry-after') ?? null; } catch { h = null; }
  return parseRetryAfter(h, now);
}
/** Kleiner Zufallsaufschlag (0–10 %), damit viele Agenten nicht zeitgleich wiederkommen. */
export const withJitter = (ms, rnd = Math.random) => Math.round(ms * (1 + 0.1 * rnd()));
