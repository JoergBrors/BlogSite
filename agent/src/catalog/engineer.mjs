// Engineering-Workflow (ADR-CATALOG-030, AP7): persistenter, fortsetzbarer Optimierungszyklus.
// analyze → discover → probe → draft → validate → dryrun → score → diagnose → revise → compare → propose.
// Grenzen: Iterationen, Requests, Laufzeit. Fortschritt wird nach jedem Schritt über `persist` gesichert; ein Schritt mit unveränderter Eingabe wird beim Fortsetzen
// nicht wiederholt (nur betroffene Schritte laufen neu). Korrekturen sind regelbasiert (kein freies Raten). Aktiviert nie etwas; Ergebnis ist ein Vorschlag.
import { createHash } from 'node:crypto';
import { writeFileSync, readFileSync, renameSync, existsSync } from 'node:fs';
import { probeSource } from './probe.mjs';
import { runDryRun, compareRuns, fixtureFetch } from './dryrun.mjs';
import { evaluate } from './quality.mjs';
import { termsReport } from '../gateway/fetch-governor.mjs';

export const LIMITS = Object.freeze({ maxIterations: 10, maxRequests: 500, maxSeconds: 1800 });
/** Abbruchgründe (Lauf beendet, ohne das Ziel erreicht zu haben): maschinenlesbar, damit Berichte begründen, ob weitere Iterationen sinnvoll wären. */
export const STOP_REASONS = Object.freeze({ quality_reached: 'Qualitätsziel erreicht', no_applicable_fix: 'Keine weitere automatische Korrektur möglich; weitere Iterationen würden nichts ändern', max_iterations: 'Iterationsgrenze erreicht', no_usable_source: 'Keine brauchbare Quelle', invalid_draft: 'Entwurf ungültig', budget_exhausted: 'Budget erschöpft', cancelled_by_owner: 'Vom Besitzer abgebrochen', paused: 'Pausiert', internal_error: 'Interner Fehler im Schritt' });
const STOP_DEFAULT = { done: 'quality_reached', exhausted: 'budget_exhausted', cancelled: 'cancelled_by_owner', paused: 'paused', failed: 'internal_error' };
/** Je Quelle Urteil und Ursachenklassen nicht bestandener Prüfungen (Quellen werden einzeln bewertet: eine fehlerhafte blockiert die Bewertung der anderen nicht). */
const sourceSummary = (st) => (st.last?.quality?.sources ?? []).map((s) => ({ id: s.id, verdict: s.verdict, causes: [...new Set(s.checks.filter((c) => c.verdict !== 'pass' && c.cause).map((c) => c.cause))] }));
const causeSummary = (q) => { const n = {}; for (const c of [...q.sources.flatMap((s) => s.checks), ...q.rules.flatMap((r) => r.checks), ...q.component.checks]) if (c.cause && c.verdict !== 'pass' && c.verdict !== 'not_applicable') n[c.cause] = (n[c.cause] ?? 0) + 1; return Object.entries(n).map(([k, v]) => `${k}×${v}`).join(', '); };

export const STEPS = ['analyze', 'discover', 'probe', 'draft', 'validate', 'dryrun', 'score', 'diagnose', 'revise', 'compare', 'propose'];
const sha = (v) => createHash('sha256').update(JSON.stringify(v)).digest('hex').slice(0, 16);
const slug = (s) => String(s).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40).replace(/-+$/, '') || 'quelle';
/** Quellen-ID, die der Workflow aus einer URL ableitet (für Alternativen/Filter je Quelle). */
export const sourceId = (url) => { const x = new URL(url); return slug(x.hostname + x.pathname); };

/** Dateibasierter Zustand (Agent-lokal, ohne Zugangsdaten; atomar über Umbenennen). */
export function fileState(path) {
  return { load: () => (existsSync(path) ? JSON.parse(readFileSync(path, 'utf8')) : null), save: (st) => { const tmp = path + '.tmp'; writeFileSync(tmp, JSON.stringify(st)); renameSync(tmp, path); } };
}

