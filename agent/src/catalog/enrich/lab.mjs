// Testlabor der Anreicherung (ADR-CATALOG-024): führt EINE gespeicherte Regel (samt Abhängigkeiten) mit derselben Engine und derselben URL-Richtlinie
// aus wie der Lauf – aber ohne Speichern: leerer Zwischenspeicher, keine Übertragung, keine Änderung am Zustand. Ergebnis passt in die Befehlsantwort (≤ 2 KB).
import { runEnrichment } from './engine.mjs';
import { findIdentifiers } from './extractors.mjs';
import { runSource } from '../engine.mjs';

const IDS = ['cve', 'ghsa', 'adv', 'cwe', 'mitre_attack'];
const cnt = (o) => Object.fromEntries(Object.entries(o ?? {}).filter(([, v]) => v?.length).map(([k, v]) => [k, v.length]));

/** @param {{definition:object,key?:string,visibility?:string}} cat @param {{rule:string,url?:string}} p @param {{fetchImpl?:Function,resolve?:Function}} o */
export async function enrichTest(cat, p, o = {}) {
  const def = cat.definition ?? {}; const en = def.enrichment;
  if (Number(def.schemaVersion) !== 2 || !en) return { code: 'not_v2' };
  const byId = new Map((en.rules ?? []).map((r) => [r.id, r]));
  if (!byId.has(p.rule)) return { code: 'unknown_rule' };
  const need = new Set(); const add = (id) => { if (need.has(id) || !byId.has(id)) return; need.add(id); (byId.get(id).dependsOn ?? []).forEach(add); }; add(p.rule);
  const rules = [...byId.values()].filter((r) => need.has(r.id)).map((r) => ({ ...r, enabled: true, sourceIds: [] })); // auch deaktivierte Regeln testen
  const catalog = { key: cat.key ?? def.id ?? 'lab', visibility: cat.visibility ?? def.visibility ?? 'public', definition: { ...def, enrichment: { ...en, enabled: true, rules, execution: { ...en.execution, maxRequestsPerRun: Math.min(en.execution?.maxRequestsPerRun ?? 20, 20) } } } };
  let rec;
  if (p.url) rec = { external_id: 'lab:test', title: '(Testeintrag)', summary: '', canonical_url: String(p.url) };
  else { // erster Eintrag der Quelle der Regel (lesend, nichts wird übertragen)
    const sid = byId.get(p.rule).sourceIds?.[0] ?? (def.sources ?? []).find((s) => s.enabled !== false && !s.lookup)?.id ?? (def.sources ?? []).find((s) => !s.lookup)?.id;
    const s = (def.sources ?? []).find((x) => x.id === sid); if (!s) return { code: 'no_source' };
    const r = await runSource(s, { fetchOpts: o, retries: 0 }); if (!r.records?.length) return { code: r.code === 'ok' ? 'empty' : r.code };
    rec = r.records[0];
  }
  const own = (cid, sid) => { if (cid !== def.id) return null; const s = (def.sources ?? []).find((x) => x.id === sid); return s ? { source: s, catalogEnabled: true } : null; };
  const res = await runEnrichment(catalog, [rec], { fetchImpl: o.fetchImpl, resolve: o.resolve, cacheStore: {}, findSource: own, lookupDone: () => ({}), sleep: async () => {} });
  const e = res.enriched[rec.external_id]?.enrichment ?? {};
  const before = cnt(findIdentifiers([rec.external_id, rec.title, rec.summary].join('\n'), IDS));
  const prov = [...new Set(res.results.flatMap((r) => r.provenance ?? []).map((x) => `${x.field}=${x.method}`))].slice(0, 8);
  const out = { rec: String(rec.title ?? '').slice(0, 70), url: String(rec.canonical_url ?? '').slice(0, 120),
    steps: res.results.slice(0, 8).map((r) => ({ r: r.ruleId, s: r.status, c: r.code, q: r.requests, h: r.cacheHits, b: r.bytes, ms: r.ms })),
    before: { ident: before }, after: { ident: cnt(e.identifiers), refs: (e.references ?? []).length, fields: Object.keys(e).filter((k) => !['status', 'identifiers', 'references'].includes(k)), title: String(e.article?.title ?? '').slice(0, 80) },
    prov, req: res.metrics.requests, err: res.errors.slice(0, 1) };
  while (JSON.stringify(out).length > 1900 && (out.prov.length || out.steps.length > 1)) { if (out.prov.length) out.prov.pop(); else out.steps.pop(); }
  const failed = res.results.find((r) => r.ruleId === p.rule && r.status !== 'ok');
  return { code: failed ? failed.code : 'ok', data: out };
}
