// Recherche-Orchestrator (ADR-RESEARCH-002/003): Wissensbasis zuerst (Auswahl per API), Änderungserkennung per Inhalts-Hash,
// KI nur wenn es etwas Neues gibt und der Modus sie erlaubt. Ergebnis ist immer ein Entwurf (Agenten veröffentlichen nie).
import { createHash } from 'node:crypto';

const DEPTH_ITEMS = { quick: 10, standard: 25, detail: 40, deep: 60 };
const PERIOD_MS = { '24h': 86_400_000, '7d': 7 * 86_400_000, '30d': 30 * 86_400_000 };
const MODES = ['no_ai', 'batch_preferred', 'batch_only', 'adaptive', 'live'];

export const normalizeResearch = (r) => {
  const o = r && typeof r === 'object' ? r : {};
  const pick = (v, allowed, d) => (allowed.includes(v) ? v : d);
  return {
    type: String(o.type ?? 'custom').slice(0, 20), depth: pick(o.depth, Object.keys(DEPTH_ITEMS), 'standard'), period: pick(o.period, ['since_last', ...Object.keys(PERIOD_MS)], 'since_last'),
    mode: pick(o.mode, MODES, 'adaptive'), output: String(o.output ?? 'report').slice(0, 20), budgetEur: Number.isFinite(o.budgetEur) ? Math.min(100, Math.max(0, o.budgetEur)) : 1, deepLinks: o.deepLinks === true, update: o.update === true, asResearch: o.asResearch === true, webSearch: o.webSearch === true, contextFormat: pick(o.contextFormat, ['legacy', 'compact'], 'legacy'), chapterMode: pick(o.chapterMode, ['off', 'auto'], 'off'),
  };
};

export const itemsHash = (items) => createHash('sha256').update(JSON.stringify(items.map((i) => [i.id, i.title, i.updated_at ?? i.published_at ?? '', (i.facts ?? []).map((f) => f.hash ?? f.value ?? f), i.enrichmentHash ?? i.knowledge?.enrichmentHash ?? null, ...((i.knowledge?.documents ?? []).length ? [i.knowledge.documents.map((d) => d.contentHash ?? d.url)] : [])]))).digest('hex');

/** Regelbasierter Bericht ohne KI: Markdown mit Front matter, ai_generated: false. */
/** Quellen- und Lizenzhinweise aus den Catalog-Metadaten (deterministisch, nie KI-formuliert); bereits vorhandene Hinweise werden nicht doppelt angehängt. */
export function withNotices(text, list) {
  const t = String(text ?? ''); const add = (Array.isArray(list) ? list : []).filter((a) => a && typeof a.text === 'string' && a.text && !t.includes(a.text)).slice(0, 10);
  if (!add.length) return t;
  return `${t.trimEnd()}\n\n---\n**Quellen- und Lizenzhinweise**\n\n${add.map((a) => `- ${a.text.replace(/\s+/g, ' ').slice(0, 300)}${/^https:\/\//.test(a.terms ?? '') ? ` (Nutzungsbedingungen: ${a.terms})` : ''}`).join('\n')}\n`;
}

export function ruleReport(items, { title, depth }) {
  const lines = items.map((i) => `- ${String(i.published_at ?? '').slice(0, 10) || 'ohne Datum'} – ${String(i.title).replace(/\s+/g, ' ').slice(0, 200)}${(i.url ?? i.canonical_url) ? ` (${i.url ?? i.canonical_url})` : ''}${(i.facts ?? []).length ? ' – Fakten: ' + i.facts.slice(0, 5).map((f) => `${f.predicate ?? f.type ?? 'Fakt'}=${f.value ?? ''}`).join('; ') : ''}${(i.evidence ?? i.evidence_count) ? ` [Belege: ${i.evidence ?? i.evidence_count}]` : ''}`);
  return `---\ntitle: ${JSON.stringify(String(title).slice(0, 120))}\narea: recherche\nai_generated: false\n---\n# ${String(title).slice(0, 120)}\n\nRegelbasierte Zusammenstellung (Tiefe: ${depth}) aus der Wissensbasis, ohne KI.\n\n${lines.join('\n') || '(keine Einträge im Zeitraum)'}\n`;
}

/**
 * @param {{def:object, api:(path:string,body:object)=>Promise<{status:number,body:any}>, state:{get:(k:string)=>any,set:(k:string,v:any)=>void}, now:number}} p
 * @returns {Promise<{mode:'rules'|'ai'|'reuse', items:object[], text?:string, hash:string}>}
 */
export async function planResearch({ def, api, state, now }) {
  const rs = normalizeResearch(def.research);
  const key = `research:${def.name}`;
  const prev = state.get(key) ?? {};
  const since = rs.period === 'since_last' ? (prev.lastRunAt ?? new Date(now - 30 * 86_400_000).toISOString()) : new Date(now - PERIOD_MS[rs.period]).toISOString();
  const r = await api('/api/connect/agent/catalogs', { op: 'select', catalogs: def.catalogs, since, limit: DEPTH_ITEMS[rs.depth] });
  if (r.status !== 200) throw Object.assign(new Error('research_select_failed'), { code: 'runner_error', retryable: true });
  const items = Array.isArray(r.body?.items) ? r.body.items : [];
  const hash = itemsHash(items);
  state.set(key, { ...prev, lastHash: hash });
  let attributions = []; try { const a = await api('/api/connect/agent/catalogs', { op: 'attributions', catalogs: def.catalogs }); if (a.status === 200 && Array.isArray(a.body?.attributions)) attributions = a.body.attributions; } catch { /* Hinweise sind Zusatz; ohne Antwort bleibt der Bericht gültig */ }
  if (!items.length || (prev.doneHash === hash && prev.text)) return { mode: 'reuse', reason: items.length ? 'gleicher_hash' : 'keine_neuen_eintraege', items, hash, text: prev.text };
  if (rs.mode === 'no_ai') return { mode: 'rules', items, hash, text: withNotices(ruleReport(items, { title: def.name, depth: rs.depth }), attributions) };
  // Fortlaufender Artikel: der zuletzt erzeugte Text (lokaler Arbeitsstand auf dem Agent) wird mitgegeben, damit nur Neues eingearbeitet wird
  return { mode: 'ai', items, hash, attributions, since, now: new Date(now).toISOString(), ...(rs.update && prev.text ? { previous: String(prev.text), previousAt: prev.lastRunAt ?? null } : {}) };
}

/** @param {{delta?:{ver:string,used:boolean}}} p delta: Teil-Update-Zähler (ADR-AI-011); ein Vollupdate setzt ihn zurück und merkt sich die Version. */
export const markDone = ({ state, def, hash, text, now, delta }) => {
  const key = `research:${def.name}`; const prev = state.get(key) ?? {};
  state.set(key, { ...prev, doneHash: hash, text: String(text).slice(0, 200_000), lastRunAt: new Date(now).toISOString(), ...(delta ? { deltaVer: delta.ver, deltaRuns: delta.used ? (prev.deltaRuns ?? 0) + 1 : 0 } : {}) });
};
