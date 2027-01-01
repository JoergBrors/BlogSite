// Push-Client (ADR-AGENT-004, ADR-CONNECT-009): der Agent initiiert jede Verbindung. Synchronisation, Befehle, Outbox-Versand.
import { iso } from './schedule.mjs';
import { discoverModels } from './provider-models.mjs';
import { runProbe } from './probes.mjs';
import { validSpec } from './catalog/enrich/reenrich.mjs';
import { probeSource, compactProbe } from './catalog/probe.mjs';
import { HealthReporter, deriveCapabilities } from './runtime-health.mjs';

const API_MIN = 2;
const parseUtc = (s) => { const t = Date.parse(s); return Number.isFinite(t) ? t : null; };

/** Befehlsarten, die dieser Agent tatsächlich ausführt; wird gemeldet, damit der Server Fähigkeiten statt der Versionsnummer prüft (Entwicklungsstände tragen die Nummer des letzten Releases). */
export const COMMANDS = ['run_now', 'pause', 'resume', 'cancel_run', 'refresh_status', 'request_diagnostics', 'publish_definition', 'probe', 'catalog.probe', 'catalog.fetch', 'catalog.backfill', 'enrichment.run', 'engineering.run', 'azure.cert', 'provider.models', 'adapter.test'];

export class PushClient {
  /** @param {{api:(path:string, body?:object)=>Promise<{status:number, body:any}>, db, repo, sched, outbox, version:string, now?:()=>number, log?:(m:string)=>void, diagnostics?:()=>object}} o */
  constructor({ api, db, repo, sched, outbox, version, now = Date.now, log = () => {}, diagnostics = () => ({}), central = null, metrics = null, dataDir = null, probeCtx = () => ({}), worker = false, random = Math.random }) {
    Object.assign(this, { api, db, repo, sched, outbox, version, now, log, diagnostics, central, metrics, dataDir, probeCtx, worker });
    this.healthReporter = new HealthReporter({ now, random });
    this.blocked = false; this.publishQueue = []; this.lastSyncMs = null; this.lastOkMs = null; this.lastError = null; this.forceSync = true;
  }

  state() { return this.sched.reason === 'grant_expired' ? 'grant_expired' : this.sched.reason === 'outbox_full' ? 'outbox_full' : 'running'; }

  body() {
    const st = this.outbox.stats(), cp = this.central ? this.central.syncPart() : {};
    this.sentReleased = cp.released ?? [];
    let dbOk = true; try { this.db.get('SELECT 1 AS x'); } catch { dbOk = false; }
    const caps = deriveCapabilities(COMMANDS, { worker: this.worker });
    const v2 = this.healthReporter.part({ state: this.state(), outbox: st, dbOk, worker: this.worker, caps, build: String(this.version).slice(0, 40) });
    return { ...cp, ...v2, ...(this.metrics ? { metrics: this.metrics.sample() } : {}), agent_version: this.version, commands: COMMANDS, scheduler: { state: this.state(), outbox_pending: st.pending, outbox_failed: st.failed },
      agents: this.sched.snapshot().map((a) => ({ key: a.key, config_version: a.version, provider: a.provider, model: a.model, paused: a.paused, schedule: a.schedule, next_run_utc: a.next_run_utc,
        last_started_utc: a.last_started_utc, last_success_utc: a.last_success_utc, last_error: a.last_error, running: a.running, pending_transfers: a.pending_transfers })) };
  }

  /** Synchronisation + Heartbeat + Befehle. @returns {Promise<{ok:boolean, status:number}>} */
  async sync() {
    this.lastSyncMs = this.now(); this.forceSync = false;
    let r; try { r = await this.api('/api/connect/agent/sync', this.body()); } catch { this.lastError = 'network'; this.healthReporter.fail(); return { ok: false, status: 0 }; }
    if (r.status === 401 || r.status === 403) { this.blocked = true; this.lastError = 'rejected'; return { ok: false, status: r.status }; }
    if (r.status !== 200 || !r.body) { this.lastError = `http_${r.status}`; this.healthReporter.fail(); return { ok: false, status: r.status }; }
    if (!Number.isInteger(r.body.api) || r.body.api < API_MIN) { this.blocked = true; this.lastError = 'server_too_old'; return { ok: false, status: r.status }; }
    this.blocked = false; this.lastError = null; this.lastOkMs = this.now();
    this.healthReporter.accept(r.body); // nur Anzeige und Sync-Takt, keine Rechte
    const until = parseUtc(r.body.grant?.valid_until); if (until) this.sched.setGrant(until);
    this.#applyCommands(Array.isArray(r.body.commands) ? r.body.commands : []);
    await this.#publishDefinitions();
    if (this.central) {
      this.central.touchSynced();
      if (this.sentReleased?.length) this.central.ackReleased(this.sentReleased);
      if (r.body.desired) { this.central.handle(r.body.desired); this.forceSync = true; } // Ergebnis (angewendet/Fehler) sofort melden
    }
    return { ok: true, status: 200 };
  }

