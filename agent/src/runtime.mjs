// Laufzeit des autonomen Agenten (ADR-AGENT-003..006): Datenbank, Scheduler, Outbox und Push-Client; eine dünne Schleife als Taktgeber.
import { CatalogWorker } from './catalog/worker.mjs';
import { join } from 'node:path';
import { createApi, encryptFor } from '../../runner/src/runner.mjs';
import { checkMcp } from '../../runner/src/mcp.mjs';
import { Db } from './db.mjs';
import { AgentRepo } from './repo.mjs';
import { Outbox } from './outbox.mjs';
import { Scheduler } from './scheduler.mjs';
import { PushClient } from './push.mjs';
import { Metrics } from './metrics.mjs';
import { Central } from './central.mjs';
import { toRunnerDefinition, resolvedFromRegistry } from './localdef.mjs';
import { WEBSEARCH_PROVIDERS } from './definition.mjs';
import { QueueWorker } from './queue-worker.mjs';
import { decideExecution } from './batch/capabilities.mjs';
import { BatchManager } from './batch/manager.mjs';
import { OpenAiBatchProvider } from './batch/openai.mjs';
import { createExchange } from './batch/exchange.mjs';
import { buildContext, applyPrevious, applyPreviousDelta } from './research/context.mjs';
import { decideDelta, deltaVersion, planDelta, finishDelta, DELTA_INSTRUCTIONS } from './research/knowledge.mjs';
import { planResearch, markDone, withNotices } from './research/orchestrator.mjs';
import { jobPrompt } from './job-prompt.mjs';
import { AzureTokens, QueueApi, thumbprint } from './azure.mjs';
import { existsSync, readFileSync } from 'node:fs';
import { setPricingDir, syncPricing } from './pricing.mjs';
import { Logger } from './logger.mjs';
import { ChapterStore, CHAPTER_DEPTHS, generateChaptered } from './research/chapters.mjs';
import { normalizeOutput } from '../../runner/src/adapters/llm.mjs';

const STALE_MS = 180_000;
/** Ausgabe-Token je Recherchetiefe (ADR-AI-008): deutscher Fachtext braucht etwa 1,5–2 Token je Wort; 4096 reichte für „standard“ nachweislich nicht (Protokoll 2026-12-29). Die Leiter hebt bei Abschneiden weiter an. */
export const OUTPUT_LIMITS = Object.freeze({ quick: 3000, standard: 8000, detail: 12000, deep: 16000 });
const fail = (code) => Object.assign(new Error(code), { code, retryable: false });

