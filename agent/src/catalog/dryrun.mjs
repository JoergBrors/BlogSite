// Isolierter Dry-Run einer vollständigen Catalog- und Anreicherungskette (ADR-CATALOG-030, AP5).
// Stufen: discovery → parsing → mapping → filtering → normalization → deduplication → lookup → enrichment → persistence → knowledge → mcp → llm_context.
// Isolation: nichts wird auf Platte, in Datenbanken oder zum Server geschrieben; Zwischenspeicher ist leer und verworfen; nur GET.
// Datenquellen: `fixtures` (synthetisch oder aufgezeichnet, kein Netz) oder – nur mit allowLive:true und eigenem Request-Limit – echte GET-Abrufe.
// Ehrlichkeit: Stufen, die serverseitig stattfinden (persistence/knowledge/mcp), werden hier nur `simulated` und zählen nie als bestanden (belegt durch PHP-Tests bzw. einen eigenen `sink`).
import { runSource } from './engine.mjs';
import { runEnrichment } from './enrich/engine.mjs';
import { analyzeBody } from './probe.mjs';
import { findIdentifiersDetailed } from './enrich/extractors.mjs';
import { buildContext, knowledgeText } from '../research/context.mjs';
import { classificationEvidence, classifyDetail, inheritClassification, docCtx, fetchReference, selectLinks, linkPolicyHash, normalizeLink, classifyDoc } from './deeplink.mjs';
import { extractFacts, uploadShape } from './facts-engine.mjs';

export const STAGES = ['discovery', 'parsing', 'mapping', 'filtering', 'normalization', 'deduplication', 'lookup', 'enrichment', 'deeplinks', 'persistence', 'knowledge', 'mcp', 'llm_context'];
export const STAGE_STATUS = ['ok', 'failed', 'skipped', 'simulated', 'blocked'];
export const LIMITS = Object.freeze({ maxRequests: 50, maxRecords: 200, maxDocs: 20 });
const PUB = async () => [{ address: '93.184.216.34', family: 4 }];
const reply = (f) => ({ status: f.status ?? 200, headers: new Headers(f.headers ?? {}), arrayBuffer: async () => new TextEncoder().encode(String(f.body ?? '')).buffer, text: async () => String(f.body ?? '') });

