// Übersetzt eine lokale Agentendefinition in die Form, die die Provider-Adapter erwarten (ADR-AGENT-001). Keine Zugangsdaten, nur Daten.

/** @param {object} def validierte Definition @returns {object} Runner-Definition */
export function toRunnerDefinition(def, profile = {}) {
  const servers = [...new Set((def.tools ?? []).map((t) => t.split('/')[0]))];
  const text = [`Aufgabe: ${def.task}`, def.instructions, ...(def.tools ?? []).map((t) => `@tool ${t.split('/')[0]} ${t.split('/')[1]}`)].join('\n');
  return {
    name: def.name, provider: def.provider, model: def.model ?? profile.model ?? 'default', instructions_text: text, instructions_ref: 'local.md',
    sources_allowlist: [], web_search: false, mcp_servers: servers, tools: def.tools ?? [], recipients: def.recipients ?? [],
    budget: { max_runtime_seconds: def.maxRuntimeSeconds, max_cost_cents_per_run: Math.round(Math.min(def.maxCostEur ?? 0, profile.maxCostEur ?? Infinity) * 100), max_cost_cents_per_day: Math.round((def.maxCostEurPerDay ?? 0) * 100) },
    max_attempts: def.maxAttempts, lease_seconds: 120, catchup_minutes: def.catchupMinutes, concurrency: def.concurrency,
  };
}

/** Freigegebene Tools des lokalen Gateways als „aufgelöste MCP-Server“ (Namen + erlaubte Werkzeuge) für die Adapter-Prüfung. */
export function resolvedFromRegistry(registry) {
  const by = new Map();
  for (const t of registry?.list() ?? []) if (t.status === 'approved') { const [s, n] = t.key.split('/'); if (!by.has(s)) by.set(s, []); by.get(s).push(n); }
  return [...by].map(([name, allowed_tools]) => ({ name, allowed_tools }));
}
