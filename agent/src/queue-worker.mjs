// Queue-Worker der Runtime (ADR-CONNECT-012, ADR-INFRA-008): holt Aufträge aus Azure Queue Storage, ruft Nutzdaten über die signierte
// Connect-Schnittstelle ab und führt nur freigegebene Operationen aus (Allowlist). Queue-Zugriff ist keine Berechtigung: Ablauf,
// Mitgliedschaft (Server) und lokale Komponente werden zusätzlich geprüft. Nachricht wird erst nach bestätigter Ergebnisübertragung gelöscht.
const OPS = new Set(['probe.ping', 'article.draft.request', 'article.revise.request', 'article.review.request']);
const JOB = /^[0-9A-Z]{26}$/;
const MAX_ACTIVE = 2;

export class QueueWorker {
  /** @param {{db, central, sched, repo, api:(p:string,b:object)=>Promise<{status:number,body:any}>, queueFor:()=>Promise<any>|any, now?:()=>number, log?:(m:string)=>void, maxDequeue?:number, visibilitySec?:number, random?:()=>number}} o */
  constructor({ db, central, sched, repo, api, queueFor, now = Date.now, log = () => {}, maxDequeue = 5, visibilitySec = 120, random = Math.random }) {
    Object.assign(this, { db, central, sched, repo, api, queueFor, now, log, maxDequeue, visibilitySec, random });
    this.active = new Map(); this.nextPollMs = 0; this.idleMs = 2000; this.errorCount = 0; this.state = 'idle'; this.lastError = null; this.lastPollMs = null; this.lastAuthOk = null;
  }
  /** Ereignis festhalten (lokal, begrenzt auf die letzten 200; nie Nachrichteninhalt) und ins Log schreiben. */
  #ev(kind, detail = '', jobId = null) {
    this.log(`queue: ${kind}${detail ? ' ' + detail : ''}${jobId ? ' ' + jobId.slice(0, 10) : ''}`);
    try { this.db.run('INSERT INTO queue_events (at_ms, kind, detail, job_id) VALUES (?,?,?,?)', this.now(), kind, String(detail).slice(0, 120), jobId); this.db.run('DELETE FROM queue_events WHERE id <= (SELECT MAX(id) FROM queue_events) - 200'); } catch { /* Protokoll ist nachrangig */ }
  }
  status() { return { state: this.state, lastError: this.lastError, lastPollMs: this.lastPollMs, lastAuthOk: this.lastAuthOk, active: this.active.size }; }

  async tick() {
    const az = this.central.azureConfig?.();
    if (!az?.queue) { this.state = 'unconfigured'; return 0; }
    if (!az.client_id) { this.state = 'no_identity'; return 0; }
    const q = await this.queueFor(az); // null, wenn Zertifikat fehlt
    if (!q) { this.state = 'no_certificate'; return 0; }
    await this.#maintain(q);
    if (this.now() < this.nextPollMs || this.active.size >= MAX_ACTIVE) return 0;
    let msgs;
    const before = this.state;
    try { msgs = await q.receive(MAX_ACTIVE - this.active.size, this.visibilitySec); this.lastAuthOk = this.now(); this.errorCount = 0; this.state = 'polling'; this.lastError = null; if (before !== 'polling') this.#ev('poll_ok', 'Anmeldung bei Azure und Abfrage erfolgreich'); }
    catch (e) {
      this.errorCount++; this.lastError = e.code ?? 'error'; this.state = 'error'; if (this.errorCount <= 1 || this.errorCount % 10 === 0) this.#ev('poll_error', `${this.lastError}${e.status ? ', HTTP ' + e.status : ''}`);
      this.nextPollMs = this.now() + Math.min(300_000, 2000 * 2 ** Math.min(this.errorCount, 8)) * (0.75 + this.random() * 0.5); // Backoff mit Jitter
      return 0;
    }
    this.lastPollMs = this.now();
    if (!msgs.length) { this.idleMs = Math.min(60_000, Math.round(this.idleMs * 1.7)); this.nextPollMs = this.now() + this.idleMs; return 0; } // adaptives Polling im Leerlauf
    this.idleMs = 2000; this.nextPollMs = 0;
    this.#ev('received', `${msgs.length} Nachricht(en)`);
    for (const m of msgs) await this.#handle(q, m);
    return msgs.length;
  }

  async #report(jobId, state, code) {
    try { const r = await this.api('/api/connect/agent/jobs', { op: 'report', jobId, state, ...(code ? { code } : {}) }); return r.status === 200; } catch { return false; }
  }
  #setInbox(jobId, state, code = null) { if (['done', 'failed', 'poison'].includes(state)) this.#ev('job_' + state, code ?? '', jobId); this.db.run('UPDATE job_inbox SET state = ?, code = ?, updated_ms = ? WHERE job_id = ?', state, code, this.now(), jobId); }

  async #handle(q, m) {
    let j; try { j = JSON.parse(m.text); } catch { j = null; }
    if (!j || j.v !== 1 || !JOB.test(j.jobId ?? '') || !OPS.has(j.op)) { await q.remove(m.id, m.receipt); this.#ev('discarded', !j ? 'kein gültiges Format' : j.v !== 1 ? 'unbekannte Version' : !JOB.test(j.jobId ?? '') ? 'ungültige Auftrags-ID' : 'Operation nicht erlaubt'); return; }
    this.#ev('job', j.op, j.jobId);
    const known = this.db.get('SELECT * FROM job_inbox WHERE job_id = ?', j.jobId);
    if (known && ['done', 'failed', 'poison'].includes(known.state)) { await q.remove(m.id, m.receipt); return; } // At-least-once: Duplikat
    if (this.active.has(j.jobId)) { this.active.get(j.jobId).msg = m; return; }
    if (!Number.isInteger(j.exp) || j.exp * 1000 <= this.now()) { this.#ensureInbox(j); this.#setInbox(j.jobId, 'failed', 'expired'); await this.#report(j.jobId, 'failed', 'expired'); await q.remove(m.id, m.receipt); return; }
    if (m.dequeueCount > this.maxDequeue) { this.#ensureInbox(j); this.#setInbox(j.jobId, 'poison', 'max_dequeue'); await this.#report(j.jobId, 'poison', 'max_dequeue'); await q.remove(m.id, m.receipt); return; }
    let r; try { r = await this.api('/api/connect/agent/jobs', { op: 'claim', jobId: j.jobId }); } catch { return; } // später erneut (Nachricht wird wieder sichtbar)
    if (r.status === 404) { this.#ensureInbox(j); this.#setInbox(j.jobId, 'failed', 'gone'); await q.remove(m.id, m.receipt); return; }
    if (r.status !== 200 || !OPS.has(r.body?.op) || r.body.op !== j.op) return;
    this.#ensureInbox(j, JSON.stringify(r.body.payload ?? {}).slice(0, 190000), r.body.delivery === 'plain' && j.op !== 'probe.ping' ? 'plain' : 'encrypted');
    if (j.op === 'probe.ping') {
      if (await this.#report(j.jobId, 'done', 'pong')) { this.#setInbox(j.jobId, 'done', 'pong'); await q.remove(m.id, m.receipt); }
      return;
    }
    const key = r.body.component;
    if (!key || !this.repo.get(key)) { this.#setInbox(j.jobId, 'failed', 'unknown_component'); await this.#report(j.jobId, 'failed', 'unknown_component'); await q.remove(m.id, m.receipt); return; }
    const run = this.sched.runNow(key, 'job-' + j.jobId, 'command');
    if (!run.ok && run.code !== 'duplicate') { this.#setInbox(j.jobId, 'failed', String(run.code).slice(0, 30)); await this.#report(j.jobId, 'failed', String(run.code).slice(0, 30)); await q.remove(m.id, m.receipt); return; }
    this.#setInbox(j.jobId, 'running'); await this.#report(j.jobId, 'running');
    this.active.set(j.jobId, { msg: m, key, extendedMs: this.now() });
    this.sched.pump?.();
  }
  #ensureInbox(j, input = '{}', delivery = 'encrypted') { this.db.run('INSERT OR IGNORE INTO job_inbox (job_id, op, state, input, received_ms, updated_ms, delivery) VALUES (?,?,?,?,?,?,?)', j.jobId, j.op, 'received', input, this.now(), this.now(), delivery); if (input !== '{}') this.db.run('UPDATE job_inbox SET input = ?, delivery = ? WHERE job_id = ?', input, delivery, j.jobId); }

  /** Sichtbarkeit verlängern und abgeschlossene Läufe quittieren. */
  async #maintain(q) {
    for (const [jobId, a] of [...this.active]) {
      const run = this.db.get('SELECT state, transfer, error_code FROM runs WHERE trigger_id = ? ORDER BY id DESC', 'job-' + jobId);
      const finished = run && ['succeeded', 'failed', 'cancelled'].includes(run.state);
      if (finished && run.state === 'succeeded' && run.transfer !== 'delivered') { // Ergebnis noch nicht übertragen: Nachricht behalten
        await this.#extend(q, jobId, a); continue;
      }
      if (finished) {
        const ok = run.state === 'succeeded';
        if (ok) await this.#report(jobId, 'result_received');
        if (await this.#report(jobId, ok ? 'done' : 'failed', ok ? null : (run.error_code ?? 'run_failed').slice(0, 40))) {
          this.#setInbox(jobId, ok ? 'done' : 'failed', ok ? null : run.error_code);
          await q.remove(a.msg.id, a.msg.receipt); this.active.delete(jobId);
        }
        continue;
      }
      await this.#extend(q, jobId, a);
    }
  }
  async #extend(q, jobId, a) {
    if (this.now() - a.extendedMs < (this.visibilitySec * 1000) / 2) return;
    try { a.msg.receipt = await q.extend(a.msg.id, a.msg.receipt, this.visibilitySec); a.extendedMs = this.now(); } catch (e) { this.log('queue: Verlängerung fehlgeschlagen ' + (e.code ?? '')); }
  }
}
