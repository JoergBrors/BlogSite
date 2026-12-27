// Catalog-Worker (ADR-CATALOG-011): holt aktive Catalogs vom Server, ruft aktive Quellen ab und liefert Datensätze öffentlicher Catalogs.
// Private Catalogs werden nie hochgeladen (nur lokal gezählt). Zustand (Schema-Form, letzter Lauf) liegt lokal im Datenordner.
import { readFileSync, writeFileSync, renameSync } from 'node:fs';
import { join } from 'node:path';
import { runSource } from './engine.mjs';

export class CatalogWorker {
  constructor({ api, dir, now = Date.now, log = () => {}, fetchOpts = {}, listEveryMs = 600_000, sourceEveryMs = 3_600_000 }) {
    Object.assign(this, { api, now, log, fetchOpts, listEveryMs, sourceEveryMs }); this.file = join(dir, 'catalogs-state.json'); this.lastList = 0; this.catalogs = [];
  }
  #load() { try { return JSON.parse(readFileSync(this.file, 'utf8')); } catch { return { shapes: {}, last: {} }; } }
  #save(s) { const t = this.file + '.tmp'; writeFileSync(t, JSON.stringify(s), { mode: 0o600 }); renameSync(t, this.file); }

  /** @returns {Promise<{ran:number, uploaded:number}>} */
  async tick() {
    const out = { ran: 0, uploaded: 0 };
    if (this.now() - this.lastList >= this.listEveryMs) {
      this.lastList = this.now();
      let r; try { r = await this.api('/api/connect/agent/catalogs', { op: 'list' }); } catch { return out; }
      if (r.status !== 200 || !Array.isArray(r.body?.catalogs)) return out;
      this.catalogs = r.body.catalogs;
    }
    const st = this.#load();
    for (const c of this.catalogs) {
      for (const s of c.definition?.sources ?? []) {
        if (!s.enabled) continue;
        const k = `${c.key}/${s.id}`;
        if (this.now() - (st.last[k] ?? 0) < this.sourceEveryMs) continue;
        st.last[k] = this.now(); out.ran++;
        const res = await runSource(s, { fetchOpts: this.fetchOpts, prevShape: st.shapes[k] ?? null });
        if (res.shape) st.shapes[k] = res.shape;
        let up = 0;
        if (c.visibility === 'public') {
          const chunks = res.records.length ? Array.from({ length: Math.ceil(res.records.length / 50) }, (_, i) => res.records.slice(i * 50, i * 50 + 50)) : [[]];
          for (const [i, chunk] of chunks.entries()) {
            try { const r = await this.api('/api/connect/agent/catalogs', { op: 'ingest', catalog: c.key, source: s.id, records: chunk, drift: res.drift && i === 0, code: res.code }); if (r.status === 200) up += chunk.length; else break; } catch { break; }
          }
          out.uploaded += up;
        }
        this.log(`Catalog ${k}: ${res.code}, ${res.records.length} Datensätze${res.drift ? ', Schemaänderung' : ''}${c.visibility === 'public' ? `, ${up} übertragen` : ', privat (nicht übertragen)'}`);
      }
    }
    this.#save(st); return out;
  }
}
