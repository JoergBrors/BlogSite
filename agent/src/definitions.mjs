// Lokaler Speicher für deklarative Agentendefinitionen (definitions.json im Datenverzeichnis, Modus 0600, atomar geschrieben).
// Nur validierte Daten, nie Code. Zugangsdaten gehören nie hinein (sie kommen aus der Umgebung des Containers).
import { readFileSync, writeFileSync, renameSync, chmodSync } from 'node:fs';
import { join } from 'node:path';
import { validateDefinition } from './definition.mjs';

const ID = /^[a-z0-9][a-z0-9-]{1,39}$/;

export class DefinitionStore {
  constructor(dir) { this.file = join(dir, 'definitions.json'); }
  #load() { try { const d = JSON.parse(readFileSync(this.file, 'utf8')); return d && typeof d === 'object' && !Array.isArray(d) ? d : {}; } catch { return {}; } }
  #save(d) { const t = this.file + '.tmp'; writeFileSync(t, JSON.stringify(d, null, 2), { mode: 0o600 }); chmodSync(t, 0o600); renameSync(t, this.file); }
  list() { return Object.entries(this.#load()).map(([id, def]) => ({ id, def })); }
  get(id) { return this.#load()[id] ?? null; }
  /** Prüft und speichert. Wirft mit allen Fehlermeldungen, wenn die Definition ungültig ist oder nicht freigegebene Tools nennt. */
  save(id, input, registry) {
    if (!ID.test(id)) throw new Error('Kennung: 2–40 Zeichen a–z, 0–9, Bindestrich');
    const v = validateDefinition(input);
    if (!v.ok) throw new Error(v.errors.join('; '));
    const bad = registry ? v.def.tools.filter((k) => registry.get(k)?.status !== 'approved') : v.def.tools;
    if (bad.length) throw new Error('Nicht freigegebene Tools: ' + bad.join(', '));
    const d = this.#load(); d[id] = v.def; this.#save(d); return v.def;
  }
  remove(id) { const d = this.#load(); delete d[id]; this.#save(d); }
}

/** Formularwerte → Definitionsobjekt (ein Feld je Zeile für Quellen, Mehrfachauswahl für Tools). */
export function fromForm(form) {
  const num = (k) => { const v = form.get(k); return v === null || v === '' ? undefined : Number(v); };
  const lines = (k) => (form.get(k) ?? '').split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
  const o = { name: (form.get('name') ?? '').trim(), task: (form.get('task') ?? '').trim(), instructions: form.get('instructions') ?? '', description: (form.get('description') ?? '').trim() || undefined,
    provider: form.get('provider') ?? '', model: (form.get('model') ?? '').trim() || undefined, sources: lines('sources'), tools: form.getAll('tools'),
    intervalMinutes: num('intervalMinutes'), maxCostEur: num('maxCostEur'), maxRuntimeSeconds: num('maxRuntimeSeconds'), review: form.get('review') === 'on' };
  for (const k of Object.keys(o)) if (o[k] === undefined) delete o[k];
  return o;
}