/** Leichte Entwurfsprüfung am Agent; maßgeblich bleibt die serverseitige Validierung (CatalogSchema) beim Speichern. */
export function lightValidate(def) {
  const errs = []; if (!/^[a-z0-9][a-z0-9.-]{2,59}$/.test(def.id ?? '')) errs.push('id');
  if (!(def.sources ?? []).length) errs.push('keine Quelle');
  for (const s of def.sources ?? []) { if (!['rss', 'atom', 'json', 'csv'].includes(s.type)) errs.push(`${s.id}: Typ ${s.type} nicht unterstützt`); if (!/^https:\/\//.test(s.url ?? '')) errs.push(`${s.id}: https`); if (s.type === 'json' && s.rules?.items === undefined && s.rules?.itemsRequired) errs.push(`${s.id}: items`); }
  return errs;
}

/**
 * @param {{goal:string, catalogId:string, urls:string[], alternatives?:Record<string,string[]>, seed?:object, enrichmentRules?:object[], fixtures?:object, fetchImpl?:Function, resolve?:Function, mode?:'fixture'|'live', allowLive?:boolean,
 *   budget?:object, profile?:object, state?:object|null, persist?:(st:object)=>void, shouldStop?:(st:object)=>('pause'|'cancel'|null), validate?:(def:object)=>string[], now?:()=>number, quality?:object}} o
 */
/** Revision der Auswertungslogik: erhöhen, wenn sich Ergebnisse gleicher Eingaben ändern können (entwertet Zwischenspeicher alter Stände). */
export const ENGINE_REV = '2027-01-01-transport-1';
export async function runEngineering(o) {
  const now = o.now ?? Date.now; const b = Object.fromEntries(Object.entries(LIMITS).map(([k, v]) => [k, Math.max(1, Math.min(v, Number(o.budget?.[k] ?? v)))]));
  const st = o.state ?? { goal: o.goal, status: 'running', iteration: o.used0?.iterations ?? 0, used: { requests: o.used0?.requests ?? 0, fixtureHits: o.used0?.fixtureHits ?? 0, cacheHits: o.used0?.cacheHits ?? 0, seconds: o.used0?.seconds ?? 0, wallMs: o.used0?.wallMs ?? (o.used0?.seconds ?? 0) * 1000, iterations: o.used0?.iterations ?? 0 }, cache: {}, probes: {}, draft: null, base: o.seed ?? null, history: [], steps: [], fixes: [], urls: {}, finding: null, recommendation: null, startedAt: now() };
  const t0 = now(); st.used.fixtureHits ??= 0; st.used.cacheHits ??= 0; const priorMs = st.used.wallMs ?? (st.used.seconds ?? 0) * 1000; st.status = 'running'; // requests = nur externe Abrufe (Budget); Fixture-Zugriffe und Cache-Treffer getrennt; Laufzeit aus der Uhr, nicht geschätzt
  const persist = () => { st.used.wallMs = priorMs + Math.max(0, now() - t0); st.used.seconds = Math.round(st.used.wallMs / 1000); st.used.cycles = st.history.length; try { o.persist?.(st); } catch { /* Sicherung darf den Lauf nie beenden */ } };
  const fx = o.mode === 'live' ? { fetchImpl: o.fetchImpl, resolve: o.resolve } : { fetchImpl: fixtureFetch(o.fixtures), resolve: async () => [{ address: '93.184.216.34', family: 4 }] };
  const validate = o.validate ?? lightValidate;
  const end = (status, finding, recommendation, reason) => { st.stop = { reason: reason ?? STOP_DEFAULT[status] ?? status, iteration: st.iteration, maxIterations: b.maxIterations }; st.status = status; st.finding = finding ?? st.finding; st.recommendation = recommendation ?? st.recommendation; persist(); return result(); };
  const result = () => ({ status: st.status, iteration: st.iteration, used: st.used, budget: b, draft: st.draft, probes: st.probes, terms: termsReport(st.draft), lastDry: st.last?.dry ?? null, mode: o.mode ?? 'fixture', quality: st.last?.quality ?? null, verdict: st.last?.quality?.verdict ?? null, history: st.history, fixes: st.fixes, steps: st.steps.length, stepLog: st.steps.slice(-200), stopReason: st.stop ?? null, sourceSummary: sourceSummary(st), finding: st.finding, recommendation: st.recommendation, compare: st.compare ?? null, activation: 'nur durch einen Administrator (Vorschlag, keine Aktivierung)' });
  /** Schritt mit Zwischenspeicher: gleiche Eingabe ⇒ keine Wiederholung (Fortsetzen, gezieltes Wiederholen). */
  const step = async (name, input, fn) => {
    // Live-Schritte hängen von Netzdaten ab: ihr Zwischenspeicher gilt nur innerhalb derselben Ausführung (executionId). Sonst würde ein alter, fehlgeschlagener Abruf (z. B. vor einem Transport-Fix) bei jedem Lauf als „cached“ wiederverwendet (Root Cause P0 Retest). ENGINE_REV trennt außerdem Ergebnisse alter Programmstände.
    const key = `${name}:${sha([input, ENGINE_REV, o.mode === 'live' ? (o.executionId ?? 'none') : ''])}`; if (key in st.cache) { st.steps.push({ step: name, iteration: st.iteration, state: 'cached' }); return st.cache[key]; }
    const r0 = st.used.requests; const t = now(); let out; try { out = await fn(); } catch (e) { st.steps.push({ step: name, iteration: st.iteration, state: 'failed', ms: now() - t, error: String(e?.code ?? e?.message ?? 'error').toLowerCase().replace(/[^a-z0-9_:.-]/g, '_').slice(0, 40) }); persist(); throw e; } st.cache[key] = out; st.steps.push({ step: name, iteration: st.iteration, state: 'ok', ms: now() - t, requests: st.used.requests - r0 }); persist(); return out;
  };
  const guard = () => {
    const s = o.shouldStop?.(st); if (s === 'cancel') return end('cancelled', 'Vom Besitzer abgebrochen.');
    if (s === 'pause') return end('paused', 'Pausiert; mit gespeichertem Zustand fortsetzbar.');
    if (st.used.requests > b.maxRequests) return end('exhausted', `budget_exhausted: maxRequests ${b.maxRequests} überschritten.`, 'Quellen prüfen oder das Request-Budget bewusst erhöhen.');
    if (st.used.seconds > b.maxSeconds) return end('exhausted', `budget_exhausted: maxSeconds ${b.maxSeconds} überschritten.`, 'Laufzeitbudget bewusst erhöhen oder Auftrag eingrenzen.');
    return null;
  };
  // analyze: Auftrag und vorhandene Konfiguration (Wiederverwendung vor Neubau)
  await step('analyze', { goal: o.goal, seed: sha(o.seed ?? null), urls: o.urls }, async () => ({ reuse: !!o.seed, urls: o.urls.length }));
  for (const u of o.urls) st.urls[sourceId(u)] ??= u;
  try {
  while (true) {
    const stop = guard(); if (stop) return stop;
    if (st.iteration >= b.maxIterations) return end('failed', `Qualitätsziel nach ${b.maxIterations} Iterationen nicht erreicht (${st.last?.quality?.blocking?.join(', ') || st.last?.quality?.verdict}).`, 'Quellen und Mapping manuell prüfen; offene Befunde im Bericht beachten.', 'max_iterations');
    // discover/probe: je URL, nur geänderte URLs werden neu geprüft
    const ids = Object.keys(st.urls);
    for (const id of ids) {
      const url = st.urls[id];
      const pr = await step('probe', { url }, async () => { const r = await probeSource(url, { ...fx }); if (o.mode === 'live') st.used.requests += 1; else st.used.fixtureHits += 1; return { code: r.code, verdict: r.verdict, runtimeType: r.runtimeType ?? null, itemsPath: r.itemsPath ?? null, mapping: r.mapping ?? null, fields: (r.fields ?? []).slice(0, 60), items: r.items ?? null, findings: (r.findings ?? []).map((f) => f.id) }; });
      st.probes[id] = pr;
    }
    const gate = guard(); if (gate) return gate;
    // draft: aus Probes (oder Seed) – Quellen starten deaktiviert
    st.draft = await step('draft', { base: sha(st.base), probes: st.probes, fixes: st.fixes, rules: sha(o.enrichmentRules ?? []) }, async () => {
      const def = structuredClone(st.base ?? { schemaVersion: 2, id: o.catalogId, name: o.goal.slice(0, 60), visibility: 'public', sources: [] });
      for (const f of st.fixes) if (f.action === 'set_mapping') { const x = def.sources.find((q) => q.id === f.source); if (x) x.rules = { ...(x.rules ?? {}), map: f.map }; } // auch vorhandene (Seed-)Quellen
      for (const f of st.fixes) if (f.action === 'remove_filter') { const x = def.sources.find((q) => q.id === f.source); if (x?.rules) delete x.rules.filter; }
      for (const [id, p] of Object.entries(st.probes)) {
        if (!p.runtimeType || !['usable', 'usable_with_gaps'].includes(p.verdict)) continue;
        if (def.sources.some((s) => s.url === st.urls[id])) continue;
        const rules = {}; if (p.runtimeType === 'json') { if (p.itemsPath) rules.items = p.itemsPath; } if (p.runtimeType === 'csv') rules.delimiter = 'auto';
        const fixMap = st.fixes.find((f) => f.source === id && f.action === 'set_mapping'); if (p.runtimeType !== 'rss' && p.runtimeType !== 'atom') rules.map = fixMap?.map ?? p.mapping ?? {};
        if (st.fixes.some((f) => f.source === id && f.action === 'remove_filter') === false && o.filters?.[id]) rules.filter = o.filters[id];
        def.sources.push({ id, name: id, type: p.runtimeType, url: st.urls[id], enabled: false, trust: 'unknown', rules, ...(o.freshness?.[id] ? { freshness: o.freshness[id] } : {}) });
      }
      if (o.enrichmentRules?.length && def.schemaVersion === 2) def.enrichment = { ...(def.enrichment ?? {}), enabled: true, execution: def.enrichment?.execution ?? { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: def.enrichment?.cache ?? { enabled: true, scope: 'public-global', negativeCacheHours: 6, respectHttpCacheHeaders: true }, rules: o.enrichmentRules.filter((r) => !st.fixes.some((f) => f.action === 'disable_rule' && f.rule === r.id)) };
      return def;
    });
    if (!st.draft.sources.length) { // keine Quelle brauchbar: Alternativen versuchen, sonst enden
      const dead = Object.entries(st.probes).filter(([, p]) => !p.runtimeType || !['usable', 'usable_with_gaps'].includes(p.verdict));
      const alts = dead.map(([sid]) => ({ sid, url: (o.alternatives?.[sid] ?? []).find((u) => !Object.values(st.urls).includes(u)) })).filter((x) => x.url);
      if (!alts.length) return end('failed', `Keine brauchbare Quelle: ${dead.map(([sid, p]) => `${sid} (${p.code}/${p.verdict})`).join('; ') || 'keine URL'}; keine Alternative.`, 'Andere öffentliche Quelle angeben (nur rss, atom, json, csv sind laufzeitfähig); Zugriffsschutz wird nie umgangen.', 'no_usable_source');
      for (const x of alts) { const f = { action: 'alternate_source', source: x.sid, url: x.url }; st.fixes.push(f); st.urls[x.sid] = x.url; delete st.probes[x.sid]; }
      st.history.push({ iteration: st.iteration, verdict: 'fail', blocking: ['no_usable_source'], unknown: 0, failed: dead.length }); st.iteration++; st.used.iterations++; persist(); continue;
    }
    const errs = validate(st.draft); if (errs.length) return end('failed', `Entwurf ungültig: ${errs.slice(0, 3).join('; ')}`, 'Quelle/Typ prüfen: nur rss, atom, json, csv sind laufzeitfähig.', 'invalid_draft');
    // dryrun + score
    const dry = await step('dryrun', { def: sha(st.draft), fx: o.mode === 'live' ? 'live' : sha(Object.keys(o.fixtures ?? {})), sink: !!o.makeSink }, async () => { const d = await runDryRun({ key: o.catalogId, visibility: 'public', definition: st.draft }, { mode: o.mode ?? 'fixture', allowLive: o.allowLive, fixtures: o.fixtures, fetchImpl: o.fetchImpl, resolve: o.resolve, limits: { maxRequests: o.mode === 'live' ? Math.max(1, b.maxRequests - st.used.requests) : (o.fixtureLimit ?? 500) }, ...(o.makeSink ? { sink: o.makeSink(st.draft) } : {}) }); st.used.requests += d.usage?.externalRequests ?? 0; st.used.fixtureHits += d.usage?.fixtureHits ?? 0; st.used.cacheHits += d.usage?.cacheHits ?? 0; return d; });
    const q = await step('score', { dry: sha(dry), p: sha(o.quality ?? null) }, async () => evaluate(dry, st.draft, o.quality, { now: now() }));
    const prev = st.last; st.last = { dry, quality: q }; st.history.push({ iteration: st.iteration, verdict: q.verdict, blocking: q.blocking, unknown: q.unknown.length, failed: q.summary.failed });
    if (prev) st.compare = { ...compareRuns(prev.dry, dry), verdictFrom: prev.quality.verdict, verdictTo: q.verdict };
    persist();
    if (q.verdict === 'pass' || (['unknown', 'warn'].includes(q.verdict) && !q.blocking.length && q.summary.failed === 0)) { await step('propose', { def: sha(st.draft), v: q.verdict }, async () => true); return end('done', q.verdict === 'pass' ? 'Qualitätsziele erreicht.' : q.verdict === 'warn' ? 'Keine Fehler; nichtkritische Qualitätswarnungen (z. B. Aktualität) stehen im Bericht und brauchen eine ausdrückliche Administratorentscheidung.' : 'Keine Fehler; einzelne Prüfungen sind nicht prüfbar (unknown) und stehen im Bericht.', 'Vorschlag einreichen und im Cockpit prüfen.'); }
    // diagnose + revise (regelbasiert, gezielt)
    const fixes = await step('diagnose', { q: sha(q.blocking.concat(q.sources.map((s) => s.checks.filter((c) => c.verdict === 'fail').map((c) => `${s.id}:${c.id}`)).flat(), q.rules.filter((r) => r.verdict === 'fail').map((r) => r.id))) }, async () => {
      const out = []; const failed = (sid, id) => q.sources.find((s) => s.id === sid)?.checks.find((c) => c.id === id)?.verdict === 'fail';
      for (const s of q.sources) {
        if (failed(s.id, 'reachable')) { const alt = (o.alternatives?.[s.id] ?? []).find((u) => !Object.values(st.urls).includes(u)); out.push(alt ? { action: 'alternate_source', source: s.id, url: alt } : { action: 'unfixable', source: s.id, why: 'Quelle nicht erreichbar, keine Alternative' }); continue; }
        if (failed(s.id, 'mapping_complete') || failed(s.id, 'records')) {
          const p = st.probes[s.id]; const ds = dry.sources.find((x) => x.id === s.id); const has = (act) => st.fixes.some((f) => f.source === s.id && f.action === act);
          const filteredAll = ds && ds.kept === 0 && ds.filtered > 0 && !has('remove_filter');
          if (filteredAll) out.push({ action: 'remove_filter', source: s.id });
          else if (p?.mapping && Object.keys(p.mapping).length && !has('set_mapping')) out.push({ action: 'set_mapping', source: s.id, map: p.mapping });
        }
        for (const cid of ['date_coverage', 'url_coverage', 'freshness_days', 'duplicate_rate']) {
          const c = q.sources.find((x) => x.id === s.id)?.checks.find((x) => x.id === cid); if (c?.verdict !== 'fail') continue;
          const p = st.probes[s.id]; const sd = st.draft.sources.find((x) => x.id === s.id);
          if (c.cause === 'config_mapping_missing' && c.field && p?.mapping?.[c.field] && !st.fixes.some((f) => f.source === s.id && f.action === 'set_mapping' && f.map?.[c.field])) out.push({ action: 'set_mapping', source: s.id, map: { ...(sd?.rules?.map ?? {}), [c.field]: p.mapping[c.field] } }); // bestehendes Mapping erweitern, nie ersetzen
          else out.push({ action: 'unfixable', source: s.id, cause: c.cause ?? 'source_data', why: c.cause === 'config_mapping_missing' ? `${cid}: Mapping ohne ${c.field}, kein Kandidat in der Quelle (Konfiguration, kein Datenqualitätsfehler)` : `${cid}: Datenqualität der Quelle (kein Konfigurationsfehler)` });
        }
      }
      const chain = q.component.checks.find((c) => c.id === 'chain_without_failed_stage'); if (chain?.verdict === 'fail') out.push({ action: 'unfixable', source: '-', cause: 'runtime', why: chain.why ?? 'Laufzeit: Stufe fehlgeschlagen' }); // Laufzeit-/Server-Replay-Befund: nicht per Konfiguration behebbar
      for (const r of q.rules) if (r.verdict === 'fail' && !st.fixes.some((f) => f.action === 'disable_rule' && f.rule === r.id)) out.push({ action: 'disable_rule', rule: r.id, why: 'Fehlerquote über Schwelle' });
      return out;
    });
    const todo = fixes.filter((f) => f.action !== 'unfixable' && !st.fixes.some((x) => JSON.stringify(x) === JSON.stringify(f)));
    if (!todo.length) { const why = fixes.filter((f) => f.action === 'unfixable').map((f) => (f.source === '-' ? f.why : `${f.source}: ${f.why}`)).join('; '); const causes = causeSummary(q); return end('failed', `Qualitätsziel nicht erreichbar: ${q.blocking.join(', ') || 'Befunde offen'}${why ? ` (${why})` : ''}. Abbruch nach Iteration ${st.iteration + 1}/${b.maxIterations}: keine automatische Korrektur offen${causes ? `; Ursachen ${causes}` : ''}.`, 'Laufzeitbefund beheben bzw. Mapping/Quelle anpassen; Details im Bericht.', 'no_applicable_fix'); }
    for (const f of todo) { st.fixes.push(f); if (f.action === 'alternate_source') { st.urls[f.source] = f.url; delete st.probes[f.source]; } if (f.action === 'disable_rule' || f.action === 'set_mapping' || f.action === 'remove_filter') { /* wirkt im nächsten draft-Schritt */ } }
    st.iteration++; st.used.iterations++; st.steps.push({ step: 'revise', iteration: st.iteration, state: 'ok', fixes: todo.length }); persist();
  }
  } catch (e) { // unerwarteter Fehler: Schritte und Teilergebnisse bleiben erhalten und werden gemeldet
    const code = String(e?.code ?? e?.message ?? 'error').toLowerCase().replace(/[^a-z0-9_:.-]/g, '_').slice(0, 40);
    return end('failed', `Interner Fehler (${code}) nach ${st.steps.length} Schritten; bisherige Teilergebnisse sind gesichert.`, 'Lauf wiederholen; bleibt der Fehler, Laufprotokoll prüfen.', 'internal_error');
  }
}
