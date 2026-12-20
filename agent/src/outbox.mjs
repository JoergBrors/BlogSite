// Persistente Outbox (ADR-AGENT-004): erst dauerhaft speichern, dann senden; „übertragen“ gilt erst nach Empfangsbestätigung des Servers.
const MIN = 60_000, DAY = 86_400_000;
export const MAX_RESULT_BYTES = 8 * 1024 * 1024;

/** Exponentielles Backoff mit Jitter: 30 s · 2^(n-1), Deckel 1 h, ±25 %. */
export function backoffMs(attempt, rand = Math.random) { return Math.round(Math.min(3_600_000, 30_000 * 2 ** Math.max(0, attempt - 1)) * (0.75 + rand() * 0.5)); }

export class Outbox {
  constructor({ db, now = Date.now, rand = Math.random, maxBytes = 200 * 1024 * 1024, keepDeliveredMs = 7 * DAY, keepPendingMs = 30 * DAY }) { Object.assign(this, { db, now, rand, maxBytes, keepDeliveredMs, keepPendingMs }); }

  /** Idempotent über `dedupe`. @returns {number|null} Zeilen-ID, null wenn schon vorhanden. */
  enqueue({ kind, agentKey, runKey = null, dedupe, payload }) {
    const body = typeof payload === 'string' ? payload : JSON.stringify(payload);
    const bytes = Buffer.byteLength(body);
    if (kind === 'result' && bytes > MAX_RESULT_BYTES * 1.4) throw Object.assign(new Error('Ergebnis zu groß'), { code: 'result_too_large' });
    const r = this.db.run('INSERT OR IGNORE INTO outbox (dedupe, kind, agent_key, run_key, payload, bytes, state, next_ms, created_ms) VALUES (?,?,?,?,?,?,\'pending\',?,?)', dedupe, kind, agentKey, runKey, body, bytes, this.now(), this.now());
    return r.changes ? Number(r.lastInsertRowid) : null;
  }
  usedBytes() { return this.db.get('SELECT COALESCE(SUM(bytes),0) AS n FROM outbox WHERE state != \'delivered\'').n; }
  full() { return this.usedBytes() >= this.maxBytes; }
  due(limit = 20) { return this.db.all('SELECT * FROM outbox WHERE state = \'pending\' AND next_ms <= ? ORDER BY id LIMIT ?', this.now(), limit); }
  stats() {
    const c = (s) => this.db.get('SELECT COUNT(*) AS n FROM outbox WHERE state = ?', s).n;
    const old = this.db.get('SELECT MIN(created_ms) AS t FROM outbox WHERE state = \'pending\'').t;
    return { pending: c('pending'), failed: c('failed'), delivered: c('delivered'), oldestPendingMs: old ?? null, bytes: this.usedBytes() };
  }
  list(state, limit = 50) { return this.db.all('SELECT id, kind, agent_key, run_key, state, attempts, next_ms, last_error, created_ms, bytes FROM outbox WHERE state = ? ORDER BY id DESC LIMIT ?', state, limit); }

  #markTransfer(item, transfer) { if (item.kind === 'result' && item.run_key) this.db.run('UPDATE runs SET transfer = ? WHERE agent_key = ? AND run_key = ?', transfer, item.agent_key, item.run_key); }

  /**
   * Sendet fällige Einträge nacheinander. send(item, payloadObject) → {status, body, retryAfter?}; wirft bei Netzwerkfehlern.
   * @returns {Promise<{sent:number, delivered:number, revoked:boolean}>}
   */
  async pump(send, limit = 20) {
    let sent = 0, delivered = 0;
    for (const item of this.due(limit)) {
      const attempts = item.attempts + 1; sent++;
      let res;
      try { res = await send(item, JSON.parse(item.payload)); } catch { res = { status: 0 }; }
      const st = res.status;
      if ((st === 200 || st === 201) && res.body?.stored === true) {
        this.db.tx(() => { this.db.run('UPDATE outbox SET state = \'delivered\', attempts = ?, receipt = ?, delivered_ms = ?, last_error = NULL, payload = CASE kind WHEN \'result\' THEN \'{}\' ELSE payload END WHERE id = ?', attempts, String(res.body.receipt ?? '').slice(0, 80), this.now(), item.id); this.#markTransfer(item, 'delivered'); });
        delivered++; continue;
      }
      if (st === 401 || st === 403) return { sent, delivered, revoked: true }; // Widerruf/Sperre: nichts mehr senden; Eintrag bleibt erhalten
      const final = (st >= 400 && st < 500 && ![408, 429].includes(st)); // 409 (Konflikt) und übrige 4xx sind endgültig
      if (final) { this.db.tx(() => { this.db.run('UPDATE outbox SET state = \'failed\', attempts = ?, last_error = ? WHERE id = ?', attempts, `http_${st}${res.body?.error ? ':' + String(res.body.error).slice(0, 30) : ''}`, item.id); this.#markTransfer(item, 'failed'); }); continue; }
      const wait = Math.max(backoffMs(attempts, this.rand), st === 429 && Number.isFinite(res.retryAfter) ? res.retryAfter * 1000 : 0);
      this.db.run('UPDATE outbox SET attempts = ?, next_ms = ?, last_error = ? WHERE id = ?', attempts, this.now() + wait, st === 0 ? 'network' : `http_${st}`, item.id);
    }
    return { sent, delivered, revoked: false };
  }
  /** Manuelle Wiederholung eines fehlgeschlagenen Eintrags. */
  retry(id) { return this.db.tx(() => { const r = this.db.run('UPDATE outbox SET state = \'pending\', next_ms = ?, last_error = NULL WHERE id = ? AND state = \'failed\' AND payload != \'{}\'', this.now(), id); if (r.changes) { const it = this.db.get('SELECT * FROM outbox WHERE id = ?', id); this.#markTransfer(it, 'pending'); } return r.changes === 1; }); }
  /** Aufbewahrungsfristen: Übertragenes nach 7 Tagen löschen, zu altes Unübertragenes als fehlgeschlagen kennzeichnen und freigeben. */
  purge() {
    const t = this.now();
    this.db.run('DELETE FROM outbox WHERE state = \'delivered\' AND delivered_ms < ?', t - this.keepDeliveredMs);
    return this.db.run('UPDATE outbox SET state = \'failed\', last_error = \'retention\', payload = \'{}\', bytes = 2 WHERE state = \'pending\' AND created_ms < ?', t - this.keepPendingMs).changes;
  }
}
