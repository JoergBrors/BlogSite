// Anreicherungs-Engine (ADR-CATALOG-024): führt die Regeln eines V2-Catalogs deterministisch aus – Abhängigkeiten, Bedingungen, Grenzen, Zwischenspeicher.
// Identisch für den Agentenlauf und das Testlabor (dry). Inhalte sind unvertrauenswürdige Daten, nie Anweisungen.
import { getProvider } from './providers.mjs';
import { EnrichCache, cacheKey } from './cache.mjs';
import { findIdentifiersDetailed, truncationNote } from './extractors.mjs';

const IDENT_TYPES = ['cve', 'ghsa', 'adv', 'cwe', 'mitre_attack'];
const NEGATIVE = new Set(['http_404', 'http_410', 'type_not_allowed', 'format', 'schema', 'host_not_allowed', 'invalid_key', 'challenge', 'login_required', 'consent_wall', 'js_required']); // dauerhaft: kurz negativ zwischenspeichern
const MAX_VALUES = 10; // Werte je Regel und Eintrag (z. B. Referenzen)
/** Identität eines Quelldatensatzes (ADR-CATALOG-029): Quelle + Kennung; ohne Quelle (Testlabor) nur die Kennung. Gleiche Kennungen aus verschiedenen Quellen kollidieren nie. */
export const recordKey = (rec) => (rec._src ? `${rec._src}|${rec.external_id}` : String(rec.external_id));

/** Reihenfolge nach Abhängigkeiten (stabil in Listenreihenfolge); Zyklen → Fehler. */
export function orderRules(rules) {
  const by = new Map(rules.map((r) => [r.id, r])); const out = []; const state = new Map();
  const visit = (r, path) => {
    if (state.get(r.id) === 2) return;
    if (state.get(r.id) === 1) throw new Error('Zyklische Abhängigkeit: ' + [...path, r.id].join(' → '));
    state.set(r.id, 1);
    for (const d of r.dependsOn ?? []) { const x = by.get(d); if (!x) throw new Error(`Abhängigkeit unbekannt: ${d}`); visit(x, [...path, r.id]); }
    state.set(r.id, 2); out.push(r);
  };
  for (const r of rules) visit(r, []);
  return out;
}
const depthOf = (r, by, memo = new Map()) => { if (memo.has(r.id)) return memo.get(r.id); const d = 1 + Math.max(0, ...(r.dependsOn ?? []).map((x) => depthOf(by.get(x), by, memo))); memo.set(r.id, d); return d; };

function valuesOf(ctx, rec, field, limit, rule = null) {
  if (field === 'canonical_url') return rec.canonical_url ? [rec.canonical_url] : [];
  if (field === 'references') { // nur Verweise auf erlaubte Hosts der Regel (F-15): Seitenrahmen-Links verbrauchen sonst die Grenze je Lauf
    const hosts = (rule?.http?.allowedHosts ?? []).map((h) => String(h).toLowerCase());
    if (!hosts.length) return ctx.references.slice(0, limit);
    return ctx.references.filter((u) => { try { return hosts.includes(new URL(u).hostname.toLowerCase()); } catch { return false; } }).slice(0, limit);
  }
  if (field.startsWith('identifiers.')) return (ctx.identifiers[field.slice(12)] ?? []).slice(0, limit);
  return rec[field] ? [String(rec[field])] : [];
}
function whenOk(w, ctx, rec) {
  if (!w) return true;
  const v = valuesOf(ctx, rec, w.field, 1000);
  switch (w.operator) {
    case 'not_empty': return v.length > 0;
    case 'empty': return v.length === 0;
    case 'equals': return v.includes(w.value);
    case 'contains': return v.some((x) => String(x).includes(w.value));
    default: return false;
  }
}
const setPath = (obj, target, val) => { const p = target.split('.'); let c = obj; for (const k of p.slice(0, -1)) c = c[k] ??= {}; c[p.at(-1)] = val; }; // Ziel „enrichment.<name>“ (vom Schema begrenzt)

