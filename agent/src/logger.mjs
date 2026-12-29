// Betriebsprotokoll des Agenten (ADR-AGENT-009): technische Messwerte je Laufschritt als JSON Lines, nur auf ausdrücklichen Wunsch (agent.env).
// Inhaltsfrei: Es werden nur Zahlen, Wahrheitswerte und kurze Kennungen geschrieben – nie Prompts, Quellen, Texte, Schlüssel oder Adressen.
// Aufbewahrung: höchstens 3 Kalendertage (UTC); frühere Tage werden gzip-komprimiert, ältere gelöscht (beim Start und danach täglich).
// Ein Fehler im Protokoll darf den Agenten nie stoppen oder blockieren.
import { appendFileSync, mkdirSync, readdirSync, statSync, unlinkSync, renameSync, readFileSync, writeFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { join } from 'node:path';

export const LEVELS = { off: 0, info: 1, debug: 2 };
export const MAX_KEEP_DAYS = 3;
const FILE = /^agent-(\d{4}-\d{2}-\d{2})\.log(\.gz)?$/;
const KEY = /^[a-z][a-zA-Z0-9_]{0,30}$/, EV = /^[a-z][a-z0-9_.]{0,40}$/, WORD = /^[A-Za-z0-9_:.-]{1,40}$/, KEYLIKE = /[A-Za-z0-9_-]{24,}/;
const dayOf = (ms) => new Date(ms).toISOString().slice(0, 10);

/** Nur Zahlen, Wahrheitswerte und kurze, nicht schlüsselartige Wörter; alles andere wird verworfen. */
export function sanitize(fields) {
  const out = {};
  for (const [k, v] of Object.entries(fields ?? {})) {
    if (!KEY.test(k)) continue;
    if (typeof v === 'number') { if (Number.isFinite(v)) out[k] = Math.round(v * 1000) / 1000; }
    else if (typeof v === 'boolean') out[k] = v;
    else if (typeof v === 'string') { if (WORD.test(v) && !KEYLIKE.test(v)) out[k] = v; }
  }
  return out;
}

export class Logger {
  /** @param {{level?:string, dir?:string|null, keepDays?:number, maxMb?:number, now?:()=>number, flushMs?:number}} o */
  constructor(o = {}) {
    this.level = LEVELS[o.level] !== undefined ? o.level : 'off';
    this.dir = o.dir ?? null;
    const k = Math.floor(Number(o.keepDays)); this.keepDays = Number.isFinite(k) ? Math.min(MAX_KEEP_DAYS, Math.max(1, k)) : MAX_KEEP_DAYS;
    const mb = Number(o.maxMb); this.maxBytes = Math.floor((Number.isFinite(mb) && mb > 0 ? Math.min(mb, 500) : 50) * 1024 * 1024);
    this.now = o.now ?? Date.now;
    this.buf = []; this.day = null; this.bytes = 0; this.capped = false; this.lastMaint = ''; this.brokenUntil = 0; this.dropped = 0;
    if (this.on) { this.maintain(); this.timer = setInterval(() => this.flush(), o.flushMs ?? 1000); this.timer.unref?.(); }
  }
  static fromEnv(env, dataDir, extra = {}) {
    const clean = (v) => String(v ?? '').split('#')[0].trim(); // agent.env kennt keine Zeilenkommentare: ein angehängter Kommentar darf den Wert nicht verfälschen
    const level = clean(env.AGENT_LOG || 'off').toLowerCase();
    return new Logger({ level, dir: clean(env.AGENT_LOG_DIR) || join(dataDir, 'logs'), keepDays: clean(env.AGENT_LOG_KEEP_DAYS) || MAX_KEEP_DAYS, maxMb: clean(env.AGENT_LOG_MAX_MB) || undefined, ...extra });
  }
  get on() { return this.level !== 'off' && !!this.dir; }
  wants(lvl) { return this.on && LEVELS[lvl] <= LEVELS[this.level]; }
  info(ev, f) { this.#add('info', ev, f); }
  debug(ev, f) { this.#add('debug', ev, f); }
  /** Haken für Adapter/Runner (Zahlen und kurze Kennungen; Ebene debug). */
  trace = (ev, f) => this.#add('debug', ev, f);

  #add(lvl, ev, fields) {
    try {
      if (!this.wants(lvl) || !EV.test(String(ev))) return;
      if (this.now() < this.brokenUntil) { this.dropped++; return; }
      const t = this.now(); const d = dayOf(t);
      if (d !== this.day) { this.flush(); this.day = d; this.bytes = this.#size(d); this.capped = false; }
      if (this.capped) return;
      const line = JSON.stringify({ t: new Date(t).toISOString(), lvl, ev, ...sanitize(fields) }) + '\n';
      if (this.bytes + line.length > this.maxBytes) { this.capped = true; this.buf.push(JSON.stringify({ t: new Date(t).toISOString(), lvl: 'info', ev: 'log.capped', maxMb: Math.round(this.maxBytes / 1048576) }) + '\n'); return; }
      this.buf.push(line); this.bytes += line.length;
      if (d !== this.lastMaint) this.maintain();
    } catch { /* Protokoll darf nie stören */ }
  }
  #path(d) { return join(this.dir, `agent-${d}.log`); }
  #size(d) { try { return statSync(this.#path(d)).size; } catch { return 0; } }

  flush() {
    if (!this.buf.length || !this.dir) return;
    const text = this.buf.join(''); this.buf = [];
    try { mkdirSync(this.dir, { recursive: true, mode: 0o700 }); appendFileSync(this.#path(this.day ?? dayOf(this.now())), text, { mode: 0o600 }); }
    catch { this.brokenUntil = this.now() + 60_000; } // z. B. Verzeichnis schreibgeschützt: eine Minute pausieren
  }

  /** Aufräumen (höchstens einmal je Tag nötig): frühere Tage gzip, Tage außerhalb der Aufbewahrung löschen. */
  maintain() {
    if (!this.dir) return;
    const today = dayOf(this.now()); this.lastMaint = today;
    try {
      this.flush();
      const keep = new Set(); for (let i = 0; i < this.keepDays; i++) keep.add(dayOf(this.now() - i * 86_400_000));
      let names = []; try { names = readdirSync(this.dir); } catch { return; }
      for (const n of names) {
        const m = FILE.exec(n);
        if (!m) { if (/^agent-.*\.tmp$/.test(n)) try { unlinkSync(join(this.dir, n)); } catch { /* ignorieren */ } continue; }
        const f = join(this.dir, n);
        try {
          if (!keep.has(m[1])) { unlinkSync(f); continue; }
          if (!m[2] && m[1] < today) { // abgeschlossener Tag: komprimieren (atomar über Temp-Datei)
            const gz = `${f}.gz`, tmp = `${gz}.tmp`;
            writeFileSync(tmp, gzipSync(readFileSync(f)), { mode: 0o600 }); renameSync(tmp, gz); unlinkSync(f);
          }
        } catch { /* einzelne Datei überspringen */ }
      }
    } catch { /* ignorieren */ }
  }
  /** Im Agent-Zyklus aufrufen: günstig; startet die Tagesaufräumung bei Tageswechsel auch ohne neue Ereignisse. */
  tick() { if (this.on && dayOf(this.now()) !== this.lastMaint) this.maintain(); }

  status() {
    const s = { enabled: this.on, level: this.level, keepDays: this.keepDays, maxMb: Math.round(this.maxBytes / 1048576), files: 0, bytes: 0 };
    if (!this.on) return s;
    try { for (const n of readdirSync(this.dir)) if (FILE.test(n)) { s.files++; s.bytes += statSync(join(this.dir, n)).size; } } catch { /* leer */ }
    return s;
  }
  close() { clearInterval(this.timer); this.flush(); }
}
