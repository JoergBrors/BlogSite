// Lokale, dauerhafte Datenbasis des Catalog-Workers (ADR-CATALOG-029): zuletzt erfolgreich gelesene Datensätze je Quelle und deren Zustand.
// Eigene SQLite-Datei im Datenordner (gleiche Technik wie ADR-AGENT-005, Rechte 0600, `PRAGMA user_version`-Schritte mit Sicherung). Sie überlebt Neustarts
// und HTTP 304; Fehler und `not_modified` ersetzen sie nie. Private Catalogs bleiben ausschließlich hier (nie auf STRATO); keine Zugangsdaten.
import { DatabaseSync } from 'node:sqlite';
import { existsSync, chmodSync, copyFileSync } from 'node:fs';
import { createHash } from 'node:crypto';

const MIGRATIONS = [
  `CREATE TABLE src_records (catalog TEXT NOT NULL, source TEXT NOT NULL, ext_id TEXT NOT NULL, rec TEXT NOT NULL, hash TEXT NOT NULL, seen_ms INTEGER NOT NULL, PRIMARY KEY (catalog, source, ext_id));
   CREATE TABLE src_state (catalog TEXT NOT NULL, source TEXT NOT NULL, state TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, def_hash TEXT, at_ms INTEGER NOT NULL, ok_ms INTEGER, PRIMARY KEY (catalog, source));`,
  // Version 2 (ADR-CATALOG-029): persistente Anreicherungs-Warteschlange und Ausgang (Übertragung mit Quittung, Wiederholung)
  `CREATE TABLE enrich_queue (catalog TEXT NOT NULL, source TEXT NOT NULL, ext_id TEXT NOT NULL, rule TEXT NOT NULL, state TEXT NOT NULL, config_hash TEXT, attempts INTEGER NOT NULL DEFAULT 0, next_ms INTEGER NOT NULL DEFAULT 0, last_ok_ms INTEGER, code TEXT, updated_ms INTEGER NOT NULL, PRIMARY KEY (catalog, source, ext_id, rule));
   CREATE INDEX ix_eq_due ON enrich_queue (catalog, state, next_ms);
   CREATE TABLE enrich_outbox (okey TEXT PRIMARY KEY, catalog TEXT NOT NULL, payload TEXT NOT NULL, tries INTEGER NOT NULL DEFAULT 0, next_ms INTEGER NOT NULL DEFAULT 0, created_ms INTEGER NOT NULL);
   CREATE INDEX ix_eo_due ON enrich_outbox (catalog, next_ms);`,
  // Version 3 (ADR-CATALOG-031): Auswertungs-Hash je Paar (welche Konfiguration/Inhalt/Adapter wurde ausgewertet)
  `ALTER TABLE enrich_queue ADD COLUMN eval_hash TEXT; ALTER TABLE enrich_queue ADD COLUMN parts TEXT; ALTER TABLE enrich_queue ADD COLUMN content_hash TEXT; ALTER TABLE enrich_queue ADD COLUMN evaluated_ms INTEGER; ALTER TABLE enrich_queue ADD COLUMN attempt_ms INTEGER;`,
];
export const LOCAL_SCHEMA_VERSION = MIGRATIONS.length;
export const MAX_LOCAL_RECORDS = 5000; // je Quelle (entspricht dem Grenzwert der Engine)

const sha = (s) => createHash('sha256').update(s).digest('hex');
/** Hash der für die Datensätze relevanten Quellendefinition (URL, Typ, Regeln); Name/Aktivierung zählen nicht. */
export const sourceHash = (s) => { const { id, name, enabled, ...rest } = s ?? {}; return sha(JSON.stringify(rest)).slice(0, 16); }; // eslint-disable-line no-unused-vars

