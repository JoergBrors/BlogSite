// Gemeinsame Bausteine für Provider-Adapter und den lokalen Agenten (agent/). Der frühere zentrale Abrufweg (claim/heartbeat/result) ist
// entfallen (ADR-AGENT-003): Läufe plant und startet der Agent selbst. Keine Klartexte verlassen den Prozess, nur age-Chiffrat.
import { Encrypter } from 'age-encryption';

const RECIPIENT = /^age1[02-9ac-hj-np-z]{58}$/;
export const MAX_OUTPUT = 1024 * 1024;

export class ProviderError extends Error {
  /** hint: festes, bereinigtes Ursachenkürzel für das Protokoll (nie Antwortinhalt, Schlüssel oder URLs). */
  constructor(code, retryable, retryAfter, hint) { super(code); this.code = code; this.retryable = retryable; this.retryAfter = retryAfter; this.hint = hint; }
}

/** sign(method, url, bodyString) liefert die Connect-Signaturheader (ADR-CONNECT-002). */
export function createApi({ baseUrl, sign, fetchImpl = fetch }) {
  const u = new URL(baseUrl);
  if (u.protocol !== 'https:' && !['127.0.0.1', 'localhost'].includes(u.hostname)) throw new Error('API nur über HTTPS');
  return async function post(path, body = {}) {
    const href = new URL(path, u).href;
    const payload = JSON.stringify(body);
    const headers = { 'content-type': 'application/json', ...(await sign('POST', href, payload)) };
    const r = await fetchImpl(href, { method: 'POST', headers, body: payload });
    let json = null; try { json = await r.json(); } catch { /* leere Antwort */ }
    return { status: r.status, body: json };
  };
}

export async function encryptFor(recipients, text) {
  if (!recipients?.length || !recipients.every((r) => RECIPIENT.test(r))) throw new Error('Keine gültigen age-Empfänger');
  const e = new Encrypter();
  for (const r of recipients) e.addRecipient(r);
  return e.encrypt(new TextEncoder().encode(text));
}
