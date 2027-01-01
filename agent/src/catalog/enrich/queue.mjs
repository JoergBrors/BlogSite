// Fälligkeit, Zustände und Wiederholung der Anreicherung (ADR-CATALOG-029). Reine Funktionen; die Ablage liegt in `local-store.mjs`.
// Zustände je Paar (Datensatz, Regel): pending · running · completed · deferred · retry_pending · failed · not_applicable (stale = completed, aber abgelaufen).
import { staleReason } from './lifecycle.mjs';
export const DAY = 86_400_000;
export const MAX_DUE_RECORDS = 500; // Datensätze je Lauf und Catalog (Rest im Folgelauf, faire Reihenfolge)
export const BACKLOG_EVERY_MS = 120_000; // solange Rückstand besteht, höchstens alle 2 Minuten ein Lauf
const PERMANENT = new Set(['http_404', 'http_410', 'type_not_allowed', 'format', 'schema', 'host_not_allowed', 'invalid_key', 'blocked', 'too_large', 'challenge', 'login_required', 'consent_wall', 'js_required']);
/** Fehler, bei denen ein späterer Versuch sinnvoll ist (Netz, Zeitlimit, Rate-Limit, 5xx, Limits). */
export const isTransient = (code) => !!code && code !== 'ok' && !PERMANENT.has(code);
export const backoffMs = (attempts) => Math.min(6 * 3_600_000, 300_000 * 2 ** Math.max(0, attempts - 1));
/** Wartezeit bis zur nächsten Wiederholung: ein Retry-After des Servers (F-19, begrenzt auf 24 h, mit Zufallsaufschlag) hat Vorrang vor dem Standard-Backoff. */
export const retryDelayMs = (attempts, retryAfterMs, rnd = Math.random) => (retryAfterMs != null && Number.isFinite(retryAfterMs) ? Math.round(Math.min(24 * 3_600_000, Math.max(0, retryAfterMs)) * (1 + 0.1 * rnd())) : backoffMs(attempts));

/** @param {{state:string, configHash?:string|null, nextMs?:number, lastOkMs?:number|null}|undefined} row */
export function isDue(row, rule, cfgHash, now, cur = null, contentHash = null) {
  if (!row || row.configHash !== cfgHash) return true; // neu oder Regelkonfiguration geändert
  if (cur && ['stale_config', 'stale_adapter', 'stale_content'].includes(staleReason(row, cur, { now, cacheDays: rule.limits?.cacheDays ?? 7, contentHash }) ?? '')) return true; // ADR-CATALOG-031: Link-Richtlinie/Faktenschema/Adapter/Inhalt geändert
  switch (row.state) {
    case 'completed': return now - (row.lastOkMs ?? 0) >= (rule.limits?.cacheDays ?? 7) * DAY; // abgelaufen (stale)
    case 'pending': case 'running': return true;
    default: return now >= (row.nextMs ?? 0);
  }
}
/** Reihenfolge der Abarbeitung: 0 nie versucht · 1 Rückstand/Wiederholung · 2 dauerhaft fehlgeschlagen (Frist abgelaufen) · 3 abgelaufene Ergebnisse. */
export const rankOf = (row) => (!row ? 0 : row.state === 'completed' ? 3 : row.state === 'failed' || row.state === 'not_applicable' ? 2 : 1);

/**
 * Neuer Zustand nach einem Ergebnis der Engine.
 * @param {{status:string, code:string}} res
 */
export function nextRow(prev, res, cfgHash, now, { negativeHours = 6, cur = null, contentHash = null } = {}) {
  const stamp = cur ? { evalHash: cur.eval, parts: JSON.stringify({ rule: cur.rule, linkPolicy: cur.linkPolicy, factSchema: cur.factSchema, adapter: cur.adapter }), contentHash, evaluatedMs: now, attemptMs: now } : { attemptMs: now };
  const base = { configHash: cfgHash, code: res.code, lastOkMs: prev?.lastOkMs ?? null, ...stamp, ...(res.status === 'ok' ? {} : { evalHash: prev?.evalHash ?? null, parts: prev?.parts ?? null, contentHash: prev?.contentHash ?? null, evaluatedMs: prev?.evaluatedMs ?? null }) };
  switch (res.status) {
    case 'ok': return { ...base, state: 'completed', attempts: 0, nextMs: 0, lastOkMs: now };
    case 'deferred': return { ...base, state: 'deferred', attempts: prev?.attempts ?? 0, nextMs: now };
    case 'skipped': case 'unavailable': return { ...base, state: 'not_applicable', attempts: 0, nextMs: now + DAY };
    default: { // failed
      if (isTransient(res.code)) { const attempts = (prev?.attempts ?? 0) + 1; return { ...base, state: 'retry_pending', attempts, nextMs: now + retryDelayMs(attempts, res.retryAfterMs) }; }
      return { ...base, state: 'failed', attempts: (prev?.attempts ?? 0) + 1, nextMs: now + negativeHours * 3_600_000 };
    }
  }
}
/** Ergebnisse, die zum Server übertragen werden (Aufgeschobenes und Übersprungenes bleibt lokal). */
export const uploadable = (status) => status === 'ok' || status === 'failed' || status === 'unavailable';
