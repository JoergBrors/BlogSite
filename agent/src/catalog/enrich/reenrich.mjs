// Administratives Reenrichment (ADR-CATALOG-031, M2): gezielte Neuauswertung nach Scope und Modus. Reine Auswahl-Logik (keine Ein-/Ausgabe);
// die Ausführung übernimmt der Catalog-Worker mit denselben Regeln, Limits, SSRF-Schutz und Grenzen wie der reguläre Lauf.
import { staleReason, contentHashOf } from './lifecycle.mjs';

export const MODES = Object.freeze(['dry_run', 'stale_only', 'from_cache', 'force_fetch', 'retry_failed', 'full']);
export const MAX_LIMIT = 500;
const ID = /^[a-z0-9][a-z0-9._:-]{0,127}$/i; const RULE = /^[a-z][a-z0-9-]{1,38}$/; const SRC = /^[a-z0-9][a-z0-9-]{1,38}$/; const HASH = /^[0-9a-f]{16}$/;

/** Befehlsparameter strikt prüfen; ungültig ⇒ null (nie mit Teilangaben ausführen). */
export function validSpec(p) {
  if (!p || typeof p !== 'object' || !/^[0-9A-HJKMNP-TV-Z]{26}$/.test(String(p.runId ?? '')) || !/^[a-z0-9][a-z0-9.-]{2,59}$/.test(String(p.catalog ?? '')) || !MODES.includes(p.mode)) return null;
  const sc = p.scope ?? {}; const scope = {};
  for (const [k, re] of [['source', SRC], ['rule', RULE], ['record', ID], ['adapter', RULE], ['evaluatedConfigHash', HASH]]) { if (sc[k] == null) continue; if (typeof sc[k] !== 'string' || !re.test(sc[k])) return null; scope[k] = sc[k]; }
  const limit = Math.max(1, Math.min(MAX_LIMIT, Math.trunc(Number(p.limit) || 100)));
  return { runId: p.runId, catalog: p.catalog, mode: p.mode, scope, limit };
}

/**
 * Auswahl der Paare (Datensatz, Regel). `rows` = Queue-Zeilen (Map), `cpOf(rule)` = aktuelle Konfigurationsteile.
 * @returns {{pairs:{rec:object, rule:object, reason:string}[], counts:object}}
 */
export function selectPairs(records, rules, rows, cpOf, spec, now) {
  const counts = { inScope: 0, selected: 0, byReason: {}, byRule: {}, overBudget: 0 }; const pairs = [];
  for (const rec of records) {
    if (spec.scope.source && rec._src !== spec.scope.source) continue; if (spec.scope.record && String(rec.external_id) !== spec.scope.record) continue;
    for (const rule of rules) {
      if (rule.sourceIds?.length && !rule.sourceIds.includes(rec._src)) continue; if (spec.scope.rule && rule.id !== spec.scope.rule) continue; if (spec.scope.adapter && rule.type !== spec.scope.adapter) continue;
      const row = rows.get(`${rec._src}|${rec.external_id}|${rule.id}`); if (spec.scope.evaluatedConfigHash && row?.evalHash !== spec.scope.evaluatedConfigHash) continue;
      counts.inScope++;
      const cur = cpOf(rule); let why = !row ? 'new' : (staleReason(row, cur, { now, cacheDays: rule.limits?.cacheDays ?? 7, contentHash: contentHashOf(rec) }) ?? (['failed', 'retry_pending', 'deferred'].includes(row.state) ? 'failed' : null));
      const pick = spec.mode === 'retry_failed' ? (!!row && ['failed', 'retry_pending', 'not_applicable'].includes(row.state) && (why = 'failed')) : ['from_cache', 'force_fetch', 'full'].includes(spec.mode) ? (why ??= 'forced', true) : why !== null; // dry_run/stale_only: nur Fälliges
      if (!pick) continue;
      if (pairs.length >= spec.limit * Math.max(1, rules.length)) { counts.overBudget++; continue; }
      pairs.push({ rec, rule, reason: why }); counts.selected++; counts.byReason[why] = (counts.byReason[why] ?? 0) + 1; counts.byRule[rule.id] = (counts.byRule[rule.id] ?? 0) + 1;
    }
  }
  return { pairs, counts };
}
