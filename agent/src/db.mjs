// Lokale SQLite-Datenbank des Agenten (ADR-AGENT-005): node:sqlite, WAL, synchronous=FULL, versionierte Migrationen.
// Enthält keine Provider-Zugangsdaten, keine privaten age-Schlüssel und keine Klartext-Ergebnisse.
import { DatabaseSync } from 'node:sqlite';
import { copyFileSync, existsSync, chmodSync } from 'node:fs';

const MIGRATIONS = [
  `CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
   CREATE TABLE agents (key TEXT PRIMARY KEY, paused INTEGER NOT NULL DEFAULT 0, current_version INTEGER NOT NULL, created_ms INTEGER NOT NULL, updated_ms INTEGER NOT NULL);
   CREATE TABLE agent_versions (agent_key TEXT NOT NULL REFERENCES agents(key) ON DELETE CASCADE, version INTEGER NOT NULL, definition TEXT NOT NULL, created_ms INTEGER NOT NULL, PRIMARY KEY (agent_key, version));
   CREATE TABLE schedule_state (agent_key TEXT PRIMARY KEY REFERENCES agents(key) ON DELETE CASCADE, last_window_ms INTEGER, evaluated_ms INTEGER);
   CREATE TABLE runs (
     id INTEGER PRIMARY KEY AUTOINCREMENT, agent_key TEXT NOT NULL, run_key TEXT NOT NULL, config_version INTEGER NOT NULL,
     trigger TEXT NOT NULL CHECK (trigger IN ('schedule','manual','command')), window_ms INTEGER, trigger_id TEXT,
     state TEXT NOT NULL CHECK (state IN ('scheduled','running','retry_wait','succeeded','failed','cancelled','skipped')),
     attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL, available_ms INTEGER NOT NULL,
     started_ms INTEGER, finished_ms INTEGER, error_code TEXT, cost_cents INTEGER, transfer TEXT NOT NULL DEFAULT 'none' CHECK (transfer IN ('none','pending','delivered','failed')),
     created_ms INTEGER NOT NULL, UNIQUE (agent_key, run_key));
   CREATE INDEX ix_runs_state ON runs (state, available_ms);
   CREATE INDEX ix_runs_agent ON runs (agent_key, id);
   CREATE TABLE outbox (
     id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe TEXT NOT NULL UNIQUE, kind TEXT NOT NULL CHECK (kind IN ('event','result')), agent_key TEXT NOT NULL, run_key TEXT,
     payload TEXT NOT NULL, bytes INTEGER NOT NULL, state TEXT NOT NULL CHECK (state IN ('pending','delivered','failed')),
     attempts INTEGER NOT NULL DEFAULT 0, next_ms INTEGER NOT NULL, last_error TEXT, receipt TEXT, created_ms INTEGER NOT NULL, delivered_ms INTEGER);
   CREATE INDEX ix_outbox_due ON outbox (state, next_ms);
   CREATE TABLE commands (id TEXT PRIMARY KEY, agent_key TEXT, kind TEXT NOT NULL, params TEXT NOT NULL DEFAULT '{}', expires_ms INTEGER NOT NULL,
     status TEXT NOT NULL CHECK (status IN ('applied','rejected','expired')), result_code TEXT, ack_sent INTEGER NOT NULL DEFAULT 0, received_ms INTEGER NOT NULL, applied_ms INTEGER);
   CREATE TABLE grant_state (id INTEGER PRIMARY KEY CHECK (id = 1), valid_until_ms INTEGER NOT NULL, confirmed_ms INTEGER NOT NULL);`,
  // v2: zentrale Konfiguration (ADR-PLATFORM-003/004/009)
  `ALTER TABLE agents ADD COLUMN origin TEXT NOT NULL DEFAULT 'local' CHECK (origin IN ('local','central'));
   ALTER TABLE agents ADD COLUMN central_epoch INTEGER;
   ALTER TABLE agents ADD COLUMN central_version INTEGER;
   ALTER TABLE agents ADD COLUMN retiring INTEGER NOT NULL DEFAULT 0;
   CREATE TABLE central_state (id INTEGER PRIMARY KEY CHECK (id = 1), applied_version INTEGER NOT NULL DEFAULT 0, checksum TEXT, state TEXT NOT NULL DEFAULT 'none', error TEXT, detail TEXT,
     pending TEXT, pending_version INTEGER, released TEXT NOT NULL DEFAULT '[]', providers TEXT NOT NULL DEFAULT '[]', users TEXT NOT NULL DEFAULT '[]', updated_ms INTEGER);
   INSERT INTO central_state (id) VALUES (1);
   CREATE TABLE trust_allow (kind TEXT NOT NULL CHECK (kind IN ('endpoint','source')), value TEXT NOT NULL, created_ms INTEGER NOT NULL, PRIMARY KEY (kind, value));`,
  // v3: lokales Audit der Oberfläche (ADR-PLATFORM-006)
  `CREATE TABLE audit (id INTEGER PRIMARY KEY AUTOINCREMENT, ts_ms INTEGER NOT NULL, actor TEXT NOT NULL, role TEXT, action TEXT NOT NULL, target TEXT, outcome TEXT NOT NULL);`,
  // v4: zentrale MCP-Wünsche (nur Anzeige; Freigabe und Durchsetzung bleiben lokal)
  `ALTER TABLE central_state ADD COLUMN mcp TEXT NOT NULL DEFAULT '[]';`,
  // v5: lokale Freigabe auch für öffentliche Empfängerschlüssel (ADR-UX-005)
  `CREATE TABLE trust_allow_new (kind TEXT NOT NULL CHECK (kind IN ('endpoint','source','recipient')), value TEXT NOT NULL, created_ms INTEGER NOT NULL, PRIMARY KEY (kind, value));
   INSERT INTO trust_allow_new SELECT kind, value, created_ms FROM trust_allow; DROP TABLE trust_allow; ALTER TABLE trust_allow_new RENAME TO trust_allow;`,
  // v6: Azure-Queue-Konfiguration (nur Bezeichner) und lokaler Eingang für Aufträge (Idempotenz, ADR-CONNECT-012)
  `ALTER TABLE central_state ADD COLUMN azure TEXT NOT NULL DEFAULT 'null';
   CREATE TABLE job_inbox (job_id TEXT PRIMARY KEY, op TEXT NOT NULL, state TEXT NOT NULL CHECK (state IN ('received','running','done','failed','poison')), code TEXT, input TEXT NOT NULL DEFAULT '{}', received_ms INTEGER NOT NULL, updated_ms INTEGER NOT NULL);`,
  // v7: Ereignisprotokoll der Queue-Abfrage (nur Art, kurze Angabe, Auftrags-ID; nie Nachrichteninhalt)
  `CREATE TABLE queue_events (id INTEGER PRIMARY KEY AUTOINCREMENT, at_ms INTEGER NOT NULL, kind TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', job_id TEXT);`,
  // v8: Zustellart je Auftrag (ADR-CONNECT-013): 'encrypted' (age, Standard) oder 'plain' (öffentliche MCP-Aufträge, wenn BlogSite es anordnet)
  `ALTER TABLE job_inbox ADD COLUMN delivery TEXT NOT NULL DEFAULT 'encrypted';`,
  // v9: Batch-Verfolgung (ADR-AI-003): je Auftrag genau ein Batch (Idempotenzschlüssel), Provider-Batch-ID persistent, Zustandsfolge
  `CREATE TABLE batches (id INTEGER PRIMARY KEY AUTOINCREMENT, idem_key TEXT NOT NULL UNIQUE, agent_key TEXT NOT NULL, provider TEXT NOT NULL, provider_batch_id TEXT, state TEXT NOT NULL CHECK (state IN ('prepared','submitted','in_progress','completed','failed','expired','cancelled')), payload_sha256 TEXT NOT NULL, snapshot TEXT NOT NULL, result TEXT, error_code TEXT, created_ms INTEGER NOT NULL, updated_ms INTEGER NOT NULL);`,
];
export const SCHEMA_VERSION = MIGRATIONS.length;

