// Laufzeit des autonomen Agenten (ADR-AGENT-003..006): Datenbank, Scheduler, Outbox und Push-Client; eine dünne Schleife als Taktgeber.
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

const STALE_MS = 180_000;
const fail = (code) => Object.assign(new Error(code), { code, retryable: false });

export function createRuntime({ dir, conn, profile, worker, version, gateway = null, adapters, log = () => {}, now = Date.now, encrypt = encryptFor, apiFactory = null, dbPath = join(dir, 'agent.db'), syncMs = 20_000, tickMs = 2_000 }) {
  const db = new Db(dbPath);
  const repo = new AgentRepo(db, now);
  const imported = repo.importLegacy(dir);
  if (imported.imported || imported.failed.length) log(`Import definitions.json: ${imported.imported} übernommen${imported.failed.length ? ', Fehler: ' + imported.failed.join('; ') : ''}`);
  const outbox = new Outbox({ db, now });
  const central = new Central({ db, repo, registry: () => gateway?.registry ?? null, connectionId: () => conn.store.state().connectionId ?? null, adapters: Object.keys(adapters), now, log });

  const runAdapter = async (def, run, signal) => {
    const adapter = adapters[def.provider];
    if (!adapter) throw fail('runner_error');
    const prof = central.resolveProfile(def); // Fehler (Profil/Secret/Endpunkt) → Fehlercode ohne Details, nie ein Geheimnis
    const rdef = toRunnerDefinition(def, prof);
    const mcp = resolvedFromRegistry(gateway?.registry);
    if (!checkMcp(rdef, mcp).ok) throw fail('runner_error'); // Server oder Tool nicht (mehr) freigegeben
    const tools = gateway ? { call: async (server, tool, args) => { const r = await gateway.call(`${server}/${tool}`, args); if (r.isError) throw fail('runner_error'); return r.text; } } : undefined;
    return adapter.run({ definition: rdef, attempt: run.attempts, signal, mcp, tools, ...(prof.credentials ? { credentials: prof.credentials } : {}) });
  };
  const sched = new Scheduler({ db, repo, outbox, now, runAdapter, encrypt, log });
  const makeApi = apiFactory ?? (() => createApi({ baseUrl: conn.store.state().baseUrl, sign: conn.signer() }));
  const metrics = new Metrics({ dataDir: dir, now, running: () => (db.get("SELECT COUNT(*) AS n FROM runs WHERE state = 'running'")?.n ?? 0) });
  const push = new PushClient({ api: async (p, b) => makeApi()(p, b), db, repo, sched, outbox, version, now, log, central, metrics, diagnostics: () => ({ profile, worker }) });

  let stopping = false, beat = now(), lastCheck = 0, lastPurge = 0, loopDone = Promise.resolve();
  const sleep = async (ms) => { const step = Math.min(250, ms); for (let i = 0; i < ms / step && !stopping; i++) await new Promise((r) => setTimeout(r, step)); };

  async function cycle() {
    beat = now();
    if (conn.paired) {
      if (push.forceSync || push.lastSyncMs === null || now() - push.lastSyncMs >= syncMs) {
        const r = await push.sync();
        if (!r.ok && (r.status === 401 || r.status === 403) && now() - lastCheck > 60_000) { lastCheck = now(); await conn.check(); } // Statusanzeige (ausstehend/widerrufen) aktualisieren
      }
      if (!push.blocked) { await push.ackPending(); await push.flush(); }
    }
    if (worker && !push.blocked) sched.tick(); // ohne Erreichbarkeit des Servers läuft der Zeitplan weiter; nur Widerruf/Ablehnung hält ihn an
    if (now() - lastPurge > 3_600_000) { lastPurge = now(); outbox.purge(); }
  }
  async function loop() {
    sched.recover();
    while (!stopping) { try { await cycle(); } catch (e) { log('Schleife: ' + e.name); } await sleep(tickMs); }
  }

  return {
    db, repo, outbox, sched, push, central, metrics,
    start() { loopDone = loop(); return loopDone; },
    cycle,
    async stop(waitMs = 20_000) { stopping = true; await Promise.race([Promise.allSettled([sched.idle(), loopDone]), new Promise((r) => setTimeout(r, waitMs))]); try { db.close(); } catch { /* bereits geschlossen */ } },
    health() { const age = now() - beat; return { ok: age < STALE_MS, loopAgeSeconds: Math.round(age / 1000), db: db.version, blocked: push.blocked, lastSyncOk: push.lastOkMs ? new Date(push.lastOkMs).toISOString() : null, outbox: outbox.stats() }; },
  };
}
