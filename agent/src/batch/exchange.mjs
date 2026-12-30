// Austausch über die Batch-Schnittstelle für einen Lauf (ADR-AI-006): erster Aufruf reicht ein, jeder weitere fragt ab.
// Solange das Ergebnis aussteht, wird `batch_pending` geworfen; der Scheduler plant den Lauf neu, ohne einen Versuch zu verbrauchen.
import { createHash } from 'node:crypto';

export const DISCOUNT = 0.5; // OpenAI-Dokumentation: Batch-Preis 50 % des Live-Preises (nur Preisfaktor, keine Garantie)
const pending = (retryAfter) => Object.assign(new Error('batch_pending'), { code: 'batch_pending', retryable: true, retryAfter });
const fail = (code, hint) => Object.assign(new Error(code), { code, retryable: false, hint });

export function createExchange({ manager, provider, name, idemKey: baseKey, agentKey, now = Date.now, trace = null }) {
  const tr = (ev, f) => { try { trace?.(ev, f); } catch { /* Messhaken darf nie stören */ } };
  return {
    discount: DISCOUNT,
    resubmit: true, // abgeschnittene Antwort darf als neue Anfrage (eigener Schlüssel je Stufe) mit höherem Limit wiederholt werden; dieselbe Stufe wird nie doppelt eingereicht
    async exchange(body, o = {}) {
      const attempt = Number.isInteger(o.attempt) && o.attempt > 0 ? o.attempt : 0;
      const idemKey = attempt > 0 ? `${baseKey}:a${attempt}` : baseKey;
      let b = manager.get(idemKey);
      tr('batch.state', { attempt, known: !!b, state: b?.state ?? 'none', ageMs: b ? now() - b.created_ms : 0 });
      if (!b) {
        const customId = 'r-' + createHash('sha256').update(idemKey).digest('hex').slice(0, 24);
        const payload = { customId, body };
        b = manager.prepare({ agentKey, provider: name, idemKey, snapshot: { model: String(body.model ?? '').slice(0, 80), at: now() }, payload });
        b = await manager.submit(b.id, provider, payload);
      } else if (b.state === 'submitted' || b.state === 'in_progress') {
        await manager.reconcile(provider, name);
        b = manager.get(idemKey);
      }
      tr('batch.after', { attempt, state: b.state, ageMs: now() - b.created_ms, submitted: !!b.provider_batch_id });
      if (b.state === 'completed') { try { return JSON.parse(b.result); } catch { throw fail('invalid_output', 'antwort_kein_json'); } }
      if (b.state === 'failed' && !b.provider_batch_id && /^(provider_timeout|provider_error)$/.test(b.error_code ?? '')) { const code = b.error_code; manager.discard(idemKey); throw Object.assign(new Error(code), { code, retryable: true }); }
      if (b.state === 'failed') throw fail(/^provider_auth$/.test(b.error_code ?? '') ? 'provider_auth' : 'provider_error', 'batch_failed');
      if (b.state === 'expired') throw fail('provider_error', 'batch_expired');
      if (b.state === 'cancelled') throw fail('cancelled', 'batch_cancelled');
      throw pending(now() - b.created_ms < 3_600_000 ? 300 : 1200); // in der ersten Stunde alle 5 Minuten, danach alle 20 Minuten
    },
  };
}
