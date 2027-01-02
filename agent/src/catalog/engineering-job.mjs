// Engineering-Auftrag am Agent (ADR-CATALOG-030, AP11): übernimmt einen zugewiesenen Auftrag per Lease, führt den Optimierungszyklus aus
// (runEngineering), meldet Fortschritt als Heartbeat und lädt Entwurf und Berichte hash-gebunden und idempotent hoch. Veröffentlicht/aktiviert nie.
// Nutzt die bestehende Agent-Authentifizierung (api = PushClient.api, mTLS/Token wie alle Pushes). Wiederaufnahme: lokaler Zustand je Lauf.
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { runEngineering, fileState, ENGINE_REV } from './engineer.mjs';
import { TRANSPORT_REV } from '../gateway/transport.mjs';
import { toFindings, findingStats } from './quality.mjs';

const EP = '/api/connect/agent/engineering';
/** Build-Angaben für Berichte: Commit nur aus Umgebung/build-info.json (sonst unbekannt, nie geraten). */
const BUILD = (() => { let commit = process.env.AGENT_BUILD_COMMIT ?? null; if (!commit) { try { commit = JSON.parse(readFileSync(new URL('../../build-info.json', import.meta.url), 'utf8')).commit ?? null; } catch { /* nicht vorhanden */ } } return { commit: commit ? String(commit).slice(0, 40) : null, engineRev: ENGINE_REV, transportRev: TRANSPORT_REV }; })();
const sha = (v) => createHash('sha256').update(JSON.stringify(v)).digest('hex');
const SAFE = /^[0-9A-HJKMNP-TV-Z]{26}$/;

/** Zusammenfassung der Stufen eines Dry-Runs; simulierte Stufen werden als solche gemeldet (zählen nicht als bestanden). */
export function dryMetrics(dry) {
  const stages = (dry.stages ?? []).map((s) => ({ stage: s.stage, status: s.status }));
  const dl = (dry.stages ?? []).find((s) => s.stage === 'deeplinks')?.out ?? null; // strukturierte Evidence: vollständig, paginierbar über engineering_evidence (nie als Text gekürzt)
  const evidence = dl ? { classification: (dl.classification ?? []).slice(0, 60), factSamples: (dl.facts?.samples ?? []).slice(0, 30) } : undefined;
  return { ...(evidence ? { evidence } : {}), mode: dry.mode, verdict: dry.verdict, stages, simulatedStages: stages.filter((s) => s.status === 'simulated').map((s) => s.stage), dataSource: dry.dataSource ?? null, simulation: dry.simulation ?? null, usage: dry.usage ?? null, isolation: dry.isolation ?? null };
}

/**
 * Senke des Dry-Runs, die Datensätze und Anreicherungsergebnisse durch den echten Server-Code laufen lässt (isolierter Replay, Rollback; AP12).
 * Ist der Server nicht erreichbar oder der Catalog privat, bleibt die Senke `simulated` (Stufen zählen dann nicht als bestanden).
 */
export function remoteSink({ call, token, draft }) {
  const sink = { kind: 'server-replay', simulated: false, replay: null,
    async store(records, _enriched, extra = {}) {
      const fail = (code) => { sink.simulated = true; sink.replay = null; sink.reason = code; return { stored: 0, rejected: [] }; };
      const d = await call({ op: 'draft', token, target: draft.id, config: draft }); if (!d.ok) return fail('draft_upload_failed');
      const items = (extra.results ?? []).map((x) => ({ key: sha([x.source, x.externalId, x.ruleId]).slice(0, 32), source: x.source, external_id: x.externalId, rule: x.ruleId, status: x.status, code: x.code, schema: 2, data: x.data, identifiers: x.identifiers, references: x.references, provenance: x.provenance }));
      const r = await call({ op: 'replay', token, version: d.body.version, records, enrichment: items, documents: (extra.documents ?? []).slice(0, 20), documentFailures: (extra.documentFailures ?? []).slice(0, 40), facts: (extra.facts ?? []).slice(0, 500) }); if (!r.ok) return fail('replay_unreachable');
      if (r.body.status === 'blocked') return fail(r.body.code ?? 'blocked');
      sink.replay = r.body; const p = r.body.stages?.persistence ?? {}; const n = p.records ?? {};
      const byKey = new Map(items.map((i) => [i.key, i])); const safe = (v) => String(v ?? '').replace(/[^\x20-\x7E]/g, '?').slice(0, 60);
      const itemized = (p.enrichment?.rejectedItems ?? []).map((x) => { const it = byKey.get(x.k); return { id: safe(it?.external_id ?? '-'), src: it ? safe(it.source) : null, rule: it ? safe(it.rule) : null, code: 'enrichment_rejected', reason: /^[a-z0-9_:.-]{1,40}$/.test(String(x.r)) ? String(x.r) : 'unknown' }; });
      const firstReason = Object.keys(p.enrichment?.reasons ?? {})[0] ?? null; // ältere Server liefern nur Zähler je Grund
      const bad = (p.errors ?? []).map((e) => ({ id: '-', code: String(e).slice(0, 40) })).concat(itemized, Array.from({ length: Math.max(0, (p.enrichment?.rejected ?? 0) - itemized.length) }, () => ({ id: '-', src: null, rule: null, code: 'enrichment_rejected', reason: firstReason })));
      if (r.body.status === 'error') bad.push({ id: '-', code: String(r.body.code ?? 'replay_error').slice(0, 40) });
      const stored = (n.new ?? 0) + (n.changed ?? 0) + (n.same ?? 0);
      if (stored !== records.length || (n.dropped ?? 0) > 0) bad.push({ id: '-', code: 'incomplete_record_replay' });
      if ((p.enrichment?.stored ?? 0) + (p.enrichment?.rejected ?? 0) !== items.length) bad.push({ id: '-', code: 'incomplete_enrichment_replay' });
      if (!Array.isArray(r.body.items) || r.body.items.length !== records.length) bad.push({ id: '-', code: 'incomplete_knowledge_replay' });
      return { stored, rejected: bad };
    } };
  return sink;
}

