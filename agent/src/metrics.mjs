// Betriebsmesswerte des Agenten (ADR-UX-006): nur technische Zahlen – nie Inhalte, Prompts, Quellen oder Ergebnisse.
import os from 'node:os';
import { statfsSync, readFileSync } from 'node:fs';

const pct = (used, total) => (total > 0 ? Math.max(0, Math.min(100, Math.round((used / total) * 100))) : null);

function readCgroupMem() { // Container-Grenze, falls vorhanden (cgroup v2, dann v1)
  for (const [cur, max] of [['/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.max'], ['/sys/fs/cgroup/memory/memory.usage_in_bytes', '/sys/fs/cgroup/memory/memory.limit_in_bytes']]) {
    try { const u = Number(readFileSync(cur, 'utf8')), m = Number(readFileSync(max, 'utf8')); if (Number.isFinite(u) && Number.isFinite(m) && m > 0 && m < os.totalmem() * 2) return { used: u, total: m }; } catch { /* nicht vorhanden */ }
  }
  return null;
}

export class Metrics {
  /** @param {{dataDir?:string, now?:()=>number, running?:()=>number}} o */
  constructor(o = {}) { this.dataDir = o.dataDir ?? '.'; this.now = o.now ?? Date.now; this.running = o.running ?? (() => 0); this.startMs = this.now(); this.last = this.#cpuTimes(); this.cpu = null; }

  #cpuTimes() { let idle = 0, total = 0; for (const c of os.cpus()) { for (const v of Object.values(c.times)) total += v; idle += c.times.idle; } return { idle, total }; }

  /** CPU-Auslastung seit dem letzten Aufruf (erster Aufruf: nicht verfügbar). */
  #cpuPct() {
    const cur = this.#cpuTimes(), dt = cur.total - this.last.total, di = cur.idle - this.last.idle; this.last = cur;
    if (dt <= 0) return this.cpu; this.cpu = Math.max(0, Math.min(100, Math.round((1 - di / dt) * 100))); return this.cpu;
  }

  sample() {
    const cg = readCgroupMem();
    const mem = cg ? pct(cg.used, cg.total) : pct(os.totalmem() - os.freemem(), os.totalmem());
    let disk = null; try { const s = statfsSync(this.dataDir); disk = pct((s.blocks - s.bavail) * s.bsize, s.blocks * s.bsize); } catch { /* nicht verfügbar */ }
    const cpu = this.#cpuPct();
    return { cpu_pct: cpu, mem_pct: mem, disk_pct: disk, running_jobs: this.running(), uptime_s: Math.round((this.now() - this.startMs) / 1000) };
  }
}
