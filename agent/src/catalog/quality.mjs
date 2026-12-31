// Quality Gate (ADR-CATALOG-030, AP6): deterministische, konfigurierbare Qualitätsberichte je Quelle, Anreicherungsregel und Komponente.
// Regeln: kein Durchschnitt (Gesamturteil = schlechtester Befund), kritische Befunde gleichen nichts aus, Unbekanntes bleibt `unknown` (nie 0),
// jede Aussage trägt Stichproben mit Quelle als Beleg, Kosten sind geschätzt/gemessen getrennt und bei Unkenntnis `null`.
import { readFileSync } from 'node:fs';

export const PROFILE = JSON.parse(readFileSync(new URL('./quality-profile.json', import.meta.url), 'utf8'));
export const VERDICTS = ['pass', 'unknown', 'fail'];
const RANK = { pass: 0, unknown: 1, fail: 2 };
const worst = (list) => list.reduce((w, c) => (RANK[c.verdict] > RANK[w] ? c.verdict : w), 'pass');
const merge = (base, over) => { const o = structuredClone(base); for (const [k, v] of Object.entries(over ?? {})) o[k] = v && typeof v === 'object' && !Array.isArray(v) ? merge(o[k] ?? {}, v) : v; return o; };
const rate = (n, d) => (d > 0 ? +(n / d).toFixed(3) : null);
const PRIVATE = /(^|\.)(localhost|local|internal|lan|home|corp|intranet)$|^(10|127|169\.254|192\.168)\.|^172\.(1[6-9]|2\d|3[01])\./i;
const SECRETISH = /secret|passw|credential|api[-_]?key|token|authorization|bearer/i;

/** @param {{id:string,scope:string,value:any,threshold?:any,op?:string,critical?:boolean,evidence?:any[],why?:string}} c */
function check(c) {
  let verdict;
  if (c.value === null || c.value === undefined) verdict = 'unknown';
  else if (c.op === 'min') verdict = c.value >= c.threshold ? 'pass' : 'fail';
  else if (c.op === 'max') verdict = c.value <= c.threshold ? 'pass' : 'fail';
  else if (c.op === 'zero') verdict = c.value === 0 ? 'pass' : 'fail';
  else verdict = c.value === true ? 'pass' : 'fail';
  return { ...c, verdict, evidence: (c.evidence ?? []).slice(0, 3) };
}

/** Sicherheits- und Berechtigungsprüfung der Konfiguration (deterministisch, immer kritisch). */
export function securityChecks(def) {
  const out = []; const bad = [];
  const walk = (o, path) => { if (!o || typeof o !== 'object') return; for (const [k, v] of Object.entries(o)) { if (SECRETISH.test(k) && !/^(secretRef|authRef)$/.test(k)) bad.push(`${path}.${k}`); walk(v, `${path}.${k}`); } };
  walk(def, 'def');
  out.push(check({ id: 'no_credentials_in_config', scope: 'security', value: bad.length, op: 'zero', critical: true, evidence: bad.map((b) => ({ at: b })) }));
  const urls = (def.sources ?? []).map((s) => ({ id: s.id, url: s.url })).filter((s) => s.url);
  const hosts = (def.enrichment?.rules ?? []).flatMap((r) => (r.http?.allowedHosts ?? []).map((h) => ({ id: r.id, url: `https://${h}/` })));
  const unsafe = [];
  for (const x of [...urls, ...hosts]) { let u; try { u = new URL(String(x.url).replace(/\{[^}]*\}/g, 'x')); } catch { unsafe.push({ at: x.id, why: 'ungültige Adresse' }); continue; } if (u.protocol !== 'https:') unsafe.push({ at: x.id, why: 'kein https' }); else if (u.username || u.password) unsafe.push({ at: x.id, why: 'Zugangsdaten in der Adresse' }); else if (PRIVATE.test(u.hostname) || /^[\d.]+$/.test(u.hostname) || u.hostname.includes('*')) unsafe.push({ at: x.id, why: 'lokale/private Adresse, IP oder Platzhalter' }); }
  out.push(check({ id: 'only_public_https_hosts', scope: 'security', value: unsafe.length, op: 'zero', critical: true, evidence: unsafe }));
  out.push(check({ id: 'no_automatic_publication', scope: 'security', value: !JSON.stringify(def).match(/"(autoPublish|publish)"\s*:\s*true/), critical: true }));
  return out;
}

