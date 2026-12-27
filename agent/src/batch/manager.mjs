// Batch-Verwaltung (ADR-AI-003): idempotent, neustartsicher, Zustandsfolge persistent. Der Provider ist eine Schnittstelle
// { submit(payload) → {batchId}, poll(batchId) → {state:'in_progress'|'completed'|'failed'|'expired', result?} }.
import { createHash } from 'node:crypto';

const NEXT = { prepared: ['submitted', 'failed', 'cancelled'], submitted: ['in_progress', 'completed', 'failed', 'expired', 'cancelled'], in_progress: ['completed', 'failed', 'expired', 'cancelled'], completed: [], failed: [], expired: [], cancelled: [] };

export class BatchManager {
  constructor({ db, now = Date.now }) { Object.assign(this, { db, now }); }

  #set(id, state, extra = {}) {
    const row = this.db.get('SELECT state FROM batches WHERE id = ?', id);
    if (!row || !NEXT[row.state].includes(state)) throw Object.assign(new Error('batch_transition'), { code: 'batch_transition' });
    this.db.run('UPDATE batches SET state = ?, provider_batch_id = COALESCE(?, provider_batch_id), result = COALESCE(?, result), error_code = ?, updated_ms = ? WHERE id = ?', state, extra.batchId ?? null, extra.result ?? null, extra.error ?? null, this.now(), id);
  }

  /** Legt den Batch an (Evidence-Snapshot gespeichert) oder liefert den vorhandenen; ein Neustart erzeugt nie einen zweiten. */
  prepare({ agentKey, provider, idemKey, snapshot, payload }) {
    const sha = createHash('sha256').update(JSON.stringify(payload)).digest('hex');
    const ex = this.db.get('SELECT * FROM batches WHERE idem_key = ?', idemKey);
    if (ex) return ex;
    this.db.run('INSERT INTO batches (idem_key, agent_key, provider, state, payload_sha256, snapshot, created_ms, updated_ms) VALUES (?,?,?,?,?,?,?,?)', idemKey, agentKey, provider, 'prepared', sha, JSON.stringify(snapshot).slice(0, 500_000), this.now(), this.now());
    return this.db.get('SELECT * FROM batches WHERE idem_key = ?', idemKey);
  }

  /** Abschicken nur im Zustand prepared; hat der Provider schon eine ID (z. B. Absturz nach submit), wird nie erneut abgeschickt. */
  async submit(id, provider, payload) {
    const b = this.db.get('SELECT * FROM batches WHERE id = ?', id);
    if (b.provider_batch_id || b.state !== 'prepared') return b;
    try { const r = await provider.submit(payload); this.#set(id, 'submitted', { batchId: String(r.batchId).slice(0, 120) }); } catch (e) { this.#set(id, 'failed', { error: e.code ?? 'submit_failed' }); }
    return this.db.get('SELECT * FROM batches WHERE id = ?', id);
  }

  /** Abgleich nach Neustart/Intervall: offene Batches beim Provider erfragen. */
  async reconcile(provider, name = null) {
    const open = this.db.all("SELECT * FROM batches WHERE state IN ('submitted','in_progress') AND provider_batch_id IS NOT NULL").filter((b) => !name || b.provider === name);
    let changed = 0;
    for (const b of open) {
      let r; try { r = await provider.poll(b.provider_batch_id); } catch { continue; } // Provider kurz nicht erreichbar: später erneut
      if (r.state === 'in_progress' && b.state === 'submitted') { this.#set(b.id, 'in_progress'); changed++; }
      else if (['completed', 'failed', 'expired'].includes(r.state)) { this.#set(b.id, r.state, { result: r.result ? String(r.result).slice(0, 500_000) : null, error: r.state === 'completed' ? null : r.state }); changed++; }
    }
    return changed;
  }

  /** Verwirft einen nie abgeschickten, fehlgeschlagenen Batch (z. B. Provider kurz nicht erreichbar), damit ein Wiederholungslauf neu abschicken kann. */
  discard(idemKey) { this.db.run("DELETE FROM batches WHERE idem_key = ? AND provider_batch_id IS NULL AND state = 'failed'", idemKey); }

  get(idemKey) { return this.db.get('SELECT * FROM batches WHERE idem_key = ?', idemKey) ?? null; }
}

/** Testprovider: kein Netzwerk, zählt Aufrufe. */
export class MockBatchProvider {
  constructor() { this.submits = 0; this.jobs = new Map(); }
  async submit(payload) { this.submits++; const id = `mock-${this.submits}`; this.jobs.set(id, { state: 'in_progress', payload }); return { batchId: id }; }
  async poll(id) { const j = this.jobs.get(id); if (!j) return { state: 'expired' }; return j.state === 'completed' ? { state: 'completed', result: j.result } : { state: j.state }; }
  finish(id, result) { Object.assign(this.jobs.get(id), { state: 'completed', result }); }
}
