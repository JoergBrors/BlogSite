// Lokaler Scheduler (ADR-AGENT-003/-005/-006). Zeit kommt ausschließlich aus now() (testbar); die Schleife ist nur ein Taktgeber.
import { health } from './health.mjs';
import { createHash } from 'node:crypto';
import { latestFire, nextFire, iso } from './schedule.mjs';
import { backoffMs } from './outbox.mjs';

const MIN = 60_000;
const sha = (s) => createHash('sha256').update(s).digest('hex');
const b64 = (u8) => Buffer.from(u8).toString('base64');
export const isPaid = (def) => def.provider !== 'mock';
const nonRetry = (code) => Object.assign(new Error(code), { code, retryable: false });

/** Pünktlichkeitstoleranz: ein Fenster, das höchstens so spät erkannt wird, gilt nie als verpasst (Tick-Takt, kurze Pausen), auch bei Nachholfenster 0. */
const ON_TIME_MS = 60_000;
export class Scheduler {
  /**
   * @param {{db, repo, outbox, now?:()=>number, rand?:()=>number, runAdapter:(def,run,signal)=>Promise<{text:string,costCents?:number,providerRunId?:string}>,
   *          encrypt:(recipients:string[],text:string)=>Promise<Uint8Array>, log?:(m:string)=>void}} o
   */
  constructor({ db, repo, outbox, now = Date.now, rand = Math.random, runAdapter, encrypt, log = () => {}, logger = null }) {
    Object.assign(this, { db, repo, outbox, now, rand, runAdapter, encrypt, log, logger });
    this.active = new Map(); this.lastStep = null; this.reason = null;
  }

  // ---- Ausführungsfreigabe (ADR-AGENT-006) -------------------------------------------------------------------------------------------
  setGrant(validUntilMs) { this.db.run('INSERT INTO grant_state (id, valid_until_ms, confirmed_ms) VALUES (1,?,?) ON CONFLICT(id) DO UPDATE SET valid_until_ms = excluded.valid_until_ms, confirmed_ms = excluded.confirmed_ms', validUntilMs, this.now()); }
  grant() { return this.db.get('SELECT valid_until_ms AS validUntil, confirmed_ms AS confirmed FROM grant_state WHERE id = 1') ?? null; }
  grantValid() { const g = this.grant(); return !!g && this.now() < g.validUntil; }

  // ---- Start: unterbrochene Läufe wiederherstellen (ADR-AGENT-005 Nr. 7) ------------------------------------------------------------
  recover() {
    const t = this.now(); let n = 0;
    for (const r of this.db.all('SELECT * FROM runs WHERE state = \'running\'')) {
      n++;
      if (r.attempts < r.max_attempts) this.db.run('UPDATE runs SET state = \'retry_wait\', error_code = \'interrupted\', available_ms = ? WHERE id = ?', t, r.id);
      else this.#finish(r, 'failed', 'interrupted');
    }
    return n;
  }

