// Übersetzt eine lokale Agentendefinition in die Form, die die Provider-Adapter erwarten (ADR-AGENT-001). Keine Zugangsdaten, nur Daten.
const HOST = /^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/;

/** @param {object} def validierte Definition @returns {object} Runner-Definition */
export function toRunnerDefinition(def, profile = {}) {
  const urls = [], hosts = new Set();
  for (const s of def.sources ?? []) {
    try { const u = new URL(/^https:\/\//.test(s) ? s : `https://${s}`); if (/^https:\/\//.test(s)) urls.push(u.href); if (HOST.test(u.hostname)) hosts.add(u.hostname); } catch { /* ungültige Quelle wird ignoriert; die Validierung lehnt sie beim Speichern ab */ }
  }
  const servers = [...new Set((def.tools ?? []).map((t) => t.split('/')[0]))];
  const replace = def.catalogMode === 'replace' && (def.catalogs?.length ?? 0) > 0; // Catalogs ersetzen die einzelnen Quellen
  const text = [`Aufgabe: ${def.task}`, def.instructions, ...(replace ? [] : urls).map((u) => `@source ${u}`), ...(def.tools ?? []).map((t) => `@tool ${t.split('/')[0]} ${t.split('/')[1]}`)].join('\n');
  return {
    name: def.name, provider: def.provider, model: def.model ?? profile.model ?? 'default', instructions_text: text, instructions_ref: 'local.md',
    sources_allowlist: replace ? [] : [...hosts], web_search: def.webSearch === true, mcp_servers: servers, tools: def.tools ?? [], recipients: def.recipients ?? [],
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