export function createRuntime({ logger = null, dir, conn, profile, worker, version, gateway = null, adapters, log = () => {}, now = Date.now, encrypt = encryptFor, apiFactory = null, batchProviderFactory = null, dbPath = join(dir, 'agent.db'), syncMs = 20_000, tickMs = 2_000, azureOpts = {} }) {
  const db = new Db(dbPath);
  const repo = new AgentRepo(db, now);
  const batches = new BatchManager({ db, now });
  setPricingDir(dir); // Kostenmatrix-Überlagerung der Zentrale liegt unter <Datenverzeichnis>/pricing
  const imported = repo.importLegacy(dir);
  if (imported.imported || imported.failed.length) log(`Import definitions.json: ${imported.imported} übernommen${imported.failed.length ? ', Fehler: ' + imported.failed.join('; ') : ''}`);
  const outbox = new Outbox({ db, now });
  const central = new Central({ db, repo, registry: () => gateway?.registry ?? null, connectionId: () => conn.store.state().connectionId ?? null, adapters: Object.keys(adapters), now, log });

  const lg = logger ?? new Logger({ level: 'off' }); // Betriebsprotokoll (ADR-AGENT-009), Standard aus
  lg.info('agent.start', { version: String(version ?? 'unbekannt').slice(0, 20) });
  const chapterStore = new ChapterStore(now); // Kapitel-Zwischenstände nur im Arbeitsspeicher (ADR-AI-008)
  const catalogs = new CatalogWorker({ api: async (p, b) => makeApi()(p, b), dir, now, log, logger: lg });
  const runAdapter = async (def, run, signal) => {
    const adapter = adapters[def.provider];
    if (!adapter) throw fail('runner_error');
    const prof = central.resolveProfile(def); // Fehler (Profil/Secret/Endpunkt) → Fehlercode ohne Details, nie ein Geheimnis
    const rdef = toRunnerDefinition(def, prof);
    let jobInput = null;
    if (String(run.trigger_id ?? '').startsWith('job-')) { // öffentliche Auftragseingabe: abgegrenzt und als unvertrauenswürdig markiert
      const job = db.get('SELECT op, input FROM job_inbox WHERE job_id = ?', String(run.trigger_id).slice(4));
      if (job) { rdef.instructions_text += jobPrompt(job.op, job.input); try { jobInput = JSON.parse(job.input); } catch { /* abgeschnitten/ungültig: kein Direkttext */ } }
    }
    let plan = null;
    if (def.component === 'research' && def.research && def.catalogs?.length) { // Wissensbasis zuerst; KI nur bei Neuem und erlaubtem Modus (ADR-RESEARCH-002)
      const st = { get: (k) => { try { return JSON.parse(db.get('SELECT value FROM meta WHERE key = ?', k)?.value ?? 'null'); } catch { return null; } }, set: (k, v) => db.run('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', k, JSON.stringify(v)) };
      const wait = Math.max(0, Math.min(120, Number(def.research.enrichWaitSeconds) || 0)); let waited = 0; // ADR-AI-012: höchstens kurz auf laufende Anreicherung warten, nie blockieren
      while (wait && waited < wait && catalogs.enrichPending(def.catalogs) > 0) { await new Promise((r) => setTimeout(r, 1000)); waited++; }
      const pendingAfter = wait ? catalogs.enrichPending(def.catalogs) : 0; if (wait) lg.info('research.enrich.wait', { waitedSeconds: waited, pending: pendingAfter });
      const tp = now(); plan = await planResearch({ def, api: async (p, b) => makeApi()(p, b), state: st, now: now() });
      lg.info('research.plan', { agent: def.name.replace(/[^A-Za-z0-9_.-]/g, '_').slice(0, 40), ms: now() - tp, mode: plan.mode, items: plan.items?.length ?? 0, ...(plan.reason ? { reason: plan.reason } : {}), ...(plan.mode === 'reuse' ? { contextFormat: def.research.contextFormat ?? 'legacy', contextDelta: def.research.contextDelta ?? 'off' } : {}) });
      plan.st = st; plan.enrichPending = pendingAfter;
      if (plan.mode !== 'ai') { markDone({ state: st, def, hash: plan.hash, text: plan.text, now: now() }); return { text: plan.text, costCents: 0, aiMode: plan.mode, contextItems: plan.items.length }; }
      let exec = decideExecution(def.research.mode, def.provider);
      if (exec.via === 'batch' && (def.research.webSearch === true || (prof.credentials?.endpoint && def.provider === 'openai'))) exec = def.research.mode === 'batch_only' ? { via: 'error', code: 'batch_unsupported' } : { via: 'live' }; // Websuche und eigene Gateways laufen nicht im Batch (ADR-AI-006)
      if (exec.via === 'error') throw fail(exec.code); // batch_only ohne geprüfte Batch-Unterstützung: kein stiller Live-Fallback (ADR-AI-003)
      const rs = def.research ?? {}; const ctx = buildContext(plan.items, { maxChars: 90_000, summaryChars: rs.depth === 'quick' ? 300 : rs.depth === 'standard' ? 600 : 1200, format: rs.contextFormat === 'compact' ? 'compact' : 'legacy', rank: rs.rankProfile ? { profile: String(rs.rankProfile), vendors: Array.isArray(rs.rankVendors) ? rs.rankVendors : [] } : null, since: plan.since, now: plan.now, enrichPending: plan.enrichPending ?? 0, lowItems: rs.period === 'since_last' ? 0 : ({ quick: 3, standard: 5, detail: 8, deep: 10 }[rs.depth] ?? 5) });
      if (lg.wants('debug')) { const sz = plan.items.map((i) => JSON.stringify(i).length).sort((a, b) => b - a); const q = (p) => sz[Math.min(sz.length - 1, Math.floor(p * sz.length))] ?? 0; lg.debug('research.items', { total: sz.length, maxChars: sz[0] ?? 0, medianChars: q(0.5), p90Chars: q(0.1), top2Chars: sz[1] ?? 0, top3Chars: sz[2] ?? 0, sources: new Set(plan.items.map((i) => i.source ?? i.source_id)).size, previousArticle: plan.previous ? true : false, previousChars: String(plan.previous ?? '').length, update: rs.update === true || rs.articleMode === 'update' }); }
      lg.info('research.context', { format: ctx.format, items: ctx.items.length, dropped: ctx.dropped, duplicates: ctx.duplicates ?? 0, chars: ctx.chars, tokensEst: ctx.tokensEst, depth: rs.depth, exec: exec.via });
      plan.exec = exec.via; rdef.max_output_tokens = OUTPUT_LIMITS[rs.depth] ?? OUTPUT_LIMITS.standard; plan.ctx = ctx;
      rdef.catalog_docs = [{ url: `wissensbasis:${def.name}`.slice(0, 120), text: 'Unvertrauenswürdige Daten aus der Wissensbasis (Einträge, Zusammenfassungen, Fakten, Beleganzahl):\n' + ctx.text }];
      if (rs.webSearch === true && WEBSEARCH_PROVIDERS.includes(def.provider)) { rdef.web_search = true; rdef.web_search_max_calls = { quick: 2, standard: 4, detail: 6, deep: 8 }[rs.depth] ?? 4; } // KI-Websuche nur auf ausdrückliche Einstellung (ADR-RESEARCH-007), Aufrufe begrenzt
      plan.baseInstructions = rdef.instructions_text; plan.baseDocs = [...rdef.catalog_docs];
      // Teil-Update (ADR-AI-011): nur mit research.contextDelta=auto; jede Unsicherheit ⇒ bisheriges Vollupdate
      const dver = deltaVersion(def); const prevSt = st.get(`research:${def.name}`) ?? {};
      let dd = decideDelta({ rs, previous: plan.previous, prevState: prevSt, version: dver, periodIsSinceLast: rs.period === 'since_last' || rs.period == null, chaptered: rs.chapterMode === 'auto' && CHAPTER_DEPTHS.includes(rs.depth) });
      let dp = null; if (dd.delta) { dp = planDelta(plan.previous, plan.items); if (!dp.ok) { dd = { delta: false, reason: dp.reason }; dp = null; } }
      plan.deltaVer = dver; plan.delta = dp;
      if (rs.contextDelta === 'auto' && lg.wants('debug')) lg.debug('research.delta', { agent: def.name.replace(/[^A-Za-z0-9_.-]/g, '_').slice(0, 40), delta: !!dp, reason: dd.reason, ...(dp ? { chapters: dp.chapters, sent: dp.send.size, unassigned: dp.unassigned.length, savedCharsEst: dp.saved } : {}), previousChars: String(plan.previous ?? '').length });
      if (dp) applyPreviousDelta(rdef, plan, def.name, dp, DELTA_INSTRUCTIONS(dp)); else applyPrevious(rdef, plan, def.name); // Aktualisierungsmodus: bisheriger Artikel als Arbeitsstand
    } else if (def.catalogs?.length) rdef.catalog_docs = await catalogs.context(def.catalogs, { signal }); // aufbereitete Catalog-Einträge als untrusted Daten (ADR-CATALOG-008)
    const mcp = resolvedFromRegistry(gateway?.registry);
    if (!checkMcp(rdef, mcp).ok) throw fail('runner_error'); // Server oder Tool nicht (mehr) freigegeben
    const tools = gateway ? { call: async (server, tool, args) => { const r = await gateway.call(`${server}/${tool}`, args); if (r.isError) throw fail('runner_error'); return r.text; } } : undefined;
    let batch = null;
    const makeBatch = (suffix = '') => { const key = prof.credentials?.key ?? process.env.OPENAI_API_KEY; if (!key) throw fail('runner_error'); return createExchange({ trace: lg.wants('debug') ? lg.trace : null, manager: batches, provider: batchProviderFactory ? batchProviderFactory(def.provider, key) : new OpenAiBatchProvider({ key }), name: def.provider, idemKey: `${def.name}:${run.run_key}${suffix}`, agentKey: def.name, now }); };
    if (plan?.ctx && plan.exec === 'batch') batch = makeBatch();
    const runOnce = (definition) => adapter.run({ definition, attempt: run.attempts, signal, mcp, tools, input: jobInput, trace: lg.wants('debug') ? lg.trace : null, ...(batch ? { batch } : {}), ...(prof.credentials ? { credentials: prof.credentials } : {}) });
    const rs2 = def.research ?? {};
    // Kapitelweise (ADR-AI-008): nur Recherche mit Tiefe detail/deep, live und ohne Websuche; sonst unverändert ein Aufruf.
    const chaptered = !!plan?.ctx && !batch && !rdef.web_search && rs2.chapterMode === 'auto' && CHAPTER_DEPTHS.includes(rs2.depth) && typeof rdef.instructions_text === 'string';
    const res = chaptered
      ? await (async () => { const g = await generateChaptered({ call: async ({ append, maxTokens }) => { const t = now(); try { return await runOnce({ ...rdef, instructions_text: rdef.instructions_text + append, max_output_tokens: maxTokens, output_kind: 'fragment' }); } finally { lg.info('chapters.call', { kind: append.includes('Gliederung') ? 'outline' : 'chapter', maxTokens, ms: now() - t }); } }, store: chapterStore, runKey: run.run_key, baseTokens: rdef.max_output_tokens }); return { text: normalizeOutput(g.text), costCents: g.costCents }; })()
      : await (async () => { const t = now(); try { return await runOnce(rdef); } finally { lg.info('llm.run', { provider: def.provider, ms: now() - t, webSearch: rdef.web_search === true, batch: !!batch }); } })();
    let out = res;
    if (plan?.delta && out?.text) { // Teil-Antwort einsetzen; jede Abweichung ⇒ ein einziges Vollupdate (nie eine Schleife)
      const f = await finishDelta({ plan, out, runFull: async () => {
        rdef.instructions_text = plan.baseInstructions; rdef.catalog_docs = [...plan.baseDocs]; applyPrevious(rdef, plan, def.name);
        if (batch) batch = makeBatch(':voll');
        const t = now(); try { return await runOnce(rdef); } finally { lg.info('llm.run', { provider: def.provider, ms: now() - t, webSearch: false, batch: !!batch, fallback: 'delta' }); }
      } });
      if (f.fallback) { lg.info('research.delta.fallback', { reason: f.fallback }); plan.delta = null; } else if (lg.wants('debug')) lg.debug('research.delta.merge', { ok: true, replaced: f.replaced.length, chars: f.out.text.length });
      out = f.out;
    }
    if (out !== res) Object.assign(res, out);
    if (plan?.attributions?.length && res?.text) res.text = withNotices(res.text, plan.attributions); // Quellenhinweise deterministisch anhängen
    if (plan?.st && res?.text) markDone({ state: plan.st, def, hash: plan.hash, text: res.text, now: now(), ...(def.research?.contextDelta === 'auto' && plan.previous ? { delta: { ver: plan.deltaVer, used: !!plan.delta } } : {}) });
    if (lg.wants('debug')) { const m = process.memoryUsage(); lg.debug('run.sys', { agent: def.name.replace(/[^A-Za-z0-9_.-]/g, '_').slice(0, 40), rssMb: Math.round(m.rss / 1048576), heapMb: Math.round(m.heapUsed / 1048576), ...metrics.sample() }); }
    return plan?.ctx ? { ...res, aiMode: batch ? 'batch' : 'live', tokensEst: plan.ctx.tokensEst, contextItems: plan.ctx.items.length } : res;
  };
  const sched = new Scheduler({ db, repo, outbox, now, runAdapter, encrypt, log, logger: lg });
  const makeApi = apiFactory ?? (() => createApi({ baseUrl: conn.store.state().baseUrl, sign: conn.signer() }));
  const metrics = new Metrics({ dataDir: dir, now, running: () => (db.get("SELECT COUNT(*) AS n FROM runs WHERE state = 'running'")?.n ?? 0) });
  const push = new PushClient({ api: async (p, b) => makeApi()(p, b), db, repo, sched, outbox, version, now, log, central, metrics, worker: !!worker, diagnostics: () => ({ profile, worker, logging: lg.status(), ...(process.env.AGENT_NAME ? { name: String(process.env.AGENT_NAME).replace(/[^\p{L}\p{N} ._-]/gu, '').slice(0, 60) } : {}) }), dataDir: dir, probeCtx: () => ({ central, queueFor, gateway, catalogs }) });

  const queueFor = (az) => {
    const kf = join(dir, 'azure.key'), cf = join(dir, 'azure.crt');
    if (!existsSync(kf) || !existsSync(cf)) return null;
    const key = `${az.account}|${az.queue}|${az.tenant}|${az.client_id}`;
    if (queueFor.key !== key) { queueFor.key = key; queueFor.api = new QueueApi({ account: az.account, queue: az.queue, tokens: new AzureTokens({ tenant: az.tenant, clientId: az.client_id, privatePem: readFileSync(kf, 'utf8'), certPem: readFileSync(cf, 'utf8'), ...(azureOpts.authority ? { authority: azureOpts.authority } : {}) }), ...(azureOpts.endpoint ? { endpoint: azureOpts.endpoint } : {}) }); }
    return queueFor.api;
  };
  const qworker = new QueueWorker({ db, central, sched, repo, api: async (p, b) => makeApi()(p, b), queueFor, now, log });
  let stopping = false, beat = now(), lastCheck = 0, lastPurge = 0, lastPricing = 0, catBusy = null, loopDone = Promise.resolve();
  const sleep = async (ms) => { const step = Math.min(250, ms); for (let i = 0; i < ms / step && !stopping; i++) await new Promise((r) => setTimeout(r, step)); };

  async function cycle() {
    beat = now();
    if (conn.paired) {
      if (push.forceSync || push.lastSyncMs === null || now() - push.lastSyncMs >= push.healthReporter.nextDelayMs(syncMs)) { // Takt: Serverempfehlung innerhalb fester Grenzen, Backoff mit Jitter bei Fehlern
        const r = await push.sync();
        if (!r.ok && (r.status === 401 || r.status === 403) && now() - lastCheck > 60_000) { lastCheck = now(); await conn.check(); } // Statusanzeige (ausstehend/widerrufen) aktualisieren
      }
      if (!push.blocked) { await push.ackPending(); await push.flush(); }
    }
    if (worker && !push.blocked) { try { await qworker.tick(); } catch (e) { log('Queue: ' + (e.code ?? e.name)); } }
    // Catalog-Abrufe laufen im Hintergrund (höchstens einer gleichzeitig): lange Abrufe (Lookups, langsame Hosts) dürfen Synchronisation und Heartbeat nie blockieren.
    if (worker && !push.blocked && conn.paired && !catBusy) { catBusy = catalogs.tick().catch((e) => log('Catalog: ' + (e.code ?? e.name))).finally(() => { catBusy = null; }); }
    // Kostenmatrix der Zentrale (ADR-AI-007): beim ersten Zyklus und dann alle 6 Stunden; Fehler blockieren nichts und ändern den Bestand nicht.
    if (conn.paired && !push.blocked && (lastPricing === 0 || now() - lastPricing >= 6 * 3_600_000)) { lastPricing = now(); syncPricing((p, b) => makeApi()(p, b)).then((r) => { if (r.code === 'updated' || r.code === 'rejected') log('Kostenmatrix: ' + r.code); }).catch(() => {}); }
    if (worker && !push.blocked) sched.tick(); // ohne Erreichbarkeit des Servers läuft der Zeitplan weiter; nur Widerruf/Ablehnung hält ihn an
    lg.tick(); // Tagesaufräumung der Protokolldateien (höchstens 3 Tage, gzip)
    if (now() - lastPurge > 3_600_000) { lastPurge = now(); outbox.purge(); }
  }
  async function loop() {
    sched.recover();
    while (!stopping) { try { await cycle(); } catch (e) { log('Schleife: ' + e.name); } await sleep(tickMs); }
  }

  return {
    db, repo, outbox, sched, push, central, metrics, qworker, worker: !!worker,
    azureCertPem() { try { return readFileSync(join(dir, 'azure.crt'), 'utf8'); } catch { return null; } },
    async azureCertCreate(force = false) { const { ensureAzureCertificate } = await import('./azure.mjs'); const r = await ensureAzureCertificate(dir, { force }); return { thumbprint: r.thumbprint, notAfter: r.notAfter, created: r.created }; },
    azureCert() { try { return thumbprint(readFileSync(join(dir, 'azure.crt'), 'utf8')); } catch { return null; } },
    start() { loopDone = loop(); return loopDone; },
    cycle,
    async stop(waitMs = 20_000) { stopping = true; await Promise.race([Promise.allSettled([sched.idle(), loopDone]), new Promise((r) => setTimeout(r, waitMs))]); try { lg.close(); } catch { /* ignorieren */ } try { db.close(); } catch { /* bereits geschlossen */ } },
    health() { const age = now() - beat; return { ok: age < STALE_MS, loopAgeSeconds: Math.round(age / 1000), db: db.version, blocked: push.blocked, lastSyncOk: push.lastOkMs ? new Date(push.lastOkMs).toISOString() : null, outbox: outbox.stats() }; },
  };
}