/**
 * @param {{api:Function, runId:string, version?:string, dataDir?:string, fetchImpl?:Function, resolve?:Function, log?:Function, now?:()=>number, heartbeatMs?:number, validate?:Function}} o
 * @returns {Promise<{status:string, state?:string}>}
 */
export async function runEngineeringJob(o) {
  const log = o.log ?? (() => {}); const now = o.now ?? Date.now;
  if (!SAFE.test(o.runId ?? '')) return { status: 'invalid' };
  const call = async (body) => { let r; try { r = await o.api(EP, { runId: o.runId, ...body }); } catch { return { ok: false, status: 0 }; } return { ok: r.status === 200, status: r.status, body: r.body }; };
  const c = await call({ op: 'claim', agent_version: o.version ?? '' });
  if (!c.ok) return { status: c.status === 0 ? 'unreachable' : 'rejected' };
  if (c.body.status !== 'claimed') return { status: c.body.status }; // held (läuft anderswo), closed, cancelled
  const { token, input, budget, used } = c.body; const inp = input ?? {};
  let stop = null; let hbChain = Promise.resolve(); let lastHb = 0;
  const usedOf = (st) => ({ requests: st.used.requests, seconds: st.used.seconds, iterations: st.used.iterations, fixtureHits: st.used.fixtureHits ?? 0, cacheHits: st.used.cacheHits ?? 0, wallMs: st.used.wallMs ?? 0, cycles: st.used.cycles ?? 0 }); // requests = externe Abrufe; cycles = Prüfdurchläufe; iterations = Nachbesserungsrunden
  const stepsOf = (st) => (st.steps ?? []).slice(-200).map((s) => ({ step: s.step, iteration: s.iteration ?? 0, state: s.state ?? 'ok', ms: s.ms ?? 0, requests: s.requests ?? 0, ...(s.error ? { error: s.error } : {}) }));
  const hb = (st) => { hbChain = hbChain.then(async () => { const r = await call({ op: 'heartbeat', token, used: usedOf(st), steps: stepsOf(st), progress: { iteration: st.iteration, steps: st.steps.length, status: st.status, fixes: st.fixes.length, verdict: st.last?.quality?.verdict ?? null } }); if (r.ok && r.body.stop) stop = r.body.stop; else if (!r.ok && r.status !== 0) stop = 'lease_lost'; }); return hbChain; };
  const state = o.dataDir ? fileState(join(o.dataDir, `eng-${o.runId}-${sha(inp).slice(0, 8)}.json`)) : null;
  const prior = state?.load() ?? null;
  const executionId = randomBytes(8).toString('hex'); const startedAt = new Date(now()).toISOString();
  const r = await runEngineering({
    executionId, freshness: inp.freshness,
    goal: c.body.goal, catalogId: inp.catalogId, urls: inp.urls ?? [], alternatives: inp.alternatives, enrichmentRules: inp.enrichmentRules, fixtures: inp.fixtures,
    makeSink: (draft) => remoteSink({ call, token, draft }), mode: inp.mode === 'live' && inp.allowLive === true ? 'live' : 'fixture', allowLive: inp.allowLive === true, fetchImpl: o.fetchImpl, resolve: o.resolve, validate: o.validate,
    seed: c.body.seed ?? undefined, used0: used ?? {}, budget: { maxIterations: budget.maxIterations, maxRequests: budget.maxRequests, maxSeconds: budget.maxSeconds }, state: prior, now,
    persist: (st) => { state?.save(st); if (now() - lastHb >= (o.heartbeatMs ?? 15000)) { lastHb = now(); hb(st); } },
    shouldStop: () => (stop === 'cancel' || stop === 'lease_lost' ? 'cancel' : stop === 'pause' ? 'pause' : null),
  });
  await hbChain;
  if (stop === 'lease_lost') return { status: 'lease_lost' }; // ein anderer Prozess hat übernommen; nichts mehr hochladen
  const reportFailed = [];
  // Jede Ausführung hat eine eigene executionId: Berichte derselben Entwurfsversion werden nicht mehr mit dem Bericht einer früheren Ausführung zusammengelegt (alte Zeitstempel/Hashes galten sonst als aktuell).
  if (r.draft && inp.catalogId) {
    const d = await call({ op: 'draft', token, target: inp.catalogId, config: r.draft });
    if (d.ok) {
      const base = { version: d.body.version, configHash: d.body.configHash };
      const q = r.quality; const dry = r.lastDry ?? null;
      const idem = (k) => sha([o.runId, d.body.configHash, k, executionId]).slice(0, 40);
      const up = async (b) => { let x = await call(b); if (!x.ok) x = await call(b); if (!x.ok) reportFailed.push(b.kind); return x.ok; }; // Upload prüfen, einmal wiederholen, Fehlschlag protokollieren
      if (dry) await up({ op: 'report', token, ...base, kind: 'dryrun', metrics: { executionId, startedAt, finishedAt: new Date(now()).toISOString(), runtimeVersion: o.version ?? null, build: BUILD, ...dryMetrics(dry), probes: Object.fromEntries(Object.entries(r.probes ?? {}).slice(0, 20).map(([k, p]) => [k, { code: p.code, verdict: p.verdict, runtimeType: p.runtimeType ?? null, itemsPath: p.itemsPath ?? null }])), terms: r.terms ?? [] }, findings: (dry.stages ?? []).map((s) => ({ id: `stage:${s.stage}`, scope: 'stage', verdict: s.status === 'failed' ? 'fail' : s.status === 'ok' ? 'pass' : s.na ? 'not_applicable' : 'unknown', detail: s.na ?? (s.status === 'simulated' ? 'simuliert: nicht nachgewiesen' : s.status === 'skipped' ? 'nicht ausgeführt' : undefined), value: s.status, ...(s.errors?.length ? { evidence: s.errors.slice(0, 3).map((e) => ({ error: e })) } : {}) })), simulated: (dry.stages ?? []).some((s) => s.status === 'simulated'), idempotencyKey: idem('dryrun') });
      if (q) await up({ op: 'report', token, ...base, kind: 'quality', metrics: { executionId, startedAt, finishedAt: new Date(now()).toISOString(), verdict: q.verdict, summary: q.summary, blocking: q.blocking, unknown: q.unknown?.length ?? 0, unknownIds: (q.unknown ?? []).slice(0, 100), profile: q.profile, thresholds: q.thresholds, cost: q.cost, ...findingStats(q), runtimeVersion: o.version ?? null, build: BUILD, appliedFreshness: (q.sources ?? []).map((s) => s.appliedFreshness).filter(Boolean).slice(0, 20), stopReason: r.stopReason ?? null, iterations: r.iteration ?? 0, sourceSummary: (r.sourceSummary ?? []).slice(0, 20) }, findings: toFindings(q), simulated: !dry || (dry.stages ?? []).some((s) => s.status === 'simulated'), idempotencyKey: idem('quality') });
    } else { reportFailed.push('draft'); }
  }
  const finalState = ['done', 'failed', 'exhausted', 'paused', 'cancelled'].includes(r.status) ? r.status : 'failed';
  // finaler Stand und Abschluss in einem Aufruf: der Server schreibt beides atomar (nie „running“ bei abgeschlossenem Auftrag)
  const fin = await call({ op: 'finish', token, state: finalState, finding: r.finding ?? (reportFailed.length ? `Berichte nicht vollständig hochgeladen: ${reportFailed.join(', ')}` : null), steps: stepsOf({ steps: r.stepLog ?? [] }), used: usedOf({ used: r.used ?? {} }), progress: { iteration: r.iteration ?? 0, steps: r.steps ?? 0, status: finalState, fixes: (r.fixes ?? []).length, verdict: r.verdict ?? null, final: true } });
  log(`engineering ${o.runId}: ${r.status}`);
  return { status: 'finished', state: fin.body?.state ?? r.status };
}
