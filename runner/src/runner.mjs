// Kern des externen Runners. Keine Provider-Zugangsdaten und keine Klartexte verlassen diesen Prozess Richtung STRATO:
// hochgeladen wird ausschließlich age-Chiffrat. Logs enthalten nur Job-IDs, Zustände und neutrale Codes.
import { Encrypter } from 'age-encryption';
import { checkMcp } from './mcp.mjs';

const RECIPIENT = /^age1[02-9ac-hj-np-z]{58}$/;
export const MAX_OUTPUT = 1024 * 1024;

export class ProviderError extends Error {
  constructor(code, retryable, retryAfter) { super(code); this.code = code; this.retryable = retryable; this.retryAfter = retryAfter; }
}

/** token: Entra-Bearer (Runner in GitHub Actions); sign: stattdessen Connect-Signatur (ADR-CONNECT-002) – sign(method, url, bodyString) liefert die Header. */
export function createApi({ baseUrl, token, sign, fetchImpl = fetch }) {
  const u = new URL(baseUrl);
  if (u.protocol !== 'https:' && !['127.0.0.1', 'localhost'].includes(u.hostname)) throw new Error('API nur über HTTPS');
  return async function post(path, body = {}) {
    const href = new URL(path, u).href;
    const payload = JSON.stringify(body);
    const headers = sign ? { 'content-type': 'application/json', ...(await sign('POST', href, payload)) } : { authorization: `Bearer ${token}`, 'content-type': 'application/json' };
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

const b64 = (u8) => { let s = ''; for (let i = 0; i < u8.length; i += 0x8000) s += String.fromCharCode(...u8.subarray(i, i + 0x8000)); return btoa(s); };

/** @returns {Promise<'idle'|'succeeded'|'failed'|'retry'|'stale'|'aborted'>} */
export async function runOnce({ api, adapters, log = () => {}, heartbeatMs, encrypt = encryptFor, tools }) {
  const claim = await api('/api/agent/jobs/claim');
  if (claim.status !== 200) throw new Error('Claim fehlgeschlagen: HTTP ' + claim.status);
  const job = claim.body?.job;
  if (!job) return 'idle';
  const { id, fence, definition } = job;
  log(`job ${id} fence ${fence} attempt ${job.attempt}`);
  const fail = async (code, retryable, retryAfter) => {
    const r = await api(`/api/agent/jobs/${id}/fail`, { fence, code, retryable, ...(retryAfter ? { retry_after: retryAfter } : {}) });
    log(`job ${id} fail ${code} -> ${r.status}`);
    return r.status === 409 ? 'stale' : (r.body?.state === 'retry' ? 'retry' : 'failed');
  };
  const adapter = adapters[definition.provider];
  if (!adapter || !checkMcp(definition, job.mcp_servers).ok) return fail('runner_error', false); // unbekannter Provider oder nicht (mehr) freigegebener MCP-Server

  const ac = new AbortController();
  let lost = false;
  const timer = setTimeout(() => ac.abort(new ProviderError('provider_timeout', true)), definition.budget.max_runtime_seconds * 1000);
  const beat = setInterval(async () => {
    try { const r = await api(`/api/agent/jobs/${id}/heartbeat`, { fence }); if (r.status === 409) { lost = true; ac.abort(new Error('lease_lost')); } } catch { /* nächster Takt */ }
  }, heartbeatMs ?? Math.max(5, Math.floor(definition.lease_seconds / 3)) * 1000);
  try {
    const out = await adapter.run({ definition, attempt: job.attempt, signal: ac.signal, mcp: job.mcp_servers ?? [], tools });
    if (lost) return 'aborted';
    if (typeof out?.text !== 'string' || out.text.trim() === '' || new TextEncoder().encode(out.text).length > MAX_OUTPUT) return await fail('invalid_output', false);
    const cost = Number.isInteger(out.costCents) && out.costCents >= 0 ? out.costCents : null;
    const maxRun = definition.budget.max_cost_cents_per_run;
    if (maxRun > 0 && cost !== null && cost > maxRun) return await fail('budget_exceeded', false);
    const cipher = await encrypt(definition.recipients, out.text);
    const r = await api(`/api/agent/jobs/${id}/result`, { fence, ciphertext_b64: b64(cipher), provider_run_id: out.providerRunId, ...(cost !== null ? { cost_cents: cost } : {}) });
    log(`job ${id} result -> ${r.status}`);
    return r.status === 200 ? 'succeeded' : (r.status === 409 ? 'stale' : 'failed');
  } catch (e) {
    if (lost) return 'aborted';
    const reason = ac.signal.aborted && ac.signal.reason instanceof ProviderError ? ac.signal.reason : e;
    if (reason instanceof ProviderError) return fail(reason.code, reason.retryable, reason.retryAfter);
    if (typeof reason?.code === 'string' && typeof reason.retryable === 'boolean') return fail(reason.code, reason.retryable, reason.retryAfter);
    return fail('runner_error', true);
  } finally { clearTimeout(timer); clearInterval(beat); }
}