export class Db {
  constructor(path) {
    this.path = path;
    const existed = path !== ':memory:' && existsSync(path);
    this.sql = new DatabaseSync(path);
    if (path !== ':memory:') { try { chmodSync(path, 0o600); } catch { /* Windows */ } }
    this.sql.exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;');
    const v = this.sql.prepare('PRAGMA user_version').get().user_version;
    if (v > SCHEMA_VERSION) throw new Error(`Datenbankversion ${v} ist neuer als dieses Programm (${SCHEMA_VERSION}); bitte das Image aktualisieren`);
    if (existed && v < SCHEMA_VERSION && v > 0) { this.sql.exec('PRAGMA wal_checkpoint(TRUNCATE)'); copyFileSync(path, `${path}.bak-v${v}`); } // Sicherung vor der Migration
    for (let i = v; i < SCHEMA_VERSION; i++) {
      this.sql.exec('BEGIN IMMEDIATE');
      try { this.sql.exec(MIGRATIONS[i]); this.sql.exec(`PRAGMA user_version=${i + 1}`); this.sql.exec('COMMIT'); } catch (e) { this.sql.exec('ROLLBACK'); throw e; }
    }
  }
  get version() { return this.sql.prepare('PRAGMA user_version').get().user_version; }
  run(q, ...a) { return this.sql.prepare(q).run(...a); }
  get(q, ...a) { return this.sql.prepare(q).get(...a); }
  all(q, ...a) { return this.sql.prepare(q).all(...a); }
  /** Transaktion mit sofortiger Schreibsperre; wirft weiter und rollt zurück. */
  tx(fn) {
    this.sql.exec('BEGIN IMMEDIATE');
    try { const r = fn(); this.sql.exec('COMMIT'); return r; } catch (e) { try { this.sql.exec('ROLLBACK'); } catch { /* schon zurückgerollt */ } throw e; }
  }
  /** Konsistente Sicherung im laufenden Betrieb (ADR-AGENT-005 Nr. 8). */
  async backup(target) { const { backup } = await import('node:sqlite'); await backup(this.sql, target); }
  close() { this.sql.close(); }
}
