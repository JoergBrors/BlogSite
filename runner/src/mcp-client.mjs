// Minimaler MCP-Client (Streamable HTTP, JSON-RPC 2.0) ohne Zugangsdaten. Nur die Methoden initialize, tools/call.
// Sicherheit: nur https/443/öffentlicher Hostname (wie in der Registry), keine Weiterleitungen, Größen- und Zeitlimits.
// Antworten sind unvertrauenswürdige Daten (Prompt-Injection) und werden nie als Anweisung behandelt.
import { isAllowedSource } from './sources.mjs';
import { guardedCall } from './mcp.mjs';
import { ProviderError } from './runner.mjs';

const PROTOCOL = '2025-03-26';
export const MAX_MCP_BYTES = 1024 * 1024;
const err = (code, retryable) => new ProviderError(code, retryable);

async function rpc(url, body, { fetchImpl, signal, session, authorization }) {
  let r;
  try {
    r = await fetchImpl(url, {
      method: 'POST', redirect: 'manual', signal,
      headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream', 'mcp-protocol-version': PROTOCOL, ...(authorization ? { authorization } : {}), ...(session ? { 'mcp-session-id': session } : {}) },
      body: JSON.stringify(body),
    });
  } catch (e) { if (signal?.aborted) throw signal.reason ?? e; throw err('provider_error', true); }
  if (r.status >= 300 && r.status < 400) throw err('runner_error', false); // keine Weiterleitungen
  if (r.status === 429 || r.status >= 500) throw err('provider_error', true);
  if (!r.ok) throw err('runner_error', false);
  const buf = new Uint8Array(await r.arrayBuffer());
  if (buf.length > MAX_MCP_BYTES) throw err('invalid_output', false);
  const text = new TextDecoder().decode(buf);
  if (body.id === undefined) return { session: r.headers.get('mcp-session-id') ?? session, message: null };
  let msgs;
  try {
    if ((r.headers.get('content-type') ?? '').includes('text/event-stream')) {
      msgs = text.split(/\n\n/).map((ev) => ev.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trim()).join('')).filter(Boolean).map((d) => JSON.parse(d));
    } else { const j = JSON.parse(text); msgs = Array.isArray(j) ? j : [j]; }
  } catch { throw err('invalid_output', false); }
  const message = msgs.find((m) => m && m.id === body.id);
  if (!message || message.error) throw err('runner_error', false);
  return { session: r.headers.get('mcp-session-id') ?? session, message };
}

/** Ruft ein Werkzeug eines freigegebenen Servers auf und liefert den Text der Antwort (nur Inhaltstyp "text"). */
export async function callTool(resolved, server, tool, args = {}, { fetchImpl = fetch, signal, authorization } = {}) {
  return guardedCall(resolved, server, tool, async () => {
    const s = resolved.find((x) => x.name === server);
    const host = (() => { try { return new URL(s.url).hostname.toLowerCase(); } catch { return ''; } })();
    if (!host || !isAllowedSource(s.url, [host])) throw err('runner_error', false);
    const o = { fetchImpl, signal, session: undefined, authorization }; // authorization: nur für Entra-geschützte Pool-Mitglieder (kurzlebiges Token, nie geloggt)
    const init = await rpc(s.url, { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: PROTOCOL, capabilities: {}, clientInfo: { name: 'blogsite-runner', version: '0.1.0' } } }, o);
    o.session = init.session;
    await rpc(s.url, { jsonrpc: '2.0', method: 'notifications/initialized' }, o);
    const res = await rpc(s.url, { jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: tool, arguments: args } }, o);
    const result = res.message.result;
    if (!result || result.isError || !Array.isArray(result.content)) throw err('runner_error', false);
    const text = result.content.filter((c) => c?.type === 'text' && typeof c.text === 'string').map((c) => c.text).join('\n');
    if (!text.trim()) throw err('invalid_output', false);
    return text;
  });
}
