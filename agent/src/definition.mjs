// Deklarative Agentendefinition (ADR-AGENT-001): reine Daten, nie Code. Prüfung vor Speichern/Ausführen.
export const PROVIDERS = ['mock', 'anthropic', 'openai', 'google', 'azure-foundry'];
const KEY = /^[a-z0-9_-]{1,40}\/[\w.\-]{1,64}$/;

export function validateDefinition(d) {
  const e = [];
  if (!d || typeof d !== 'object' || Array.isArray(d)) return { ok: false, errors: ['Definition muss ein Objekt sein'] };
  const allowed = ['name', 'description', 'task', 'instructions', 'provider', 'model', 'sources', 'tools', 'intervalMinutes', 'maxCostEur', 'maxRuntimeSeconds', 'review', 'privateContentToProvider'];
  for (const k of Object.keys(d)) if (!allowed.includes(k)) e.push(`Unbekanntes Feld: ${k}`); // u. a. kein „publish“, kein „code“, keine Schlüssel
  const str = (k, max, req = true) => { if (d[k] == null || d[k] === '') { if (req) e.push(`${k} fehlt`); } else if (typeof d[k] !== 'string' || d[k].length > max) e.push(`${k} ungültig`); };
  str('name', 80); str('task', 200); str('instructions', 8000); str('description', 500, false); str('model', 80, false);
  if (!PROVIDERS.includes(d.provider)) e.push('provider ungültig');
  if (d.sources != null && (!Array.isArray(d.sources) || d.sources.length > 50 || d.sources.some((s) => typeof s !== 'string' || s.length > 200))) e.push('sources ungültig');
  if (d.tools != null && (!Array.isArray(d.tools) || d.tools.length > 50 || d.tools.some((t) => !KEY.test(t)))) e.push('tools ungültig (Format server/tool)');
  const num = (k, lo, hi) => { if (d[k] != null && !(Number.isFinite(d[k]) && d[k] >= lo && d[k] <= hi)) e.push(`${k} außerhalb ${lo}–${hi}`); };
  num('intervalMinutes', 5, 10080); num('maxCostEur', 0, 100); num('maxRuntimeSeconds', 10, 3600);
  if (d.review !== true) e.push('review muss true sein (Agenten veröffentlichen nie)');
  if (d.privateContentToProvider != null && d.privateContentToProvider !== false) e.push('Private Inhalte an Provider sind in dieser Version nicht zulässig');
  return e.length ? { ok: false, errors: e } : { ok: true, errors: [], def: { ...d, tools: d.tools ?? [], sources: d.sources ?? [], intervalMinutes: d.intervalMinutes ?? 1440, maxCostEur: d.maxCostEur ?? 1, maxRuntimeSeconds: d.maxRuntimeSeconds ?? 600 } };
}
/** Ein Agent darf nur freigegebene Tools nutzen. */
export function unapprovedTools(def, registry) { return def.tools.filter((k) => registry.get(k)?.status !== 'approved'); }
