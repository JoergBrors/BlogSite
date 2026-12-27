// Provider-Capability-Registry (ADR-AI-003): Batch-Unterstützung ist DATEN, keine Annahme. Nur geprüfte Einträge gelten als unterstützt.
// Für echte Provider ist noch nichts geprüft (keine Prüfung der aktuellen offiziellen Dokumentation in dieser Version) → 'unsupported'.
export const CAPABILITIES = Object.freeze({
  mock: { batch: 'supported', discount: false, verified: 'test-only' },
  direct: { batch: 'unsupported', discount: false, verified: null },
  anthropic: { batch: 'unsupported', discount: false, verified: null },
  openai: { batch: 'supported', discount: true, verified: 'OpenAI Batch API, Endpunkt /v1/responses, Fenster 24h (Dokumentation 2026-12-27); nur simuliert getestet' },
  google: { batch: 'unsupported', discount: false, verified: null },
  'azure-foundry': { batch: 'unsupported', discount: false, verified: null },
});

export const batchSupported = (provider, caps = CAPABILITIES) => caps[provider]?.batch === 'supported';

/**
 * Ausführungsentscheidung (ADR-AI-003): wirkt nur, wenn KI nötig ist.
 * live → live; batch_only → Batch oder Fehler batch_unsupported (nie stiller Live-Fallback);
 * batch_preferred/adaptive → Batch wenn unterstützt, sonst live (innerhalb der Kostengrenzen des Agents).
 */
export function decideExecution(mode, provider, caps = CAPABILITIES) {
  if (mode === 'live' || mode === 'no_ai') return { via: 'live' };
  if (batchSupported(provider, caps)) return { via: 'batch' };
  if (mode === 'batch_only') return { via: 'error', code: 'batch_unsupported' };
  return { via: 'live', note: 'batch_unsupported_fallback_live' };
}
