// Zwischenspeicher der Anreicherung (ADR-CATALOG-024): positiv (Regel `cacheDays`) und negativ (`negativeCacheHours`), Schlüssel aus Provider,
// normalisierter Eingabe, Regelkonfiguration und Geltungsbereich. Private Catalogs teilen nie mit anderen (Schlüssel enthält den Catalog).
import { createHash } from 'node:crypto';

export const MAX_ENTRIES = 2000;
const stable = (v) => JSON.stringify(v, (k, x) => (x && typeof x === 'object' && !Array.isArray(x) ? Object.fromEntries(Object.entries(x).sort(([a], [b]) => (a < b ? -1 : 1))) : x));

/** Hash der für das Ergebnis relevanten Regelkonfiguration (ohne Name/Aktivierung/Grenzen je Lauf). */
export function configHash(rule) {
  const { id, name, enabled, limits, dependsOn, when, sourceIds, ...rest } = rule; // eslint-disable-line no-unused-vars
  return createHash('sha256').update(stable(rest)).digest('hex').slice(0, 16);
}

export function cacheKey({ provider, input, rule, scope, catalogKey, visibility }) {
  const sc = visibility === 'private' || scope === 'catalog' ? `catalog:${catalogKey}` : 'public';
  return createHash('sha256').update(stable([provider, String(input), configHash(rule), sc])).digest('hex');
}

export class EnrichCache {
  /** @param {Record<string,{at:number,ok:boolean,data?:any}>} store persistenter Teil des Agent-Zustands */
  constructor(store = {}, { now = Date.now } = {}) { this.store = store; this.now = now; }
  /** @returns {{hit:boolean, ok?:boolean, data?:any}} */
  get(key, { ttlDays = 7, negativeHours = 6 } = {}) {
    const e = this.store[key]; if (!e) return { hit: false };
    const age = this.now() - e.at;
    if (e.ok ? age < ttlDays * 86_400_000 : age < negativeHours * 3_600_000) return { hit: true, ok: e.ok, data: e.data, code: e.code };
    delete this.store[key]; return { hit: false };
  }
  set(key, ok, data, code = 'ok') {
    this.store[key] = ok ? { at: this.now(), ok: true, data } : { at: this.now(), ok: false, code };
    const keys = Object.keys(this.store);
    if (keys.length > MAX_ENTRIES) for (const k of keys.sort((a, b) => this.store[a].at - this.store[b].at).slice(0, keys.length - MAX_ENTRIES)) delete this.store[k];
  }
}
