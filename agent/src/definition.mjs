import { validateSchedule } from './schedule.mjs';
// Deklarative Agentendefinition (ADR-AGENT-001): reine Daten, nie Code. Prüfung vor Speichern/Ausführen.
export const WEBSEARCH_PROVIDERS = ['openai', 'google', 'anthropic']; // spiegelt src/Connect/ResearchProfile.php (ADR-RESEARCH-008)
export const PROVIDERS = ['mock', 'direct', 'anthropic', 'openai', 'google', 'azure-foundry'];
export const COMPONENTS = { research: 1, declarative: 1, 'mcp-worker': 1, 'mcp-workflow': 1, rss: 1, 'web-monitor': 1, 'api-monitor': 1, crawler: 1, custom: 1 };
export const MONITORS = ['rss', 'web-monitor', 'api-monitor', 'crawler'];
const KEY = /^[a-z0-9_-]{1,40}\/[\w.\-]{1,64}$/;

export function validateDefinition(d) {
  const e = [];
  if (!d || typeof d !== 'object' || Array.isArray(d)) return { ok: false, errors: ['Definition muss ein Objekt sein'] };
  d = { ...d }; for (const k of ['webSearch', 'catalogMode']) delete d[k]; // entfallen (ADR-CATALOG-012); alte zentrale Definitionen bleiben ladbar
  if ((d.component ?? 'custom') === 'research') delete d.sources;
  const allowed = ['name', 'description', 'task', 'instructions', 'provider', 'provider_profile', 'model', 'sources', 'tools', 'intervalMinutes', 'maxCostEur', 'maxRuntimeSeconds', 'review', 'privateContentToProvider', 'schedule', 'recipients', 'catchupMinutes', 'maxAttempts', 'concurrency', 'maxCostEurPerDay', 'component', 'monitor', 'delivery', 'webSearch', 'catalogs', 'catalogMode', 'research'];
  for (const k of Object.keys(d)) if (!allowed.includes(k)) e.push(`Unbekanntes Feld: ${k}`); // u. a. kein „publish“, kein „code“, keine Schlüssel
  const str = (k, max, req = true) => { if (d[k] == null || d[k] === '') { if (req) e.push(`${k} fehlt`); } else if (typeof d[k] !== 'string' || d[k].length > max) e.push(`${k} ungültig`); };
  str('name', 80); str('task', 200); str('instructions', 8000); str('description', 500, false); str('model', 80, false);
  if (!PROVIDERS.includes(d.provider)) e.push('provider ungültig');
  if (d.provider_profile != null && !/^[a-z0-9][a-z0-9-]{1,39}$/.test(d.provider_profile)) e.push('provider_profile ungültig');
  if (d.sources != null && (!Array.isArray(d.sources) || d.sources.length > 50 || d.sources.some((s) => typeof s !== 'string' || s.length > 200))) e.push('sources ungültig');
  if (d.tools != null && (!Array.isArray(d.tools) || d.tools.length > 50 || d.tools.some((t) => !KEY.test(t)))) e.push('tools ungültig (Format server/tool)');
  const num = (k, lo, hi) => { if (d[k] != null && !(Number.isFinite(d[k]) && d[k] >= lo && d[k] <= hi)) e.push(`${k} außerhalb ${lo}–${hi}`); };
  num('intervalMinutes', 5, 10080); num('maxCostEur', 0, 100); num('maxRuntimeSeconds', 10, 3600); num('catchupMinutes', 0, 1440); num('maxAttempts', 1, 10); num('concurrency', 1, 5); num('maxCostEurPerDay', 0, 1000);
  let schedule = { kind: 'manual' };
  if (d.schedule != null) { const sv = validateSchedule(d.schedule); if (!sv.ok) e.push(...sv.errors.map((m) => 'Zeitplan: ' + m)); else schedule = sv.schedule; }
  if (d.catalogs != null && (!Array.isArray(d.catalogs) || d.catalogs.length > 10 || d.catalogs.some((c) => typeof c !== 'string' || !/^[a-z0-9][a-z0-9.-]{2,59}$/.test(c)))) e.push('catalogs ungültig (höchstens 10 Catalog-IDs)');
  if (d.research != null) { const r = d.research; const inn = (v, a) => typeof v === 'string' && a.includes(v); if (!r || typeof r !== 'object' || !inn(r.depth, ['quick', 'standard', 'detail', 'deep']) || !inn(r.period, ['since_last', '24h', '7d', '30d']) || !inn(r.mode, ['no_ai', 'batch_preferred', 'batch_only', 'adaptive', 'live']) || !(Number.isFinite(r.budgetEur) && r.budgetEur >= 0 && r.budgetEur <= 100)) e.push('research ungültig'); else if ((r.contextFormat != null && !inn(r.contextFormat, ['legacy', 'compact'])) || (r.chapterMode != null && !inn(r.chapterMode, ['off', 'auto'])) || (r.contextDelta != null && !inn(r.contextDelta, ['off', 'auto']))) e.push('research.contextFormat/chapterMode/contextDelta ungültig'); if (r.enrichWaitSeconds != null && !(Number.isInteger(r.enrichWaitSeconds) && r.enrichWaitSeconds >= 0 && r.enrichWaitSeconds <= 120)) e.push('research.enrichWaitSeconds ungültig'); if (r.rankProfile != null && !inn(r.rankProfile, ['', 'neutral', 'security'])) e.push('research.rankProfile ungültig'); else if (r.webSearch != null && (typeof r.webSearch !== 'boolean' || (r.webSearch && !WEBSEARCH_PROVIDERS.includes(d.provider)))) e.push('research.webSearch: nur true/false und nur mit den Anbietern ' + WEBSEARCH_PROVIDERS.join(', ')); }
  if (d.delivery != null && !['plain', 'encrypted'].includes(d.delivery)) e.push('delivery: plain oder encrypted');
  if (d.recipients != null && (!Array.isArray(d.recipients) || d.recipients.length > 10 || d.recipients.some((r) => typeof r !== 'string' || !/^age1[02-9ac-hj-np-z]{58}$/.test(r)))) e.push('recipients: öffentliche age-Schlüssel (age1…) erwartet');
  const comp = d.component ?? 'custom';
  if (!Object.hasOwn(COMPONENTS, comp)) e.push('component ungültig');
  else if (comp === 'research' && !(d.catalogs?.length)) e.push('Eine KI-Recherche braucht mindestens einen Catalog');
  else if (MONITORS.includes(comp)) {
    const m = d.monitor;
    if (!m || typeof m !== 'object' || typeof m.url !== 'string' || !/^https:\/\/[^\s/@]+(\/\S*)?$/.test(m.url) || m.url.length > 300) e.push('monitor.url: https-Adresse erforderlich');
    for (const f of ['include', 'exclude']) if (m?.[f] != null && (!Array.isArray(m[f]) || m[f].length > 20 || m[f].some((x) => typeof x !== 'string' || !x || x.length > 60))) e.push(`monitor.${f} ungültig`);
  } else if (comp === 'mcp-workflow' && !(d.tools?.length)) e.push('Ein MCP-Workflow braucht mindestens ein Werkzeug (Server/Werkzeug)'); // der Redaktionsworker bekommt den Auftragstext mit dem Auftrag
  if (d.review !== true) e.push('review muss true sein (Agenten veröffentlichen nie)');
  if (d.privateContentToProvider != null && d.privateContentToProvider !== false) e.push('Private Inhalte an Provider sind in dieser Version nicht zulässig');
  return e.length ? { ok: false, errors: e } : { ok: true, errors: [], def: { ...d, tools: d.tools ?? [], sources: d.sources ?? [], intervalMinutes: d.intervalMinutes ?? 1440, maxCostEur: d.maxCostEur ?? 1, maxRuntimeSeconds: d.maxRuntimeSeconds ?? 600, schedule, recipients: [...new Set(d.recipients ?? [])], catchupMinutes: d.catchupMinutes ?? 120, maxAttempts: d.maxAttempts ?? 3, concurrency: d.concurrency ?? 1, maxCostEurPerDay: d.maxCostEurPerDay ?? 0 } };
}
/** Ein Agent darf nur freigegebene Tools nutzen. */
export function unapprovedTools(def, registry) { return def.tools.filter((k) => registry.get(k)?.status !== 'approved'); }