export class LocalStore {
  /** @param {string} path Dateipfad oder ':memory:'. Dateien werden je Zugriff geöffnet und wieder geschlossen (keine dauerhaft offene Sperre, z. B. unter Windows beim Aufräumen). */
  constructor(path = ':memory:') {
    this.path = path; this.mem = path === ':memory:' ? this.#open() : null;
    if (!this.mem) this.#use(() => 0); // Schema anlegen/migrieren
  }
  #open() {
    const path = this.path; const existed = path !== ':memory:' && existsSync(path);
    const sql = new DatabaseSync(path);
    if (path !== ':memory:') { try { chmodSync(path, 0o600); } catch { /* Windows */ } }
    sql.exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA busy_timeout=5000;');
    const v = sql.prepare('PRAGMA user_version').get().user_version;
    if (v > LOCAL_SCHEMA_VERSION) { sql.close(); throw new Error(`catalogs-local.db Version ${v} ist neuer als dieses Programm (${LOCAL_SCHEMA_VERSION})`); }
    if (existed && v > 0 && v < LOCAL_SCHEMA_VERSION) { sql.exec('PRAGMA wal_checkpoint(TRUNCATE)'); copyFileSync(path, `${path}.bak-v${v}`); }
    for (let i = v; i < LOCAL_SCHEMA_VERSION; i++) { sql.exec('BEGIN IMMEDIATE'); try { sql.exec(MIGRATIONS[i]); sql.exec(`PRAGMA user_version=${i + 1}`); sql.exec('COMMIT'); } catch (e) { sql.exec('ROLLBACK'); sql.close(); throw e; } }
    return sql;
  }
  #use(fn) { if (this.mem) return fn(this.mem); const sql = this.#open(); try { return fn(sql); } finally { try { sql.exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch { /* egal */ } sql.close(); } }
  close() { if (this.mem) { try { this.mem.close(); } catch { /* bereits geschlossen */ } this.mem = null; } }

  /** @returns {{state:string, n:number, defHash:string|null, atMs:number, okMs:number|null}|null} */
  state(catalog, source) {
    const r = this.#use((sql) => sql.prepare('SELECT state, n, def_hash, at_ms, ok_ms FROM src_state WHERE catalog = ? AND source = ?').get(catalog, source));
    return r ? { state: r.state, n: r.n, defHash: r.def_hash, atMs: r.at_ms, okMs: r.ok_ms } : null;
  }
  /** Zuletzt erfolgreich gelesene Datensätze (leer, wenn nie erfolgreich gelesen). */
  records(catalog, source) {
    return this.#use((sql) => sql.prepare('SELECT rec FROM src_records WHERE catalog = ? AND source = ? ORDER BY rowid').all(catalog, source)).map((r) => JSON.parse(r.rec));
  }
  /** Eine Quelle wurde erfolgreich gelesen (auch leer): Datensätze atomar ersetzen. */
  replace(catalog, source, records, { now, defHash = null } = {}) {
    const list = (records ?? []).slice(0, MAX_LOCAL_RECORDS);
    this.#use((sql) => {
      sql.exec('BEGIN IMMEDIATE');
      try {
        sql.prepare('DELETE FROM src_records WHERE catalog = ? AND source = ?').run(catalog, source);
        const ins = sql.prepare('INSERT OR REPLACE INTO src_records (catalog, source, ext_id, rec, hash, seen_ms) VALUES (?,?,?,?,?,?)');
        for (const r of list) { const j = JSON.stringify(r); ins.run(catalog, source, String(r.external_id ?? '').slice(0, 190), j, sha(j).slice(0, 32), now); }
        sql.prepare('INSERT OR REPLACE INTO src_state (catalog, source, state, n, def_hash, at_ms, ok_ms) VALUES (?,?,?,?,?,?,?)').run(catalog, source, list.length ? 'ok' : 'empty', list.length, defHash, now, now);
        sql.exec('COMMIT');
      } catch (e) { sql.exec('ROLLBACK'); throw e; }
    });
  }
  /** `not_modified` oder Fehler: Datensätze bleiben, nur der Versuch wird vermerkt. */
  touch(catalog, source, state, { now, defHash = null } = {}) {
    const cur = this.state(catalog, source);
    this.#use((sql) => sql.prepare('INSERT OR REPLACE INTO src_state (catalog, source, state, n, def_hash, at_ms, ok_ms) VALUES (?,?,?,?,?,?,?)')
      .run(catalog, source, state, cur?.n ?? 0, defHash ?? cur?.defHash ?? null, now, state === 'not_modified' ? now : (cur?.okMs ?? null)));
  }
  /** Datenbasis einer Quelle verwerfen (z. B. nach Änderung der Quellendefinition). */
  wipe(catalog, source) {
    this.#use((sql) => { sql.prepare('DELETE FROM src_records WHERE catalog = ? AND source = ?').run(catalog, source); sql.prepare('DELETE FROM src_state WHERE catalog = ? AND source = ?').run(catalog, source); });
  }

  // ---- Warteschlange (ADR-CATALOG-029) ----
  /** Zustandszeilen eines Catalogs als Map `source|ext_id|rule` → Zeile. */
  queueRows(catalog) {
    const m = new Map();
    for (const r of this.#use((sql) => sql.prepare('SELECT source, ext_id, rule, state, config_hash, attempts, next_ms, last_ok_ms, code, eval_hash, parts, content_hash, evaluated_ms, attempt_ms FROM enrich_queue WHERE catalog = ?').all(catalog))) {
      m.set(`${r.source}|${r.ext_id}|${r.rule}`, { source: r.source, extId: r.ext_id, rule: r.rule, state: r.state, configHash: r.config_hash, attempts: r.attempts, nextMs: r.next_ms, lastOkMs: r.last_ok_ms, code: r.code, evalHash: r.eval_hash, parts: r.parts, contentHash: r.content_hash, evaluatedMs: r.evaluated_ms, attemptMs: r.attempt_ms });
    }
    return m;
  }
  /** @param {{source:string, extId:string, rule:string, state:string, configHash?:string|null, attempts?:number, nextMs?:number, lastOkMs?:number|null, code?:string|null}[]} rows */
  queuePut(catalog, rows, now) {
    this.#use((sql) => {
      sql.exec('BEGIN IMMEDIATE');
      try {
        const q = sql.prepare('INSERT OR REPLACE INTO enrich_queue (catalog, source, ext_id, rule, state, config_hash, attempts, next_ms, last_ok_ms, code, updated_ms, eval_hash, parts, content_hash, evaluated_ms, attempt_ms) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        for (const r of rows) q.run(catalog, r.source, String(r.extId).slice(0, 190), r.rule, r.state, r.configHash ?? null, r.attempts ?? 0, r.nextMs ?? 0, r.lastOkMs ?? null, r.code ?? null, now, r.evalHash ?? null, r.parts ?? null, r.contentHash ?? null, r.evaluatedMs ?? null, r.attemptMs ?? null);
        sql.exec('COMMIT');
      } catch (e) { sql.exec('ROLLBACK'); throw e; }
    });
  }
  /** Nach Neustart: unterbrochene Läufe (`running`) wieder aufnehmen (wie ADR-AGENT-005, Wiederherstellung). */
  queueResumeRunning() { return this.#use((sql) => Number(sql.prepare("UPDATE enrich_queue SET state = 'pending', next_ms = 0 WHERE state = 'running'").run().changes)); }
  /** Zähler je Zustand (Monitoring). */
  queueStats(catalog) {
    const o = {};
    for (const r of this.#use((sql) => sql.prepare('SELECT state, COUNT(*) AS n FROM enrich_queue WHERE catalog = ? GROUP BY state').all(catalog))) o[r.state] = r.n;
    return o;
  }
  queuePrune(olderThanMs) { return this.#use((sql) => Number(sql.prepare('DELETE FROM enrich_queue WHERE updated_ms < ?').run(olderThanMs).changes)); }

  // ---- Ausgang: Ergebnisse, die der Server noch nicht quittiert hat ----
  outboxPut(catalog, items, now) {
    this.#use((sql) => {
      sql.exec('BEGIN IMMEDIATE');
      try {
        const q = sql.prepare('INSERT OR REPLACE INTO enrich_outbox (okey, catalog, payload, tries, next_ms, created_ms) VALUES (?,?,?,?,0,?)');
        for (const it of items) q.run(it.key, catalog, JSON.stringify(it), 0, now);
        sql.exec('COMMIT');
      } catch (e) { sql.exec('ROLLBACK'); throw e; }
    });
  }
  outboxDue(catalog, now, limit = 50) {
    return this.#use((sql) => sql.prepare('SELECT okey, payload, tries, created_ms FROM enrich_outbox WHERE catalog = ? AND next_ms <= ? ORDER BY created_ms LIMIT ?').all(catalog, now, limit))
      .map((r) => ({ key: r.okey, item: JSON.parse(r.payload), tries: r.tries, createdMs: r.created_ms }));
  }
  outboxDone(keys) { if (keys.length) this.#use((sql) => { const q = sql.prepare('DELETE FROM enrich_outbox WHERE okey = ?'); for (const k of keys) q.run(k); }); }
  outboxRetry(keys, nextMs) { if (keys.length) this.#use((sql) => { const q = sql.prepare('UPDATE enrich_outbox SET tries = tries + 1, next_ms = ? WHERE okey = ?'); for (const k of keys) q.run(nextMs, k); }); }
  outboxCount(catalog) { return this.#use((sql) => sql.prepare('SELECT COUNT(*) AS n FROM enrich_outbox WHERE catalog = ?').get(catalog).n); }
}
