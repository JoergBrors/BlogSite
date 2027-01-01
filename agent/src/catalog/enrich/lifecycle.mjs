// Konfigurationsbewusster Lebenszyklus der Anreicherung (ADR-CATALOG-031, M1/M2). Reine Funktionen, keine Ein-/Ausgabe.
// Je Paar (Datensatz, Regel) wird festgehalten, mit WELCHER Konfiguration ausgewertet wurde (evaluatedConfigHash). Ändert sich ein Teil
// (Regel, Link-Richtlinie, Faktenschema, Adapterversion), ist genau dieses Paar `stale_*` – unabhängig vom Ablauf der Cache-Zeit.
import { createHash } from 'node:crypto';
import { configHash } from './cache.mjs';
import { linkPolicyHash } from '../deeplink.mjs';

export const LIFECYCLE_V = 1;
export const STATES = Object.freeze(['pending', 'running', 'complete', 'partial', 'failed', 'stale_config', 'stale_content', 'stale_adapter', 'skipped', 'not_applicable']);
const stable = (v) => JSON.stringify(v, (k, x) => (x && typeof x === 'object' && !Array.isArray(x) ? Object.fromEntries(Object.entries(x).sort(([a], [b]) => (a < b ? -1 : 1))) : x));
const h = (v) => createHash('sha256').update(stable(v)).digest('hex').slice(0, 16);

/** Hash der Faktenschemas eines Catalogs (Daten, keine Logik); ohne Schemas stabil `none`. */
export const factSchemaHash = (schemas) => (Array.isArray(schemas) && schemas.length ? h(schemas) : 'none');
/** Hash der für Anreicherung relevanten Datensatzfelder (Inhaltsänderung ⇒ stale_content). */
export const contentHashOf = (rec, fields = ['title', 'url', 'canonical_url', 'summary', 'external_id']) => h(fields.map((f) => rec?.[f] ?? null));

/**
 * Aktuelle Konfigurationsteile einer Regel.
 * @param {object} rule Regel
 * @param {object} def Catalog-Definition (linkPolicy, factSchemas)
 * @param {(ruleType:string)=>string|null} adapterVersionOf Versionsauflösung (Registry); unbekannt ⇒ null
 */
export function currentParts(rule, def = {}, adapterVersionOf = () => null) {
  const parts = { rule: configHash(rule), linkPolicy: def.linkPolicy?.enabled ? linkPolicyHash(def.linkPolicy) : 'off', factSchema: factSchemaHash(def.factSchemas), adapter: String(adapterVersionOf(rule.type ?? rule.provider ?? '') ?? 'unknown'), v: LIFECYCLE_V };
  return { ...parts, eval: h(parts) };
}

/** Teile, die sich gegenüber der gespeicherten Auswertung geändert haben (leer = aktuell). Unbekannte Altzeilen gelten als aktuell. */
export function changedParts(row, cur) {
  if (!row?.evalHash) return row && row.configHash !== cur.rule ? ['rule'] : [];
  let old = {}; try { old = JSON.parse(row.parts ?? '{}'); } catch { /* beschädigt ⇒ alles neu */ }
  return ['rule', 'linkPolicy', 'factSchema', 'adapter'].filter((k) => old[k] !== cur[k]);
}

/**
 * Grund für Neuauswertung oder null. Reihenfolge: Konfiguration · Adapter · Inhalt · Ablauf.
 * @returns {'stale_config'|'stale_adapter'|'stale_content'|'expired'|null}
 */
export function staleReason(row, cur, { now = Date.now(), cacheDays = 7, contentHash = null } = {}) {
  if (!row) return null;
  const ch = changedParts(row, cur);
  if (ch.some((k) => k !== 'adapter')) return 'stale_config';
  if (ch.includes('adapter')) return 'stale_adapter';
  if (contentHash && row.contentHash && row.contentHash !== contentHash) return 'stale_content';
  if (row.state === 'completed' && now - (row.lastOkMs ?? 0) >= cacheDays * 86_400_000) return 'expired';
  return null;
}

/** Sichtbarer Lebenszyklus-Zustand eines Paares (für Server/Monitor); `reason` aus staleReason. */
export function lifecycleState(row, reason = null, { partial = false } = {}) {
  if (!row) return 'pending';
  if (reason === 'stale_config' || reason === 'stale_adapter' || reason === 'stale_content') return reason;
  switch (row.state) {
    case 'completed': return partial ? 'partial' : 'complete';
    case 'pending': case 'deferred': case 'retry_pending': return 'pending';
    case 'running': return 'running';
    case 'failed': return 'failed';
    case 'not_applicable': return 'not_applicable';
    default: return 'pending';
  }
}