/** Fetch-Ersatz aus Fixtures (kein Netz). Unbekannte Adressen schlagen mit `fixture_missing` fehl. */
export const fixtureFetch = (fixtures) => async (u) => { const f = fixtures?.[u] ?? fixtures?.[String(u).replace(/#.*$/, '')]; if (!f) throw Object.assign(new Error('fixture_missing'), { fixture: true }); return reply(f); };

/** In-Memory-Senke: prüft nur die Annahmeregeln, schreibt nichts (Stufe bleibt `simulated`). */
export function memorySink() {
  return { kind: 'memory', simulated: true, store(records, enriched) {
    const rejected = []; for (const r of records) { if (!r.external_id || String(r.external_id).length > 190) rejected.push({ id: String(r.external_id ?? '').slice(0, 40), code: 'bad_external_id' }); else if (JSON.stringify(enriched[r._key] ?? {}).length > 200_000) rejected.push({ id: r.external_id, code: 'too_large' }); }
    return { stored: records.length - rejected.length, rejected };
  } };
}

/**
 * @param {{key?:string, visibility?:string, definition:object}} cat
 * @param {{mode?:'fixture'|'live', allowLive?:boolean, fixtures?:Record<string,{status?:number,headers?:object,body:string}>, fetchImpl?:Function, resolve?:Function, limits?:object, sink?:object, now?:()=>number, sources?:string[]}} o
 */
export async function runDryRun(cat, o = {}) {
  const def = cat.definition ?? {}; const lim = { ...LIMITS, ...(o.limits ?? {}) }; const now = o.now ?? Date.now; const mode = o.mode ?? 'fixture';
  if (mode === 'live' && o.allowLive !== true) return { code: 'live_not_approved', stages: [], note: 'Live-GET-Abrufe brauchen eine ausdrückliche Freigabe je Auftrag (allowLive).' };
  const used = { requests: 0, external: 0, fixture: 0, bytes: 0, refused: 0, byUrl: {}, methods: new Set(), missingFixtures: new Set() }; const bodies = new Map(); const tStart = now();
  const base = mode === 'live' ? o.fetchImpl : (async (u) => { const f = o.fixtures?.[u] ?? o.fixtures?.[String(u).replace(/#.*$/, '')]; if (!f) { used.missingFixtures.add(String(u)); throw Object.assign(new Error('fixture_missing'), { fixture: true }); } return reply(f); });
  const fetchImpl = async (u, init) => {
    if (used.requests >= lim.maxRequests) { used.refused++; throw new Error('Request-Limit des Dry-Runs erreicht'); }
    used.requests++; if (mode === 'live') used.external++; else used.fixture++; used.methods.add(String(init?.method ?? 'GET').toUpperCase()); used.byUrl[u] = (used.byUrl[u] ?? 0) + 1;
    const r = await base(u, init);
    try { const c = typeof r.clone === 'function' ? r.clone() : r; const buf = Buffer.from(await c.arrayBuffer()); used.bytes += buf.length; if (!bodies.has(u)) bodies.set(u, { status: r.status, headers: Object.fromEntries([...(r.headers?.entries?.() ?? [])]), body: buf.toString('utf8') }); } catch { /* Aufzeichnung ist optional */ }
    return r;
  };
  // Live: derselbe sichere Transport wie Probe und Catalog-Abruf (SSRF-Prüfung, DNS-Pinning, TLS, Weiterleitungsprüfung); nur beobachtet und gezählt, nie ersetzt.
  // Eine eingespeiste fetchImpl (Tests) bleibt möglich. Ohne sie gab es vorher keine Transportfunktion → jeder Abruf scheiterte als „network“ mit 0 Byte (Root Cause P0).
  const observe = (ev) => { if (ev.error) return; used.bytes += ev.bytes ?? 0; if (!bodies.has(ev.url)) bodies.set(ev.url, { status: ev.status, headers: Object.fromEntries([...(ev.headers?.entries?.() ?? [])]), body: String(ev.text ?? '') }); };
  const gate = ({ url }) => { if (used.requests >= lim.maxRequests) { used.refused++; throw Object.assign(new Error('Request-Limit des Dry-Runs erreicht'), { tcode: 'budget_exhausted' }); } used.requests++; used.external++; used.methods.add('GET'); used.byUrl[url] = (used.byUrl[url] ?? 0) + 1; };
  const fo = mode === 'live' && !o.fetchImpl ? { observe, gate, ...(o.resolve ? { resolve: o.resolve } : {}), purpose: 'dryrun' } : { fetchImpl, resolve: o.resolve ?? PUB, purpose: 'dryrun' };
  const stages = Object.fromEntries(STAGES.map((s) => [s, { stage: s, status: 'skipped', ms: 0, in: null, out: null, errors: [], gaps: [], requests: 0, cacheHits: 0 }]));
  const timed = async (name, fn) => { const t0 = now(); try { await fn(stages[name]); } catch (e) { stages[name].status = 'failed'; stages[name].errors.push(String(e?.code ?? e?.message ?? e).slice(0, 60)); } stages[name].ms = now() - t0; };
  const srcs = (def.sources ?? []).filter((s) => !s.lookup && (!o.sources || o.sources.includes(s.id)));
  const all = []; const perSource = [];
  for (const s of srcs) {
    const before = used.requests; const r = await runSource(s, { fetchOpts: fo, retries: mode === 'live' && !o.fetchImpl ? 2 : 0 });
    perSource.push({ id: s.id, type: s.type, code: r.code, total: r.total, invalid: r.invalid, filtered: r.filtered, dups: r.dups, kept: r.records.length, requests: used.requests - before, fetchedAt: new Date(now()).toISOString(), ...(r.code === 'ok' ? { verifiedAt: new Date(now()).toISOString() } : {}), ...(r.transport ? { transport: r.transport } : {}), ...(mode !== 'live' && used.missingFixtures.has(String(s.url)) ? { fixtureMissing: true } : {}) });
    for (const rec of r.records) all.push({ ...rec, _src: s.id });
  }
  const sum = (k) => perSource.reduce((a, x) => a + (x[k] ?? 0), 0); const failedSrc = perSource.filter((x) => x.code !== 'ok');
  const recs = all.slice(0, lim.maxRecords);
  await timed('discovery', (st) => { st.in = srcs.length; const out = []; for (const s of srcs) { const b = bodies.get(s.url); if (!b) { st.gaps.push(`no_body:${s.id}`); continue; } const a = analyzeBody({ url: s.url, status: b.status, contentType: b.headers?.['content-type'] ?? '', body: b.body, now: now() }); out.push({ id: s.id, format: a.format, verdict: a.verdict, gaps: a.gaps }); for (const g of a.gaps) st.gaps.push(`mapping:${s.id}:${g}`); if (a.verdict === 'unsuitable' || a.verdict === 'unreachable') st.errors.push(`${s.id}:${a.verdict}`); } st.out = out; st.status = st.errors.length ? 'failed' : srcs.length ? 'ok' : 'skipped'; });
  await timed('parsing', (st) => { st.in = srcs.length; st.out = sum('total'); st.errors = failedSrc.map((x) => (x.transport ? `fetch:${x.id}:${x.transport.code}` : `${x.id}:${x.code}`)); st.status = srcs.length ? (failedSrc.length ? 'failed' : 'ok') : 'skipped'; if (!st.errors.length && srcs.length && st.out === 0) st.gaps.push('no_items'); });
  await timed('mapping', (st) => { st.in = sum('total'); st.out = sum('total') - sum('invalid'); st.status = srcs.length ? 'ok' : 'skipped'; if (sum('invalid')) st.gaps.push(`unmappable:${sum('invalid')}`); });
  await timed('filtering', (st) => { st.in = sum('total') - sum('invalid'); st.out = st.in - sum('filtered'); st.status = srcs.length ? 'ok' : 'skipped'; });
  await timed('normalization', (st) => { st.in = recs.length; st.out = recs.length; st.status = srcs.length ? 'ok' : 'skipped'; const nd = recs.filter((r) => !r.published_at && !r.updated_at).length, nu = recs.filter((r) => !r.canonical_url).length; if (nd) st.gaps.push(`no_date:${nd}`); if (nu) st.gaps.push(`no_url:${nu}`); st.out = { records: recs.length, noDate: nd, noUrl: nu }; });
  await timed('deduplication', (st) => { st.in = sum('total'); st.out = { removed: sum('dups'), kept: sum('kept') }; st.status = srcs.length ? 'ok' : 'skipped'; if (sum('dups')) st.gaps.push(`duplicates:${sum('dups')}`); });
  let en = { results: [], enriched: {}, metrics: { requests: 0, cacheHits: 0, byRule: {} }, errors: [] };
  const enr = def.enrichment; const hasEnr = Number(def.schemaVersion) === 2 && enr?.enabled !== false && (enr?.rules ?? []).length;
  if (hasEnr) {
    const rules = enr.rules.map((r) => ({ ...r, enabled: true })); const catalog = { key: cat.key ?? def.id ?? 'dryrun', visibility: cat.visibility ?? def.visibility ?? 'public', definition: { ...def, enrichment: { ...enr, enabled: true, rules } } };
    const own = (cid, sid) => { if (cid !== def.id) return null; const s = (def.sources ?? []).find((x) => x.id === sid); return s ? { source: s, catalogEnabled: true } : null; };
    try { en = await runEnrichment(catalog, recs, { ...fo, now, cacheStore: {}, findSource: own, lookupDone: () => ({}), sleep: async () => {}, fetchOpts: fo }); } catch (e) { en.errors.push(String(e?.message ?? e).slice(0, 80)); }
  }
  // Begründung jeder nicht ausgeführten Anreicherungsstufe: globale/individuelle Aktivierung, Quellbindung, fehlende Eingangsdaten (nie still „übersprungen“).
  const cfgRules = Number(def.schemaVersion) === 2 ? (enr?.rules ?? []) : []; const offRules = cfgRules.filter((r) => r.enabled === false).map((r) => r.id);
  const skipReason = (name, list) => {
    const kind = name === 'lookup' ? 'Lookup' : 'Anreicherung';
    if (Number(def.schemaVersion) !== 2 || !cfgRules.length) return name === 'lookup' ? 'keine Lookup-Regel konfiguriert' : 'keine Anreicherung konfiguriert';
    if (enr?.enabled === false) return `${kind} übersprungen: global ausgeschaltet (enrichment.enabled=false)`;
    if (!recs.length) return `${kind} übersprungen: keine Datensätze aus den Quellen (Eingangsdaten fehlen; Abruf/Parsing prüfen) – ${cfgRules.length} Regel(n) konfiguriert${offRules.length ? `, davon einzeln deaktiviert: ${offRules.join(', ')} (im Dry-Run trotzdem erprobt)` : ''}`;
    return `keine ${kind}sregel dieser Art konfiguriert oder keine passende Quellbindung (sourceIds) für die Datensätze`;
  };
  const byType = (lookup) => en.results.filter((r) => (r.type === 'legacy_lookup') === lookup);
  const summarize = (list) => { const o2 = { results: list.length, ok: 0, failed: 0, skipped: 0, other: 0, codes: {}, requests: 0, cacheHits: 0 }; for (const r of list) { o2[['ok', 'failed', 'skipped'].includes(r.status) ? r.status : 'other']++; o2.codes[r.code] = (o2.codes[r.code] ?? 0) + 1; o2.requests += r.requests ?? 0; o2.cacheHits += r.cacheHits ?? 0; } return o2; };
  for (const [name, list] of [['lookup', byType(true)], ['enrichment', byType(false)]]) {
    await timed(name, (st) => { st.in = recs.length; if (!hasEnr || !list.length) { st.status = 'skipped'; st.out = null; st.na = skipReason(name, list); return; } const s = summarize(list); st.out = s; st.requests = s.requests; st.cacheHits = s.cacheHits; st.status = s.failed ? 'failed' : 'ok'; for (const [c, n] of Object.entries(s.codes)) if (c !== 'ok') st.gaps.push(`${c}:${n}`); if (s.failed) st.errors.push(...Object.keys(s.codes).filter((c) => !['ok', 'condition_false', 'no_input'].includes(c))); });
  }
  // Deep Links (ADR-CATALOG-015): Kandidaten aus canonical_url, Belegen UND den extrahierten Referenzen der Anreicherung; erst gegen die Richtlinie filtern, dann begrenzen.
  // Nachweis nur durch tatsächlich abgerufene Dokumente: ohne Abruf bleibt die Stufe skipped/failed, nie ok.
  const lp = def.linkPolicy; const docsOut = []; const docFails = []; const factsOut = []; // ADR-CATALOG-031: Fakten aus den abgerufenen Dokumenten (Schemas = Catalog-Daten)
  const factTotals = { samples: [], fieldErrors: {}, rejectedSamples: [], schemas: (def.factSchemas ?? []).length, documents: 0, documentsWithSchema: 0, tables: 0, extracted: 0, rejectedRows: 0, conflicts: 0, duplicates: 0, byType: {}, matched: {}, issues: [], missingRequired: 0, expired: 0, sample: [] };
  await timed('deeplinks', async (st) => {
    st.in = recs.length;
    if (!lp?.enabled) { st.status = 'skipped'; st.na = 'Deep Links nicht aktiviert (linkPolicy.enabled=false)'; return; }
    if ((cat.visibility ?? def.visibility ?? 'public') !== 'public') { st.status = 'skipped'; st.na = 'Deep Links nur für öffentliche Catalogs'; return; }
    const totals = { candidates: 0, eligible: 0, requested: 0, ok: 0, failed: 0, bytes: 0, skipped: {}, byCode: {}, fromReferences: 0, policyHash: linkPolicyHash(lp) }; const docs = [];
    if (!(lp.hosts ?? []).length) { st.status = 'failed'; st.errors.push('deeplink_no_hosts'); st.out = totals; return; }
    let budget = Math.max(0, Math.min(lim.maxDocs, lim.maxRequests - used.requests)); let exhausted = false;
    for (const rec of recs) {
      const key = rec._src ? `${rec._src}|${rec.external_id}` : String(rec.external_id); const refs = (en.enriched?.[key]?.enrichment?.references ?? []).map((u) => (typeof u === 'string' ? u : u?.url)).filter(Boolean);
      const sel = selectLinks(lp, [rec.canonical_url, ...(rec.evidence ?? []), ...refs]); totals.candidates += sel.candidates; totals.eligible += sel.eligible.length;
      for (const [k, n] of Object.entries(sel.skipped)) totals.skipped[k] = (totals.skipped[k] ?? 0) + n;
      for (const url of sel.eligible) {
        if (docs.some((d) => d.url === url)) { totals.skipped.duplicate = (totals.skipped.duplicate ?? 0) + 1; continue; }
        if (budget <= 0) { exhausted = true; totals.skipped.budget = (totals.skipped.budget ?? 0) + 1; continue; }
        budget--; totals.requested++; const b0 = used.bytes; const t0 = now(); const fromRef = refs.some((u) => normalizeLink(u) === url);
        const r = await fetchReference(url, lp, { ...fo, purpose: 'deeplink' }); const bytes = used.bytes - b0;
        totals.bytes += bytes; if (fromRef) totals.fromReferences++;
        if (r.code === 'ok') { totals.ok++; const cd = classifyDetail(lp, url, r.doc.title, docCtx(r.doc)); docs.push({ url, code: 'ok', type: r.doc.type, bytes, ms: now() - t0, hash: r.doc.hash.slice(0, 12), sections: r.doc.sections.length, truncated: r.doc.truncation?.truncated ?? null, ...cd, ...(rec.canonical_url ? { parentUrl: rec.canonical_url } : {}), parent: !!rec.canonical_url, src: rec._src ?? null, ref: fromRef }); docsOut.push({ url, title: r.doc.title, type: r.doc.type, hash: r.doc.hash, sections: r.doc.sections.slice(0, 6).map((s) => ({ h: String(s.h ?? '').slice(0, 200), t: String(s.t ?? '').slice(0, 800) })), facts: (r.doc.facts ?? []).slice(0, 10), source: rec._src ?? '', truncation: r.doc.truncation, ...(({ cls: _c, ...rest }) => rest)(cd), ...(rec.canonical_url ? { parentUrl: rec.canonical_url } : {}), ...(r.doc.tables?.length ? { tables: r.doc.tables.slice(0, 5).map((t) => ({ ...t, rows: t.rows.slice(0, 5) })) } : {}), extraction: r.doc.extraction, adapterVersion: r.doc.adapterVersion, bytes: r.doc.bytes });
          if (factTotals.schemas) { factTotals.documents++; const fx = extractFacts(def, { url, source: rec._src ?? '', html: r.raw, pdf: r.rawPdf }); if (fx.schemas) { factTotals.documentsWithSchema++; for (const t of fx.matchedTypes) factTotals.matched[t] = (factTotals.matched[t] ?? 0) + 1; factTotals.tables += fx.tables; factTotals.extracted += fx.facts.length; factTotals.rejectedRows += fx.rejected.length; factTotals.conflicts += fx.conflicts.length; factTotals.duplicates += fx.duplicates; for (const x of fx.rejected) for (const f of x.fields ?? []) { const k = `${x.type}.${f.field}:${f.code}`; factTotals.fieldErrors[k] = (factTotals.fieldErrors[k] ?? 0) + 1; if (factTotals.rejectedSamples.length < 10) factTotals.rejectedSamples.push({ type: x.type, row: x.row, url, ...f }); } factTotals.missingRequired += fx.rejected.filter((x) => x.reason.some((y) => /missing/.test(y))).length; for (const [t, n] of Object.entries(fx.byType)) factTotals.byType[t] = (factTotals.byType[t] ?? 0) + n; factTotals.issues.push(...fx.issues);
            const today = new Date(now()).toISOString().slice(0, 10); for (const f of fx.facts) { const sch = def.factSchemas.find((x) => x.type === f.type); const u = sch?.validity?.untilField ? f.normalized[sch.validity.untilField] : null; if (u && u < today) factTotals.expired++; if (factsOut.length < 500) factsOut.push({ ...uploadShape(f), source: rec._src ?? '', url }); if (factTotals.sample.length < 5) factTotals.sample.push({ type: f.type, key: f.naturalKey }); if (factTotals.samples.filter((x) => x.type === f.type).length < 3) factTotals.samples.push({ type: f.type, schemaVersion: f.schemaVersion, naturalKey: f.naturalKey, values: f.normalized, provenance: f.provenance, source: rec._src ?? '', url }); } } } }
        else { totals.failed++; totals.byCode[r.code] = (totals.byCode[r.code] ?? 0) + 1; docs.push({ url, code: r.code, bytes, ms: now() - t0, src: rec._src ?? null, ref: fromRef }); docFails.push({ url, status: r.code, source: rec._src ?? '' }); }
      }
    }
    if (exhausted) st.gaps.push(`deeplink_budget:${totals.skipped.budget}`);
    for (const [c, n] of Object.entries(totals.byCode)) st.gaps.push(`deeplink_failed:${c}:${n}`);
    inheritClassification(docs, lp); inheritClassification(docsOut, lp); const classification = docs.filter((x) => x.code === 'ok').slice(0, 60).map((x) => classificationEvidence(lp, x));
    factTotals.issues = factTotals.issues.slice(0, 20); st.requests = totals.requested; st.cacheHits = 0; st.out = { ...totals, ...(factTotals.schemas ? { facts: factTotals } : {}), documents: docs.slice(0, 20).map((d) => ({ ...d, url: d.url.slice(0, 200) })), classification, cache: 'leer (Dry-Run)' };
    if (!totals.eligible) { st.status = 'failed'; st.errors.push('deeplink_no_eligible_links'); st.gaps.push(`deeplink_candidates:${totals.candidates}`, ...Object.entries(totals.skipped).map(([k, n]) => `deeplink_skipped:${k}:${n}`)); return; }
    st.status = totals.ok === 0 ? 'failed' : 'ok'; if (!totals.ok) st.errors.push('deeplink_no_document_fetched');
  });
  const keyed = recs.map((r) => ({ ...r, _key: r._src ? `${r._src}|${r.external_id}` : String(r.external_id) }));
  const sink = o.sink ?? memorySink();
  await timed('persistence', async (st) => { st.in = keyed.length; const r = await sink.store(keyed, en.enriched ?? {}, { results: en.results ?? [], configHash: cat.configHash, documents: docsOut, documentFailures: docFails, facts: factsOut }); st.out = { stored: r.stored, rejected: r.rejected.length, ...(r.rejected.length ? { rejectedItems: r.rejected.slice(0, 10).map((x) => ({ id: String(x.id ?? '-').slice(0, 60), src: x.src ?? null, rule: x.rule ?? null, code: String(x.code ?? '').slice(0, 40), reason: x.reason ?? null })) } : {}) }; st.errors.push(...r.rejected.slice(0, 5).map((x) => x.code)); st.status = sink.simulated ? 'simulated' : (r.rejected.length ? 'failed' : 'ok'); });
  { // Server-Replay der Dokumente (Speicherung, Indexierung, MCP-Abruf) an die Stufe hängen; ohne Replay bleibt es unbelegt (persisted/mcp = null)
    const dl = stages.deeplinks; const rd = sink.replay?.stages?.documents; const rf = sink.replay?.stages?.facts;
    if (dl.out?.facts) { dl.out.facts.replay = rf ? { status: rf.status, submitted: rf.submitted ?? 0, inserted: rf.inserted ?? 0, updated: rf.updated ?? 0, unchanged: rf.unchanged ?? 0, conflicts: rf.conflicts ?? 0, stored: rf.stored ?? 0, rejected: rf.rejected ?? {}, ...(rf.mcp ? { mcp: { status: rf.mcp.status, tool: rf.mcp.tool, total: rf.mcp.total ?? 0, returned: rf.mcp.returned ?? 0 } } : {}) } : null; if (!rf && factsOut.length) dl.gaps.push('facts_replay_unverified'); }
    if (dl.out && docsOut.length) { dl.out.replay = rd ? { status: rd.status, stored: rd.stored, sections: rd.sections, rejected: rd.rejected, mcp: rd.mcp } : null; if (!rd) dl.gaps.push('deeplink_replay_unverified'); else if (rd.status === 'failed') { dl.status = 'failed'; dl.errors.push('deeplink_replay_failed'); } }
  }
  const items = keyed.map((r) => { const e = en.enriched?.[r._key]?.enrichment ?? {}; const own = findIdentifiersDetailed([r.external_id, r.title, r.summary].join('\n'), ['cve', 'ghsa', 'adv']).ids; const merged = {}; for (const src of [own, e.identifiers ?? {}]) for (const [t, vs] of Object.entries(src)) merged[t] = [...new Set([...(merged[t] ?? []), ...(vs ?? [])])]; // Kennungen aus dem Datensatz selbst und aus der Anreicherung
  return { ...r, knowledge: { identifiers: Object.entries(merged).flatMap(([t, vs]) => vs.map((v) => ({ type: t, value: v }))), references: (e.references ?? []).map((u) => ({ url: typeof u === 'string' ? u : u.url })), enrichmentStatus: e.status } }; });
  await timed('knowledge', (st) => { st.in = keyed.length; st.out = { items: items.length, withIdentifiers: items.filter((i) => i.knowledge.identifiers.length).length, withReferences: items.filter((i) => i.knowledge.references.length).length }; const rk = sink.replay?.stages?.knowledge; if (rk) { st.out = rk; st.status = rk.status === 'ok' ? 'ok' : 'failed'; if (rk.status !== 'ok') st.errors.push('knowledge_replay_failed'); } else st.status = sink.simulated ? 'simulated' : 'ok'; });
  await timed('mcp', (st) => { st.in = items.length; const rm = sink.replay?.stages?.mcp; if (rm) { st.out = rm; st.status = rm.status === 'ok' ? 'ok' : rm.status === 'skipped' ? 'skipped' : 'failed'; if (st.status === 'failed') st.errors.push('mcp_replay_failed'); } else { st.out = null; st.status = 'simulated'; st.gaps.push('not_executed: serverseitig (KnowledgeItem/MCP) durch PHP-Tests belegt, hier nicht ausgeführt'); } });
  let ctxOut = null;
  await timed('llm_context', (st) => { st.in = items.length; const contextItems = Array.isArray(sink.replay?.items) ? sink.replay.items : items; const c = buildContext(contextItems, { format: 'compact' }); st.source = Array.isArray(sink.replay?.items) ? 'mcp_items' : 'local_items'; const text = c.text ?? c.context ?? ''; const ids = new Set(items.flatMap((i) => i.knowledge.identifiers.map((x) => x.value))); const missing = [...ids].filter((v) => !text.includes(v)); st.out = { chars: text.length, tokensEst: Math.ceil(text.length / 4), items: items.length, readBackItems: contextItems.length, itemsInContext: c.items?.length ?? null, omitted: c.omitted ?? c.stats?.omitted ?? null, identifierIndex: c.identifierIndex ?? null, identifiersInContext: ids.size - missing.length, identifiersMissing: missing.length }; if (missing.length) st.gaps.push(`identifiers_not_in_context:${missing.length}`); st.status = items.length ? 'ok' : 'skipped'; ctxOut = text.length; });
  const list = STAGES.map((s) => stages[s]);
  const gaps = list.flatMap((s) => s.gaps.map((g) => `${s.stage}:${g}`));
  const verdict = list.some((s) => s.status === 'failed') ? 'fail' : list.every((s) => ['skipped', 'simulated'].includes(s.status)) ? 'unknown' : 'pass';
  const clip = (v, n) => String(v ?? '').slice(0, n);
  const recordsOut = items.map((i) => ({ src: i._src ?? null, id: clip(i.external_id, 190), title: clip(i.title, 120), url: i.canonical_url || null, published: i.published_at ?? null, updated: i.updated_at ?? null, effective: i.effective_at ?? null, ids: i.knowledge.identifiers.map((x) => `${x.type}:${x.value}`).slice(0, 20), refs: i.knowledge.references.length, enrichment: i.knowledge.enrichmentStatus ?? null }));
  return { code: 'ok', mode, isolation: { writes: 0, methods: [...used.methods], cache: 'leer, verworfen', sink: sink.kind ?? 'custom' }, dataSource: { mode, externalRequests: used.external, fixtureHits: used.fixture, note: mode === 'live' ? 'echte GET-Abrufe (zählen gegen das Request-Budget)' : 'Fixture-Modus: kein Netzwerkzugriff; Fixture-Zugriffe zählen nicht als externe Requests' }, simulation: { simulatedStages: list.filter((s) => s.status === 'simulated').map((s) => s.stage), executedStages: list.filter((s) => ['ok', 'failed'].includes(s.status)).map((s) => s.stage), skippedStages: list.filter((s) => s.status === 'skipped').map((s) => s.stage) }, usage: { requests: used.requests, externalRequests: used.external, fixtureHits: used.fixture, durationMs: now() - tStart, requestLimit: lim.maxRequests, refused: used.refused, bytes: used.bytes, enrichmentRequests: en.metrics?.requests ?? 0, cacheHits: en.metrics?.cacheHits ?? 0, byUrl: used.byUrl }, sources: perSource, rules: en.metrics?.byRule ?? {}, recordsOut, stages: list, gaps, verdict, errors: en.errors ?? [], records: recs.length, note: 'persistence/knowledge/mcp sind ohne eigene Senke nur simuliert und zählen nicht als bestanden.' };
}

/** Wiederholt nur Stufen ab einer Stufe (Ergebnis früherer Stufen wird nicht neu berechnet) – für den Optimierungszyklus: gleiche Eingabe ⇒ gleiche Ausgabe, daher genügt ein erneuter Lauf mit geänderter Definition; diese Hilfe vergleicht zwei Läufe stufenweise. */
export function compareRuns(a, b) {
  const out = []; for (const s of STAGES) { const x = a.stages.find((t) => t.stage === s), y = b.stages.find((t) => t.stage === s); if (!x || !y) continue; if (x.status !== y.status || JSON.stringify(x.out) !== JSON.stringify(y.out) || x.gaps.join() !== y.gaps.join()) out.push({ stage: s, from: x.status, to: y.status, gapsBefore: x.gaps.length, gapsAfter: y.gaps.length }); }
  return { changedStages: out, verdict: { from: a.verdict, to: b.verdict }, gapsBefore: a.gaps.length, gapsAfter: b.gaps.length };
}
