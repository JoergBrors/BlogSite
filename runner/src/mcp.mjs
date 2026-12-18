// MCP-Freigaben im Runner. Die Liste kommt vom Server (nur aktive, genannte Server mit erlaubten Werkzeugen, ohne Zugangsdaten).
// Aufrufe außerhalb der Liste werden abgelehnt (Deny by Default). Ausgaben von MCP-Servern sind unvertrauenswürdige Daten.
export function checkMcp(definition, resolved) {
  const have = new Set((resolved ?? []).map((s) => s.name));
  const missing = (definition.mcp_servers ?? []).filter((n) => !have.has(n));
  return { ok: missing.length === 0, missing };
}
export function isToolAllowed(resolved, server, tool) {
  const s = (resolved ?? []).find((x) => x.name === server);
  return !!s && s.allowed_tools.includes(tool);
}
export function guardedCall(resolved, server, tool, call) {
  if (!isToolAllowed(resolved, server, tool)) throw Object.assign(new Error('Werkzeug nicht freigegeben'), { code: 'runner_error', retryable: false });
  return call();
}