  /** Definition auf Anforderung senden: nur die geprüften Felder der Definition (nie Ergebnisse, Schlüssel oder Zugangsdaten); bei Fehlern erneut beim nächsten Befehl. */
  async #publishDefinitions() {
    const keys = [...new Set(this.publishQueue)]; this.publishQueue = [];
    for (const key of keys) {
      const a = this.repo.get(key); if (!a) continue;
      const { intervalMinutes, ...def } = a.def; // veraltetes Feld; der Zeitplan steht in „schedule“
      try { const r = await this.api('/api/connect/agent/definition', { agent_key: key, config_version: a.version, definition: def }); this.log(`definition ${key} -> HTTP ${r.status}`); } catch { this.log(`definition ${key}: Server nicht erreichbar`); }
    }
  }

  /** Befehle genau einmal anwenden (ADR-AGENT-007): bekannte IDs werden nur erneut bestätigt. */
  #applyCommands(list) {
    const t = this.now();
    for (const c of list) {
      if (typeof c?.id !== 'string' || !/^[0-9a-f]{26}$/.test(c.id) || this.db.get('SELECT 1 AS x FROM commands WHERE id = ?', c.id)) continue;
      const exp = parseUtc(c.expires_at);
      if (exp === null || exp <= t) { this.db.run('INSERT INTO commands (id, agent_key, kind, expires_ms, status, result_code, received_ms) VALUES (?,?,?,?,\'expired\',\'expired\',?)', c.id, c.agent_key ?? null, String(c.kind).slice(0, 24), exp ?? 0, t); continue; }
      if (c.kind === 'probe') { this.#probe(c, exp, t); continue; }
      if (c.kind === 'catalog.probe') { this.#catalogProbe(c, exp, t); continue; } // asynchron (ADR-CATALOG-030)
      if (c.kind === 'engineering.run') { this.#engineeringRun(c, exp, t); continue; } // Auftrag übernehmen (Lease), Ausführung im Hintergrund (AP11)
      if (c.kind === 'adapter.test') { this.#adapterTest(c, exp, t); continue; } // Fixture-Suites, nie Netz/KI
      if (c.kind === 'azure.cert') { this.#azureCert(c, exp, t); continue; }
      if (c.kind === 'provider.models') { this.#discover(c, exp, t); continue; } // asynchron; Quittung folgt nach dem Abruf
      const { code, data } = this.#run(c);
      this.db.run('INSERT INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, c.agent_key ?? null, String(c.kind).slice(0, 24), JSON.stringify(data ?? {}).slice(0, 2048), exp, code === 'ok' ? 'applied' : 'rejected', code, t, t);
      this.log(`befehl ${c.kind} -> ${code}`);
      if (['run_now', 'pause', 'resume', 'cancel_run', 'refresh_status'].includes(c.kind)) this.forceSync = true; // Status sofort melden
    }
  }
  /** Prüfung (nur lesend): Ergebnis nach Abschluss quittieren; Eingaben werden nie ungeprüft weitergereicht (siehe probes.mjs). */
  #probe(c, exp, t) {
    this.inflight ??= new Set(); if (this.inflight.has(c.id)) return; this.inflight.add(c.id);
    let p = {}; try { p = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ }
    const done = (code, data) => { this.inflight.delete(c.id); this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, null, 'probe', JSON.stringify({ type: p.type, ...(data ?? {}) }).slice(0, 2048), exp, code === 'ok' ? 'applied' : 'rejected', code, t, this.now()); this.forceSync = true; };
    runProbe(p, { ...this.probeCtx(), now: this.now }).then((r) => done(r.code, r.data)).catch(() => done('error'));
  }
  /** Quellenprüfung (ADR-CATALOG-030, nur GET, nur öffentliche https-Quellen): kompakter Bericht, keine Rohdaten. */
  #catalogProbe(c, exp, t) {
    this.inflight ??= new Set(); if (this.inflight.has(c.id)) return; this.inflight.add(c.id);
    let p = {}; try { p = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ }
    const done = (code, data) => { this.inflight.delete(c.id); this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, null, 'probe', JSON.stringify({ type: p.type, ...(data ?? {}) }).slice(0, 2048), exp, code === 'ok' ? 'applied' : 'rejected', code, t, this.now()); this.forceSync = true; };
    if (typeof p.url !== 'string' || !/^https:\/\/[^\s<>"]{4,490}$/.test(p.url)) { done('invalid'); return; }
    probeSource(p.url, { fetchImpl: this.probeCtx().fetchImpl, resolve: this.probeCtx().resolve }).then((r) => done('ok', compactProbe(r))).catch(() => done('error'));
  }
  /** Engineering-Auftrag (ADR-CATALOG-030, AP11): sofort quittieren (angenommen); der Lauf selbst meldet per Heartbeat und schließt über den Auftragskanal ab. Doppelte Befehle starten nie zwei Läufe (inflight + Lease). */
  #engineeringRun(c, exp, t) {
    let p = {}; try { p = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ }
    this.inflight ??= new Set(); const k = 'eng:' + p.runId; if (this.inflight.has(k)) return;
    const code = typeof p.runId === 'string' && /^[0-9A-HJKMNP-TV-Z]{26}$/.test(p.runId) ? 'ok' : 'invalid';
    this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, c.agent_key ?? null, 'engineering.run', '{}', exp, code === 'ok' ? 'applied' : 'rejected', code, t, t);
    if (code !== 'ok') return;
    this.inflight.add(k);
    import('./catalog/engineering-job.mjs').then((m) => m.runEngineeringJob({ api: (u, b) => this.api(u, b), runId: p.runId, version: this.version, dataDir: this.dataDir, fetchImpl: this.probeCtx().fetchImpl, resolve: this.probeCtx().resolve, log: this.log }))
      .then((r) => this.log(`engineering ${p.runId}: ${r.status}`)).catch(() => this.log('engineering: Fehler')).finally(() => this.inflight.delete(k));
  }
  /** Adapter-Tests (ADR-PLATFORM-013): lokal, ohne Netz; kompakte Quittung. */
  #adapterTest(c, exp, t) {
    let p = {}; try { p = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ }
    this.inflight ??= new Set(); if (this.inflight.has(c.id)) return; this.inflight.add(c.id);
    const done = (code, data) => { this.inflight.delete(c.id); this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, null, 'adapter.test', JSON.stringify(data ?? {}).slice(0, 2048), exp, code === 'ok' ? 'applied' : 'rejected', code, t, this.now()); this.forceSync = true; };
    import('./adapters/exec.mjs').then((m) => m.runAdapterCommand(p, { dataDir: this.dataDir })).then((r) => done(r.code, r.data)).catch(() => done('error'));
  }
  /** Azure-Zertifikat lokal erzeugen (nur wenn noch keins existiert); gemeldet werden nur Fingerabdruck und Ablauf. Der Schlüssel bleibt im Datenordner. */
  #azureCert(c, exp, t) {
    this.inflight ??= new Set(); if (this.inflight.has(c.id)) return; this.inflight.add(c.id);
    const done = (code, data) => { this.inflight.delete(c.id); this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, null, 'azure.cert', JSON.stringify(data ?? {}), exp, code === 'ok' ? 'applied' : 'rejected', code, t, this.now()); this.forceSync = true; };
    if (!this.dataDir) return done('unsupported');
    import('./azure.mjs').then((m) => m.ensureAzureCertificate(this.dataDir)).then((r) => done('ok', { thumbprint: r.thumbprint, notAfter: r.notAfter.toISOString(), created: r.created, cert: r.certPem.replace(/-----[^-]+-----|\s+/g, '') })).catch(() => done('error'));
  }
  /** Modell-Discovery (kostenlos): Ergebnis wird erst nach dem Anbieterabruf quittiert. Der Schlüssel bleibt lokal. */
  #discover(c, exp, t) {
    let p = {}; try { p = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ }
    this.inflight ??= new Set(); if (this.inflight.has(c.id)) return; this.inflight.add(c.id);
    const secretValue = this.central?.secretValue ?? (() => null);
    const done = (code, data) => { this.inflight.delete(c.id); this.db.run('INSERT OR IGNORE INTO commands (id, agent_key, kind, params, expires_ms, status, result_code, received_ms, applied_ms) VALUES (?,?,?,?,?,?,?,?,?)', c.id, null, 'provider.models', JSON.stringify({ profile: p.profile, ...(data ?? {}) }).slice(0, 2048), exp, code === 'ok' ? 'applied' : 'rejected', code, t, this.now()); this.forceSync = true; };
    discoverModels({ provider: String(p.provider ?? ''), secretRef: typeof p.secret_ref === 'string' ? p.secret_ref : '' }, { secretValue }).then((r) => done(r.code, r.data)).catch(() => done('error'));
    this.log('befehl provider.models gestartet');
  }
  #run(c) {
    const key = typeof c.agent_key === 'string' ? c.agent_key : null;
    const need = () => (key && this.repo.get(key) ? null : { code: key ? 'unknown_agent' : 'needs_agent' });
    switch (c.kind) {
      case 'run_now': { const bad = need(); if (bad) return bad; const r = this.sched.runNow(key, 'cmd-' + c.id, 'command'); if (r.ok) this.sched.pump(); return { code: r.ok ? 'ok' : r.code }; }
      case 'pause': case 'resume': { const bad = need(); if (bad) return bad; this.repo.setPaused(key, c.kind === 'pause'); return { code: 'ok' }; }
      case 'cancel_run': { const bad = need(); if (bad) return bad; return { code: 'ok', data: { cancelled: this.sched.cancel(key) } }; }
      case 'refresh_status': return { code: 'ok' };
      case 'catalog.backfill': { let pp = {}; try { pp = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ } const cat = typeof pp.catalog === 'string' && /^[a-z0-9][a-z0-9.-]{2,59}$/.test(pp.catalog) ? pp.catalog : null; const w = this.probeCtx().catalogs; if (!w || !cat) return { code: w ? 'invalid' : 'unsupported' }; w.requestBackfill(cat, pp.limit); return { code: 'ok' }; }
      case 'enrichment.run': { let pp = {}; try { pp = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ } const spec = validSpec(pp); const w = this.probeCtx().catalogs; if (!w?.requestReenrich) return { code: 'unsupported' }; if (!spec) return { code: 'invalid' }; w.requestReenrich(spec); return { code: 'ok', data: { runId: spec.runId, mode: spec.mode } }; }
      case 'catalog.fetch': { let pp = {}; try { pp = typeof c.params === 'string' ? JSON.parse(c.params) : (c.params ?? {}); } catch { /* leer */ } const cat = typeof pp.catalog === 'string' && /^[a-z0-9][a-z0-9.-]{2,59}$/.test(pp.catalog) ? pp.catalog : null; const w = this.probeCtx().catalogs; if (!w) return { code: 'unsupported' }; w.requestFetch(cat); return { code: 'ok' }; }
      case 'publish_definition': { const bad = need(); if (bad) return bad; this.publishQueue.push(key); return { code: 'ok' }; } // Senden folgt nach dem Befehlsdurchlauf
      case 'request_diagnostics': return { code: 'ok', data: this.#diag() };
      default: return { code: 'unsupported' }; // unbekannte Befehle werden nie ausgeführt
    }
  }
  #diag() {
    const o = this.outbox.stats(), n = (s) => this.db.get('SELECT COUNT(*) AS n FROM runs WHERE state = ?', s).n;
    return { version: this.version, db_version: this.db.version, runs: { running: n('running'), scheduled: n('scheduled'), retry_wait: n('retry_wait'), failed: n('failed'), succeeded: n('succeeded') }, outbox: { pending: o.pending, failed: o.failed, bytes: o.bytes }, ...this.diagnostics() };
  }

  /** Unbestätigte Befehlsquittungen senden. */
  async ackPending() {
    const rows = this.db.all('SELECT id, result_code, params FROM commands WHERE ack_sent = 0 AND status IN (\'applied\',\'rejected\') LIMIT 50');
    if (!rows.length) return;
    let r; try { r = await this.api('/api/connect/agent/commands/ack', { acks: rows.map((x) => ({ id: x.id, code: x.result_code ?? 'ok', ...(x.params && x.params !== '{}' ? { data: JSON.parse(x.params) } : {}) })) }); } catch { return; }
    if (r.status === 200 && r.body?.stored) for (const x of rows) this.db.run('UPDATE commands SET ack_sent = 1 WHERE id = ?', x.id);
    else if (r.status === 401 || r.status === 403) this.blocked = true;
  }

  /** Outbox senden (nur wenn nicht abgelehnt). */
  async flush() {
    if (this.blocked) return { sent: 0, delivered: 0, revoked: true };
    const res = await this.outbox.pump(async (item, payload) => {
      const r = item.kind === 'event' ? await this.api('/api/connect/agent/events', { events: [payload] }) : await this.api('/api/connect/agent/results', payload);
      return r;
    });
    if (res.revoked) this.blocked = true;
    return res;
  }
}