/** @param {object} d Ergebnis von runDryRun @param {object} def Definition @param {object} [p] Profilüberschreibung @param {{now?:number, probes?:object[]}} [o] */
export function evaluate(d, def, p = {}, o = {}) {
  const prof = merge(PROFILE, p); const now = o.now ?? Date.now(); const recs = d.recordsOut ?? [];
  const sources = (d.sources ?? []).map((s) => {
    const rs = recs.filter((r) => r.src === s.id); const n = rs.length; const dates = rs.map((r) => Date.parse(r.published ?? r.updated ?? '')).filter(Number.isFinite);
    const age = dates.length ? +((now - Math.max(...dates)) / 86_400_000).toFixed(1) : null; const ev = (list) => list.slice(0, 3).map((r) => ({ src: s.id, id: r.id, url: r.url, title: r.title }));
    const checks = [
      check({ id: 'reachable', scope: s.id, value: !/^(network|blocked|robots_disallowed|too_large|invalid|rate_limited|lookup_needs_key|http_\d+)$/.test(s.code), critical: true, evidence: s.code === 'ok' || ['schema', 'format'].includes(s.code) ? [] : [{ src: s.id, code: s.code }] }),
      check({ id: 'records', scope: s.id, value: ['ok', 'schema'].includes(s.code) ? s.kept : null, threshold: prof.source.minRecords, op: 'min' }),
      check({ id: 'freshness_days', scope: s.id, value: age, threshold: prof.freshness.maxAgeDays, op: 'max', evidence: ev(rs.slice(0, 1)) }),
      check({ id: 'date_coverage', scope: s.id, value: n ? rate(rs.filter((r) => r.published || r.updated).length, n) : null, threshold: prof.source.minDateCoverage, op: 'min', evidence: ev(rs.filter((r) => !r.published && !r.updated)) }),
      check({ id: 'url_coverage', scope: s.id, value: n ? rate(rs.filter((r) => r.url).length, n) : null, threshold: prof.source.minUrlCoverage, op: 'min', evidence: ev(rs.filter((r) => !r.url)) }),
      check({ id: 'duplicate_rate', scope: s.id, value: s.total ? rate(s.dups, s.total) : null, threshold: prof.source.maxDuplicateRate, op: 'max' }),
      check({ id: 'mapping_complete', scope: s.id, value: s.code === 'schema' ? false : s.code === 'ok' ? (s.total ? s.invalid === 0 : null) : null, evidence: s.invalid ? [{ src: s.id, unmappable: s.invalid }] : [] }),
    ];
    return { id: s.id, type: s.type, verdict: worst(checks), checks, unknown: checks.filter((c) => c.verdict === 'unknown').map((c) => c.id) };
  });
  const rules = Object.entries(d.rules ?? {}).map(([id, m]) => {
    const total = (m.ok ?? 0) + (m.failed ?? 0); const rr = (def.enrichment?.rules ?? []).find((r) => r.id === id);
    const checks = [check({ id: 'failed_rate', scope: id, value: total ? rate(m.failed, total) : null, threshold: prof.rule.maxFailedRate, op: 'max', evidence: Object.entries(m.codes ?? {}).filter(([c]) => c !== 'ok').map(([code, n]) => ({ rule: id, code, n })) }),
      check({ id: 'provenance', scope: id, value: rr ? rr.output?.includeProvenance === true : null, critical: false }),
      check({ id: 'cost_known', scope: id, value: null, why: 'Kosten der Regel (Requests/Bytes gemessen; Geldwert unbekannt)' })];
    return { id, type: rr?.type ?? null, verdict: worst(checks.filter((c) => c.id !== 'cost_known')), measured: { requests: m.requests ?? 0, cacheHits: m.cacheHits ?? 0, bytes: m.bytes ?? 0, ms: m.ms ?? 0, ok: m.ok ?? 0, failed: m.failed ?? 0 }, checks, unknown: checks.filter((c) => c.verdict === 'unknown').map((c) => c.id) };
  });
  const PRIMARY = /^(CVE-\d{4}-\d{4,7}|GHSA(?:-[2-9cfghjmpqrvwx]{4}){3})$/i; // nur Datensätze, deren eigene Kennung die Schwachstelle ist, sind vergleichbar (Erwähnungen in Titeln anderer Beiträge nicht)
  const byId = new Map(); for (const r of recs) { const m = PRIMARY.exec(String(r.id ?? '').trim()); if (m) { const k = String(r.id).toUpperCase(); (byId.get(k) ?? byId.set(k, []).get(k)).push(r); } }
  const conflicts = []; let multi = 0; for (const [k, list] of byId) { const srcs = new Set(list.map((x) => x.src)); if (srcs.size < 2) continue; multi++; const ds = list.map((x) => Date.parse(x.published ?? '')).filter(Number.isFinite); if (ds.length > 1 && Math.max(...ds) - Math.min(...ds) > 86_400_000) conflicts.push({ identifier: k, sources: [...srcs], note: 'abweichende Veröffentlichungsdaten' }); }
  const llm = d.stages?.find((s) => s.stage === 'llm_context'); const kn = d.stages?.find((s) => s.stage === 'knowledge');
  const idTotal = (llm?.out?.identifiersInContext ?? 0) + (llm?.out?.identifiersMissing ?? 0);
  const dryFailed = (d.stages ?? []).filter((s) => s.status === 'failed').map((s) => s.stage);
  const comp = [
    check({ id: 'chain_without_failed_stage', scope: 'component', value: d.code === 'ok' ? dryFailed.length === 0 : null, critical: true, evidence: dryFailed.map((s) => ({ stage: s })) }),
    check({ id: 'identifier_in_llm_context', scope: 'component', value: idTotal ? rate(llm.out.identifiersInContext, idTotal) : null, threshold: prof.component.minIdentifierInContext, op: 'min' }),
    check({ id: 'mcp_availability', scope: 'component', value: null, why: 'serverseitig (MCP) nicht im Dry-Run ausgeführt: unknown' }),
    check({ id: 'persistence_executed', scope: 'component', value: d.stages?.find((s) => s.stage === 'persistence')?.status === 'simulated' ? null : d.stages?.find((s) => s.stage === 'persistence')?.status === 'ok', critical: false }),
    check({ id: 'source_consistency', scope: 'component', value: multi ? rate(conflicts.length, multi) : null, threshold: prof.component.maxConflictRate, op: 'max', evidence: conflicts }),
    check({ id: 'requests_within_budget', scope: 'component', value: d.usage ? d.usage.requests : null, threshold: prof.component.maxRequests, op: 'max' }),
    check({ id: 'context_tokens', scope: 'component', value: llm?.out?.tokensEst ?? null, threshold: prof.component.maxContextTokens, op: 'max' }),
    check({ id: 'knowledge_items', scope: 'component', value: kn?.out?.items ?? null, threshold: 1, op: 'min' }),
    ...securityChecks(def),
  ];
  const criticalFail = [...sources.flatMap((s) => s.checks), ...comp].filter((c) => c.critical && c.verdict === 'fail').map((c) => `${c.scope}:${c.id}`);
  const all = [...sources.map((s) => ({ verdict: s.verdict })), ...rules.map((r) => ({ verdict: r.verdict })), ...comp];
  const verdict = criticalFail.length ? 'fail' : worst(all);
  const unknown = [...sources.flatMap((s) => s.checks), ...rules.flatMap((r) => r.checks), ...comp].filter((c) => c.verdict === 'unknown').map((c) => `${c.scope}:${c.id}`);
  const cost = { estimated: null, measured: { requests: d.usage?.requests ?? null, bytes: d.usage?.bytes ?? null, ms: (d.stages ?? []).reduce((a, s) => a + (s.ms ?? 0), 0) }, note: 'Geldkosten unbekannt (keine Modellaufrufe im Dry-Run); nicht als 0 gewertet.' };
  return { profile: prof.id, verdict, blocking: criticalFail, unknown, sources, rules, component: { verdict: worst(comp), checks: comp }, cost, summary: { sources: sources.length, rules: rules.length, checks: sources.reduce((a, s) => a + s.checks.length, 0) + rules.reduce((a, r) => a + r.checks.length, 0) + comp.length, failed: [...sources.flatMap((s) => s.checks), ...rules.flatMap((r) => r.checks), ...comp].filter((c) => c.verdict === 'fail').length } };
}

/** Findings-Form für EngineeringStore::saveReport (id, verdict, critical). Maximal 60, schlechteste zuerst. */
export function toFindings(rep) {
  const rows = [...rep.sources.flatMap((s) => s.checks), ...rep.rules.flatMap((r) => r.checks.filter((c) => c.id !== 'cost_known')), ...rep.component.checks];
  return rows.sort((a, b) => RANK[b.verdict] - RANK[a.verdict]).slice(0, 60).map((c) => ({ id: `${c.scope}:${c.id}`, verdict: c.verdict, ...(c.critical ? { critical: c.critical && c.verdict === 'fail' } : {}) }));
}
