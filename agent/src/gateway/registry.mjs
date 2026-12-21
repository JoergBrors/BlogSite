// Tool-Register (ADR-CONNECT-005 Nr. 2): entdeckte Tools sind „gesperrt“, aktiv nur durch ausdrückliche Freigabe mit Limits.
// Ändert sich Beschreibung oder Schema eines freigegebenen Tools, wird es automatisch wieder gesperrt (Schutz vor nachträglicher Manipulation).
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync, renameSync, chmodSync } from 'node:fs';
import { join } from 'node:path';
import { classify } from './classes.mjs';

export const LIMITS = { timeoutMs: [1000, 120000, 15000], maxBytes: [1024, 5_000_000, 100_000], budget: [1, 100000, 100] };
// Fingerabdruck über alles, was Verhalten oder Gefährlichkeit eines Tools ändern kann (Name, Beschreibung, Ein-/Ausgabeschema, Annotationen, Serveridentität).
const hashOf = (t, server = '') => createHash('sha256').update(JSON.stringify([server, t.name ?? '', t.description ?? '', t.inputSchema ?? null, t.outputSchema ?? null, t.annotations ?? null])).digest('hex');
const clamp = (v, [lo, hi, def]) => { const n = Number(v); return Number.isFinite(n) ? Math.min(hi, Math.max(lo, Math.floor(n))) : def; };

export class Registry {
  constructor(dir) { this.file = join(dir, 'tools.json'); }
  #load() { try { return JSON.parse(readFileSync(this.file, 'utf8')); } catch { return {}; } }
  #save(d) { const t = this.file + '.tmp'; writeFileSync(t, JSON.stringify(d, null, 2), { mode: 0o600 }); chmodSync(t, 0o600); renameSync(t, this.file); }
  list() { return Object.entries(this.#load()).map(([key, v]) => ({ key, ...v })); }
  get(key) { const v = this.#load()[key]; return v ? { key, ...v } : null; }
  /** Übernimmt die Ergebnisliste von tools/list. Neue Tools: gesperrt. Geänderte freigegebene Tools: wieder gesperrt. */
  discover(serverId, tools, identity = null) {
    const d = this.#load(); const seen = new Set(); let added = 0, relocked = 0;
    for (const t of tools) {
      if (typeof t?.name !== 'string' || !/^[\w.\-]{1,64}$/.test(t.name)) continue;
      const key = `${serverId}/${t.name}`; seen.add(key); const h = hashOf(t, identity ?? serverId); const cl = classify(t);
      const cur = d[key];
      if (!cur) { d[key] = { server: serverId, name: t.name, description: String(t.description ?? '').slice(0, 500), hash: h, class: cl.cls, classSource: cl.source, status: 'discovered' }; added++; }
      else if (cur.hash !== h) { d[key] = { ...cur, description: String(t.description ?? '').slice(0, 500), hash: h, class: cl.cls, classSource: cl.source, status: cur.status === 'approved' ? 'changed' : cur.status, limits: cur.status === 'approved' ? undefined : cur.limits }; if (cur.status === 'approved') relocked++; }
    }
    for (const k of Object.keys(d)) if (d[k].server === serverId && !seen.has(k)) d[k].status = 'gone';
    this.#save(d); return { added, relocked };
  }
  approve(key, { scope, sources = [], timeoutMs, maxBytes, budget, confirmUnknown = false } = {}) {
    const d = this.#load(); const t = d[key];
    if (!t || t.status === 'gone') throw new Error('Tool unbekannt');
    if (t.class === 'unknown' && !confirmUnknown) throw new Error('Unbekannte Zugriffsklasse: nicht freigebbar, solange sie nicht eingeordnet ist');
    if (typeof scope !== 'string' || !/^[a-z][a-z0-9._-]{1,40}$/.test(scope)) throw new Error('Scope erforderlich');
    d[key] = { ...t, status: 'approved', limits: { scope, sources: sources.map(String).slice(0, 20), timeoutMs: clamp(timeoutMs, LIMITS.timeoutMs), maxBytes: clamp(maxBytes, LIMITS.maxBytes), budget: clamp(budget, LIMITS.budget) }, used: 0 };
    this.#save(d); return this.get(key);
  }
  revoke(key) { const d = this.#load(); if (d[key]) { d[key].status = 'revoked'; this.#save(d); } }
  /** Zählt einen Aufruf gegen das Budget; false, wenn erschöpft. */
  consume(key) { const d = this.#load(); const t = d[key]; if (!t || t.status !== 'approved' || (t.used ?? 0) >= t.limits.budget) return false; t.used = (t.used ?? 0) + 1; this.#save(d); return true; }
}