/**
 * @param {{key:string, visibility:string, definition:{enrichment:object,id?:string}}} catalog
 * @param {object[]} records normalisierte Datensätze (external_id, title, summary, canonical_url, evidence, attributes, _src?)
 * @param {{fetchImpl?:Function, resolve?:Function, now?:()=>number, sleep?:(ms:number)=>Promise<void>, cacheStore?:object, findSource?:Function, lookupDone?:Function, fetchOpts?:object, only?:string|null}} env
 */
export async function runEnrichment(catalog, records, env = {}) {
  const now = env.now ?? Date.now; const sleep = env.sleep ?? ((ms) => new Promise((r) => setTimeout(r, ms)));
  const cfg = catalog.definition?.enrichment; const out = { results: [], enriched: {}, steps: [], metrics: { requests: 0, cacheHits: 0, avoided: 0, bytes: 0, ms: 0, skipped: 0, byRule: {}, aborted: null }, errors: [] };
  if (!cfg?.enabled) return out;
  const cache = new EnrichCache(env.cacheStore ?? {}, { now });
  let ordered; try { ordered = orderRules(cfg.rules ?? []); } catch (e) { out.errors.push(String(e.message)); return out; }
  const byId = new Map(ordered.map((r) => [r.id, r])); const t0 = now(); const deadline = t0 + cfg.execution.maxRunSeconds * 1000; let budget = cfg.execution.maxRequestsPerRun;
  const ctxs = new Map();
  for (const rec of records) { // Ausgangskennungen: nur aus dem Datensatz selbst (Herkunft „record“)
    const text = [rec.external_id, rec.title, rec.summary, ...Object.values(rec.attributes ?? {})].join('\n');
    const fi = findIdentifiersDetailed(text, IDENT_TYPES); const cutNote = truncationNote(fi.truncated); if (cutNote) { out.metrics.identifiersTruncated = (out.metrics.identifiersTruncated ?? 0) + 1; out.metrics.truncatedIdentifierRecords = (out.metrics.truncatedIdentifierRecords ?? 0) + 1; }
    ctxs.set(recordKey(rec), { identifiers: Object.fromEntries(Object.entries(fi.ids).map(([k, v]) => [k, v])), identifiersIncomplete: cutNote || undefined, references: [...(rec.evidence ?? [])], status: {}, prov: [] });
    out.enriched[recordKey(rec)] = { enrichment: { status: 'pending', identifiers: {}, references: [], ...(cutNote ? { identifiersIncomplete: cutNote, identifiersTotal: Object.fromEntries(Object.entries(fi.truncated).map(([t, v]) => [t, v.found])) } : {}) } };
  }
  const M = (id) => (out.metrics.byRule[id] ??= { requests: 0, cacheHits: 0, ok: 0, failed: 0, skipped: 0, deferred: 0, unavailable: 0, bytes: 0, ms: 0, codes: {}, statusCodes: {} });
  const halted = new Set(); const lastReq = new Map();
  const ruleCount = ordered.filter((r) => r.enabled && (!env.only || env.only === r.id)).length; let ruleIndex = 0;
  /** Fortschritt melden (nur Zähler und Regelkennung, keine Inhalte); darf den Lauf nie stören. */
  const progress = (rule, done, total) => { if (!env.onProgress) return; try { const m = out.metrics.byRule[rule.id]; env.onProgress({ rule: rule.id, ruleType: rule.type, ruleIndex, ruleCount, done, total, ok: m?.ok ?? 0, failed: m?.failed ?? 0, requests: out.metrics.requests, cacheHits: out.metrics.cacheHits }); } catch { /* optional */ } };
  for (const rule of ordered) {
    if (env.only && env.only !== rule.id) continue;
    const m = M(rule.id);
    if (!rule.enabled) { m.skipped++; continue; }
    if (depthOf(rule, byId) > cfg.execution.maxDepth) { out.steps.push({ rule: rule.id, status: 'depth_exceeded' }); m.skipped++; continue; }
    const prov = getProvider(rule.type);
    if (!prov) { out.errors.push(`Provider fehlt: ${rule.type}`); continue; }
    let work = 0; ruleIndex++;
    const eligible = records.filter((x) => !rule.sourceIds?.length || rule.sourceIds.includes(x._src)).length; let handled = 0;
    progress(rule, 0, eligible);
    for (const rec of records) {
      if (rule.sourceIds?.length && !rule.sourceIds.includes(rec._src)) continue;
      const ctx = ctxs.get(recordKey(rec)); const rk = recordKey(rec);
      const res = { recordKey: rk, source: rec._src ?? null, externalId: String(rec.external_id), ruleId: rule.id, type: rule.type, status: 'ok', code: 'ok', data: null, identifiers: {}, references: [], provenance: [], requests: 0, cacheHits: 0, bytes: 0, ms: 0 };
      const done = () => { handled++; progress(rule, handled, eligible); ctx.status[rule.id] = res.status; out.results.push(res); m.codes[res.code] = (m.codes[res.code] ?? 0) + 1; (m.statusCodes[res.status] ??= {}); m.statusCodes[res.status][res.code] = (m.statusCodes[res.status][res.code] ?? 0) + 1; if (['ok', 'failed', 'skipped', 'deferred', 'unavailable'].includes(res.status)) m[res.status]++; else m.failed++; };
      const dep = (rule.dependsOn ?? []).find((d) => ctx.status[d] !== 'ok');
      if (dep) { Object.assign(res, { status: 'skipped', code: `dependency:${dep}` }); done(); continue; }
      if (!whenOk(rule.when, ctx, rec)) { Object.assign(res, { status: 'skipped', code: 'condition_false' }); done(); continue; }
      const values = valuesOf(ctx, rec, rule.input.field, MAX_VALUES, rule);
      if (!values.length) { Object.assign(res, { status: 'skipped', code: 'no_input' }); done(); continue; }
      const entries = []; let lastCode = 'ok'; let lastRetry = null;
      const scope = cfg.cache?.scope; const ckey = (v) => cacheKey({ provider: rule.type, input: v, rule, scope, catalogKey: catalog.key, visibility: catalog.visibility });
      const absorb = (r) => { for (const [t, vs] of Object.entries(r.identifiers ?? {})) { const set = new Set([...(ctx.identifiers[t] ?? []), ...vs]); ctx.identifiers[t] = [...set].slice(0, 100); res.identifiers[t] = [...new Set([...(res.identifiers[t] ?? []), ...vs])]; } for (const x of r.references ?? []) if (!ctx.references.includes(x) && ctx.references.length < 200) ctx.references.push(x); res.references.push(...(r.references ?? [])); if (rule.output?.includeProvenance !== false) res.provenance.push(...(r.provenance ?? [])); };
      const account = (r, cached) => { res.requests += r.requests ?? 0; res.bytes += r.bytes ?? 0; res.ms += r.ms ?? 0; m.requests += r.requests ?? 0; m.bytes += r.bytes ?? 0; m.ms += r.ms ?? 0; out.metrics.requests += r.requests ?? 0; out.metrics.bytes += r.bytes ?? 0; out.metrics.ms += r.ms ?? 0; if (cached) { res.cacheHits++; m.cacheHits++; out.metrics.cacheHits++; out.metrics.avoided++; } out.steps.length < 400 && out.steps.push({ rule: rule.id, record: rk, code: r.code, cached: !!cached, status: r.status ?? null, bytes: r.bytes ?? 0, ms: r.ms ?? 0 }); };
      if (prov.bulk) {
        if (budget <= 0 || now() > deadline) { out.metrics.aborted ??= budget <= 0 ? 'maxRequestsPerRun' : 'maxRunSeconds'; Object.assign(res, { status: 'deferred', code: 'limit' }); done(); continue; }
        const r = await prov.run({ rule, values: values.slice(0, rule.limits.maxPerRun), rec, env: { ...env, now, sleep } });
        budget -= r.requests ?? 0; account(r, false); lastCode = r.code; if (r.retryAfterMs != null) lastRetry = Math.max(lastRetry ?? 0, r.retryAfterMs); res.data = r.entries; absorb(r);
        if (r.code !== 'ok') Object.assign(res, { status: ['empty', 'target_missing', 'target_disabled'].includes(r.code) ? 'unavailable' : 'failed', code: r.code, ...(lastRetry != null ? { retryAfterMs: lastRetry } : {}) });
        done(); continue;
      }
      for (const v of values) {
        if (halted.has(rule.id)) { lastCode = 'rate_limited'; break; }
        const key = ckey(v); const c = cfg.cache?.enabled === false || env.noCache ? { hit: false } : cache.get(key, { ttlDays: rule.limits.cacheDays, negativeHours: cfg.cache?.negativeCacheHours ?? 6 });
        if (c.hit) { account({ code: c.ok ? 'ok' : (c.code ?? 'cached_failure'), requests: 0 }, true); if (c.ok) { entries.push(c.data.data); absorb(c.data); lastCode = 'ok'; } else lastCode = c.code ?? 'cached_failure'; continue; }
        if (env.cacheOnly) { out.metrics.skipped++; lastCode = 'cache_miss'; continue; } // Reenrichment aus dem Cache: kein Abruf
        if (work >= rule.limits.maxPerRun || budget <= 0 || now() > deadline) { out.metrics.aborted ??= budget <= 0 ? 'maxRequestsPerRun' : now() > deadline ? 'maxRunSeconds' : null; lastCode = 'limit'; out.metrics.skipped++; continue; }
        const wait = (lastReq.get(rule.id) ?? 0) + rule.limits.minIntervalMs - now(); if (wait > 0) await sleep(wait);
        const r = await prov.run({ rule, value: v, rec, env: { ...env, now, sleep } });
        lastReq.set(rule.id, now()); work++; budget -= r.requests ?? 0; account(r, false); lastCode = r.code; if (r.retryAfterMs != null) lastRetry = Math.max(lastRetry ?? 0, r.retryAfterMs);
        if (r.code === 'ok') { entries.push(r.data); absorb(r); cache.set(key, true, { data: r.data, identifiers: r.identifiers, references: r.references, provenance: r.provenance }); }
        else { if (r.code === 'rate_limited') halted.add(rule.id); else if (NEGATIVE.has(r.code)) cache.set(key, false, null, r.code); }
      }
      if (entries.length) { res.data = rule.type === 'article_url' ? entries[0] : entries; } else { Object.assign(res, { status: lastCode === 'limit' || lastCode === 'cache_miss' ? 'deferred' : 'failed', code: lastCode, ...(lastRetry != null ? { retryAfterMs: lastRetry } : {}) }); }
      done();
    }
  }
  for (const rec of records) { // Zielstruktur je Eintrag (nur Daten aus erfolgreichen Regeln)
    const rk = recordKey(rec); const ctx = ctxs.get(rk); const e = out.enriched[rk].enrichment;
    e.identifiers = Object.fromEntries(Object.entries(ctx.identifiers).filter(([, v]) => v.length)); e.references = ctx.references.slice(0, 50);
    for (const r of out.results.filter((x) => x.recordKey === rk && x.status === 'ok' && x.data != null)) setPath(out.enriched[rk], byId.get(r.ruleId).output.target, r.data);
    e.status = out.results.some((x) => x.recordKey === rk && x.status === 'ok') ? 'enriched' : 'unchanged';
  }
  out.metrics.ms = Math.max(out.metrics.ms, now() - t0);
  return out;
}