  #event(r, type, extra = {}) {
    this.outbox.enqueue({ kind: 'event', agentKey: r.agent_key, runKey: r.run_key, dedupe: `event:${type}:${r.agent_key}:${r.run_key}:${extra.attempt ?? ''}`, payload: { type, agent_key: r.agent_key, config_version: r.config_version, trigger: r.trigger, window_utc: r.window_ms ? iso(r.window_ms) : null, trigger_id: r.trigger_id, at: iso(this.now()), ...extra } });
  }
  #finish(r, state, code) {
    const ok = this.db.run('UPDATE runs SET state = ?, error_code = ?, finished_ms = ? WHERE id = ? AND state IN (\'running\',\'retry_wait\',\'scheduled\')', state, code, this.now(), r.id).changes === 1;
    if (ok && state !== 'succeeded') this.#event(r, state === 'failed' ? 'run_failed' : state === 'cancelled' ? 'run_cancelled' : 'run_skipped', { code, attempts: r.attempts });
    return ok;
  }
  #createRun(agentKey, version, def, trigger, windowMs, triggerId, state = 'scheduled', code = null) {
    const key = sha(`blogsite-run/1\n${agentKey}\n${version}\n${windowMs ? iso(windowMs) : 'manual:' + triggerId}`);
    const r = this.db.run('INSERT OR IGNORE INTO runs (agent_key, run_key, config_version, trigger, window_ms, trigger_id, state, max_attempts, available_ms, error_code, finished_ms, created_ms) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
      agentKey, key, version, trigger, windowMs ?? null, triggerId ?? null, state, def.maxAttempts, this.now(), code, state === 'skipped' ? this.now() : null, this.now());
    return r.changes ? Number(r.lastInsertRowid) : null;
  }

  /** Manueller Lauf (Oberfläche oder Befehl `run_now`). @returns {{ok:boolean, id?:number, code?:string}} */
  runNow(agentKey, triggerId, trigger = 'manual') {
    const a = this.repo.get(agentKey);
    if (!a) return { ok: false, code: 'unknown_agent' };
    if (a.paused) return { ok: false, code: 'paused' };
    const h = health(a.def); if (h.state !== 'ok') return { ok: false, code: 'setup_required', issues: h.issues };
    const id = this.#createRun(agentKey, a.version, a.def, trigger, null, triggerId);
    return id ? { ok: true, id } : { ok: false, code: 'duplicate' };
  }

  /** Bricht Läufe eines Agenten ab (laufend: Abbruchsignal; wartend: sofort). */
  cancel(agentKey, runId = null) {
    let n = 0;
    for (const r of this.db.all('SELECT * FROM runs WHERE agent_key = ? AND state IN (\'scheduled\',\'retry_wait\',\'running\')' + (runId ? ' AND id = ?' : ''), ...(runId ? [agentKey, runId] : [agentKey]))) {
      const act = this.active.get(r.id);
      if (act) act.ac.abort(Object.assign(new Error('cancelled'), { code: 'cancelled' }));
      if (this.#finish(r, 'cancelled', 'cancelled')) n++;
    }
    return n;
  }

  // ---- Zeitplan auswerten: erzeugt höchstens ein Fenster je Agent (ADR-AGENT-003 Nr. 5) ----------------------------------------------
  step() {
    const t = this.now(); let created = 0, skipped = 0;
    this.lastStep = t;
    for (const a of this.repo.list()) {
      const s = a.def.schedule;
      if (a.paused || !['interval', 'daily', 'weekly', 'cron'].includes(s.kind)) continue;
      if (health(a.def).state !== 'ok') continue; // Einrichtung erforderlich: keine Fenster, keine Wiederholungsläufe, keine Kosten
      const w = latestFire(s, t);
      if (w === null) continue;
      const st = this.db.get('SELECT last_window_ms AS w FROM schedule_state WHERE agent_key = ?', a.id);
      if (!st) { this.db.run('INSERT INTO schedule_state (agent_key, last_window_ms, evaluated_ms) VALUES (?,?,?)', a.id, w, t); continue; } // neue Definition: kein Rückwirken auf frühere Fenster
      if (w <= st.w) continue;
      this.db.tx(() => {
        this.db.run('UPDATE schedule_state SET last_window_ms = ?, evaluated_ms = ? WHERE agent_key = ?', w, t, a.id);
        if (t - w > Math.max(a.def.catchupMinutes * MIN, ON_TIME_MS)) { if (this.#createRun(a.id, a.version, a.def, 'schedule', w, null, 'skipped', 'missed')) skipped++; }
        else if (this.#createRun(a.id, a.version, a.def, 'schedule', w, null)) created++;
      });
    }
    return { created, skipped };
  }

  // ---- Läufe starten ---------------------------------------------------------------------------------------------------------------
  pump() {
    const t = this.now(); let started = 0; this.reason = null;
    const rows = this.db.all('SELECT * FROM runs WHERE state IN (\'scheduled\',\'retry_wait\') AND available_ms <= ? ORDER BY id', t);
    for (const r of rows) {
      const a = this.repo.get(r.agent_key); const def = this.repo.version(r.agent_key, r.config_version);
      if (!a || !def) { this.#finish(r, 'cancelled', 'agent_removed'); continue; }
      if (a.paused) { this.reason = 'paused'; continue; }
      if (r.trigger === 'schedule' && r.window_ms && t - r.window_ms > Math.max(def.catchupMinutes * MIN, ON_TIME_MS)) { this.#finish(r, 'skipped', 'missed'); continue; }
      const running = this.db.get('SELECT COUNT(*) AS n FROM runs WHERE agent_key = ? AND state = \'running\'', r.agent_key).n;
      if (running >= def.concurrency) continue;
      if (isPaid(def) && !this.grantValid()) { this.reason = 'grant_expired'; continue; } // keine neuen kostenpflichtigen Läufe ohne gültige Freigabe
      if (this.outbox.full()) { this.reason = 'outbox_full'; continue; }
      if (isPaid(def) && def.maxCostEurPerDay > 0 && this.#spentToday(r.agent_key, def) >= def.maxCostEurPerDay * 100) { this.#finish(r, 'failed', 'budget_day'); continue; }
      const ok = this.db.tx(() => {
        const c = this.db.run('UPDATE runs SET state = \'running\', attempts = attempts + 1, started_ms = ?, error_code = NULL WHERE id = ? AND state IN (\'scheduled\',\'retry_wait\')', t, r.id).changes === 1;
        if (c) this.#event({ ...r, attempts: r.attempts + 1 }, 'run_started', { attempt: r.attempts + 1 });
        return c;
      });
      if (!ok) continue;
      started++;
      const ac = new AbortController();
      this.active.set(r.id, { ac, promise: this.#execute({ ...r, attempts: r.attempts + 1 }, def, ac) });
    }
    return started;
  }
  /** Kosten heute (UTC-Tag); unbekannte Kosten zählen konservativ mit dem Höchstwert je Lauf. */
  #spentToday(agentKey, def) {
    const day = Math.floor(this.now() / 86_400_000) * 86_400_000;
    return this.db.get('SELECT COALESCE(SUM(COALESCE(cost_cents, ?)),0) AS c FROM runs WHERE agent_key = ? AND started_ms >= ? AND state IN (\'running\',\'succeeded\',\'failed\')', Math.round(def.maxCostEur * 100), agentKey, day).c;
  }

  /** Kurze, nicht rückführbare Laufkennung für das Protokoll (der Laufschlüssel selbst wird nicht geschrieben). */
  #rid(k) { return createHash('sha256').update(String(k)).digest('hex').slice(0, 8); }

  async #execute(r, def, ac) {
    const lg = this.logger, t0 = this.now(), rk = this.#rid(r.run_key);
    lg?.info('run.start', { agent: r.agent_key, run: rk, trigger: r.trigger, attempt: r.attempts, waitMs: Math.max(0, t0 - (r.available_ms ?? t0)) });
    const timer = setTimeout(() => ac.abort(Object.assign(new Error('timeout'), { code: 'provider_timeout', retryable: true })), def.maxRuntimeSeconds * 1000);
    try {
      const jobPlain = String(r.trigger_id ?? '').startsWith('job-') && this.db.get('SELECT delivery FROM job_inbox WHERE job_id = ?', String(r.trigger_id).slice(4))?.delivery === 'plain'; // ADR-CONNECT-013
      const plain = jobPlain || def.delivery === 'plain'; // Komponente liefert Klartext (ADR-CONNECT-015), nur wenn die Zentrale es so konfiguriert hat
      if (!plain && !def.recipients?.length) throw nonRetry('no_recipients');
      const out = await this.runAdapter(def, r, ac.signal);
      if (ac.signal.aborted) throw ac.signal.reason;
      if (typeof out?.text !== 'string' || !out.text.trim()) throw Object.assign(nonRetry('invalid_output'), { hint: 'antwort_leer' });
      const cost = Number.isInteger(out.costCents) && out.costCents >= 0 ? out.costCents : null;
      if (def.maxCostEur > 0 && cost !== null && cost > Math.round(def.maxCostEur * 100)) throw nonRetry('budget_exceeded');
      const te = this.now();
      const cipher = plain ? Buffer.from(out.text, 'utf8') : await this.encrypt(def.recipients, out.text);
      const payload = { agent_key: r.agent_key, config_version: r.config_version, trigger: r.trigger, window_utc: r.window_ms ? iso(r.window_ms) : null, trigger_id: r.trigger_id, [plain ? 'plaintext_b64' : 'ciphertext_b64']: b64(cipher), cipher_sha256: createHash('sha256').update(cipher).digest('hex'), cost_cents: cost, ...(out.aiMode ? { ai_mode: out.aiMode, tokens_est: out.tokensEst ?? null, context_items: out.contextItems ?? null, ...(Number.isInteger(out.usage?.inTokens) && Number.isInteger(out.usage?.outTokens) ? { tokens_in: out.usage.inTokens, tokens_out: out.usage.outTokens, out_limit: Number.isInteger(out.usage.maxTokens) ? out.usage.maxTokens : null } : {}) } : {}), provider_run_id: out.providerRunId ?? null, finished_at: iso(this.now()) };
      lg?.info('run.end', { agent: r.agent_key, run: rk, state: 'succeeded', ms: this.now() - t0, encryptMs: this.now() - te, costKnown: cost !== null, ...(cost !== null ? { costCents: cost } : {}), bytes: out.text.length, ...(out.usage ? { inTokens: out.usage.inTokens ?? 0, outTokens: out.usage.outTokens ?? 0, reasoningTokens: out.usage.reasoningTokens ?? 0, cachedTokens: out.usage.cachedTokens ?? 0, attempts: out.usage.attempts ?? 1, outLimit: out.usage.maxTokens ?? 0 } : {}), ...(out.tokensEst ? { tokensEst: out.tokensEst } : {}) });
      this.db.tx(() => { // Ergebnis und Laufstatus atomar: erst gespeichert, dann „fertig“
        if (this.db.run('UPDATE runs SET state = \'succeeded\', finished_ms = ?, cost_cents = CASE WHEN ? IS NULL THEN NULL ELSE COALESCE(cost_cents, 0) + ? END, transfer = \'pending\', error_code = NULL WHERE id = ? AND state = \'running\'', this.now(), cost, cost, r.id).changes !== 1) throw Object.assign(new Error('cancelled'), { code: 'cancelled' });
        this.outbox.enqueue({ kind: 'result', agentKey: r.agent_key, runKey: r.run_key, dedupe: `result:${r.agent_key}:${r.run_key}`, payload });
      });
    } catch (e) {
      if (e.code === 'cancelled') return; // bereits als abgebrochen gebucht
      const reason = ac.signal.aborted && ac.signal.reason ? ac.signal.reason : e;
      const code = typeof reason.code === 'string' ? reason.code.slice(0, 40) : 'runner_error';
      const why = typeof reason.hint === 'string' ? reason.hint : (reason instanceof TypeError || reason instanceof RangeError || reason instanceof ReferenceError ? 'programmfehler_' + reason.name : null); // Programmfehler sichtbar machen (nur der Typ, nie Inhalt)
      if (typeof why === 'string' && /^[a-z_:A-Z]{1,60}$/.test(why)) this.log(`Lauf ${r.agent_key} fehlgeschlagen: ${code} (Ursache: ${why}, Versuch ${r.attempts}/${r.max_attempts})`);
      lg?.info('run.end', { agent: r.agent_key, run: rk, state: 'error', ms: this.now() - t0, code, why: typeof reason.hint === 'string' ? reason.hint : 'none', attempt: r.attempts, retry: reason.retryable === true, costKnown: Number.isInteger(reason.usage?.costCents), inTokens: reason.usage?.inTokens ?? 0, outTokens: reason.usage?.outTokens ?? 0 });
      const spent = Number.isInteger(reason.usage?.costCents) && reason.usage.costCents >= 0 ? reason.usage.costCents : null; // Verbrauch fehlgeschlagener Versuche (ADR-AI-008) bleibt in den Kosten des Laufs
      if (spent !== null) this.db.run('UPDATE runs SET cost_cents = COALESCE(cost_cents, 0) + ? WHERE id = ?', spent, r.id);
      const retryable = reason.retryable === true || (reason.retryable === undefined && code === 'runner_error');
      const cur = this.db.get('SELECT * FROM runs WHERE id = ?', r.id);
      if (cur?.state !== 'running') return;
      if (code === 'batch_pending') { // Batch läuft beim Anbieter: warten, ohne einen Versuch zu verbrauchen (ADR-AI-006)
        this.db.run('UPDATE runs SET state = \'retry_wait\', error_code = \'batch_pending\', attempts = MAX(attempts - 1, 0), available_ms = ? WHERE id = ? AND state = \'running\'', this.now() + Math.max(60_000, Number.isFinite(reason.retryAfter) ? reason.retryAfter * 1000 : 300_000), r.id);
      } else if (retryable && cur.attempts < cur.max_attempts) {
        const wait = Math.max(backoffMs(cur.attempts, this.rand), Number.isFinite(reason.retryAfter) ? reason.retryAfter * 1000 : 0);
        this.db.run('UPDATE runs SET state = \'retry_wait\', error_code = ?, available_ms = ? WHERE id = ? AND state = \'running\'', code, this.now() + wait, r.id);
      } else this.#finish(cur, 'failed', code);
    } finally { clearTimeout(timer); this.active.delete(r.id); }
  }

  /** Ein Takt: Zeitplan auswerten, Läufe starten. */
  tick() { const s = this.step(); const started = this.pump(); return { ...s, started }; }
  async idle() { await Promise.allSettled([...this.active.values()].map((x) => x.promise)); }

  /** Gemeldete Laufzeitsicht je Agent (ADR-CONNECT-009): nur Tatsachen; nächster Lauf nur bei aktivem Zeitplan. */
  snapshot() {
    const t = this.now();
    return this.repo.list().map((a) => {
      const q = (sql, ...p) => this.db.get(sql, a.id, ...p);
      const s = a.def.schedule, timed = ['interval', 'daily', 'weekly', 'cron'].includes(s.kind);
      const last = (st) => q('SELECT MAX(finished_ms) AS t FROM runs WHERE agent_key = ? AND state = ?', st).t;
      // letzter Fehler nur, wenn er neuer ist als der letzte Erfolg (ein späterer erfolgreicher Lauf löst die Störung)
      const err = q('SELECT error_code AS c FROM runs WHERE agent_key = ? AND state = \'failed\' AND id > COALESCE((SELECT MAX(id) FROM runs WHERE agent_key = ? AND state = \'succeeded\'), 0) ORDER BY id DESC LIMIT 1', a.id);
      return { key: a.id, version: a.version, paused: a.paused, schedule: s.kind, provider: a.def.provider, model: a.def.model ?? null,
        next_run_utc: timed && !a.paused ? iso(nextFire(s, t)) : null, last_started_utc: q('SELECT MAX(started_ms) AS t FROM runs WHERE agent_key = ?').t ? iso(q('SELECT MAX(started_ms) AS t FROM runs WHERE agent_key = ?').t) : null,
        last_success_utc: last('succeeded') ? iso(last('succeeded')) : null, last_error: err?.c ?? null, running: q('SELECT COUNT(*) AS n FROM runs WHERE agent_key = ? AND state = \'running\'').n,
        pending_transfers: q('SELECT COUNT(*) AS n FROM runs WHERE agent_key = ? AND transfer IN (\'pending\',\'failed\')').n };
    });
  }
}
