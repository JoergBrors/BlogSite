// Agentendefinitionen in SQLite (einzige führende Konfiguration, ADR-AGENT-005). Jede inhaltliche Änderung erzeugt eine neue Version.
import { readFileSync, renameSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { validateDefinition } from './definition.mjs';

const ID = /^[a-z0-9][a-z0-9-]{1,26}$/; // höchstens 27 Zeichen: passt in den serverseitigen Schlüssel (ADR-CONNECT-009)

export class AgentRepo {
  constructor(db, now = Date.now) { this.db = db; this.now = now; }
  list() { return this.db.all('SELECT a.key AS id, a.paused, a.current_version AS version, v.definition FROM agents a JOIN agent_versions v ON v.agent_key = a.key AND v.version = a.current_version ORDER BY a.key').map((r) => ({ id: r.id, paused: !!r.paused, version: r.version, def: JSON.parse(r.definition) })); }
  get(id) { const r = this.db.get('SELECT a.key AS id, a.paused, a.current_version AS version, v.definition FROM agents a JOIN agent_versions v ON v.agent_key = a.key AND v.version = a.current_version WHERE a.key = ?', id); return r ? { id: r.id, paused: !!r.paused, version: r.version, def: JSON.parse(r.definition) } : null; }
  getDef(id) { return this.get(id)?.def ?? null; }
  version(id, n) { const r = this.db.get('SELECT definition FROM agent_versions WHERE agent_key = ? AND version = ?', id, n); return r ? JSON.parse(r.definition) : null; }
  /** Prüft und speichert; gleiche Definition → keine neue Version. */
  save(id, input, registry) {
    if (!ID.test(id)) throw new Error('Kennung: 2–40 Zeichen a–z, 0–9, Bindestrich');
    const v = validateDefinition(input);
    if (!v.ok) throw new Error(v.errors.join('; '));
    const bad = registry ? v.def.tools.filter((k) => registry.get(k)?.status !== 'approved') : v.def.tools;
    if (bad.length) throw new Error('Nicht freigegebene Tools: ' + bad.join(', '));
    const json = JSON.stringify(v.def), t = this.now();
    return this.db.tx(() => {
      const cur = this.get(id);
      if (!cur) { this.db.run('INSERT INTO agents (key, paused, current_version, created_ms, updated_ms) VALUES (?,0,1,?,?)', id, t, t); this.db.run('INSERT INTO agent_versions VALUES (?,?,?,?)', id, 1, json, t); return { def: v.def, version: 1, changed: true }; }
      if (JSON.stringify(cur.def) === json) return { def: v.def, version: cur.version, changed: false };
      const n = cur.version + 1;
      this.db.run('INSERT INTO agent_versions VALUES (?,?,?,?)', id, n, json, t);
      this.db.run('UPDATE agents SET current_version = ?, updated_ms = ? WHERE key = ?', n, t, id);
      return { def: v.def, version: n, changed: true };
    });
  }
  remove(id) { this.db.run('DELETE FROM agents WHERE key = ?', id); }
  setPaused(id, paused) { return this.db.run('UPDATE agents SET paused = ?, updated_ms = ? WHERE key = ?', paused ? 1 : 0, this.now(), id).changes === 1; }
  /** Einmaliger Import der früheren definitions.json (ADR-AGENT-005 Nr. 2). Alte Zeitpläne waren nie aktiv und werden als „manuell“ übernommen. */
  importLegacy(dir) {
    const f = join(dir, 'definitions.json');
    if (!existsSync(f)) return { imported: 0, failed: [] };
    let data; try { data = JSON.parse(readFileSync(f, 'utf8')); } catch { return { imported: 0, failed: ['definitions.json nicht lesbar'] }; }
    let imported = 0; const failed = [];
    for (const [id, def] of Object.entries(data ?? {})) {
      try { if (!this.get(id)) { this.save(id, { schedule: { kind: 'manual' }, ...def }); imported++; } } catch (e) { failed.push(`${id}: ${String(e.message).slice(0, 80)}`); }
    }
    if (!failed.length) renameSync(f, f + '.migrated'); // Rückfall möglich; danach schreibt nichts mehr dorthin
    return { imported, failed };
  }
}
