// Persönliche Anmeldung an der lokalen Oberfläche (ADR-IAM-011..014): Agent-Benutzer melden sich auf der BlogSite-Seite mit Passwort und E-Mail-Code an
// (kein Entra ID). Die Seite leitet mit einem einmaligen Autorisierungscode (PKCE, S256) an http://localhost:<Port>/auth/callback zurück; der Agent löst
// den Code über seinen zertifikatsgebundenen Connect-Kanal ein. Dadurch ist der Code an genau diese Runtime gebunden, und auf dem Server ist kein
// Signierschlüssel nötig. Berechtigt ist nur, wer in der zentral gepflegten Benutzerliste dieser Runtime steht (mit passender Sitzungsversion);
// ohne Synchronisation innerhalb von USERS_TTL_MS endet jede Sitzung (nur der Recovery-Zugang bleibt).
import { createHash, randomBytes, scryptSync, timingSafeEqual } from 'node:crypto';

export const USERS_TTL_MS = 30 * 60_000; // Offline-Begrenzung: Berechtigungen müssen online bestätigt sein
export const SESSION_ABSOLUTE_MS = 8 * 3600_000;
export const SESSION_IDLE_MS = 30 * 60_000;
const b64u = (b) => Buffer.from(b).toString('base64url');
const eq = (a, b) => { const x = Buffer.from(String(a)), y = Buffer.from(String(b)); return x.length === y.length && timingSafeEqual(x, y); };

export const ROLES = ['runtime_admin', 'workload_admin', 'operator', 'provider_admin', 'mcp_admin', 'security_admin', 'auditor', 'viewer'];
export const ROLE_LABELS = { runtime_admin: 'Runtime Administrator', workload_admin: 'Workload Administrator', operator: 'Operator', provider_admin: 'Provider Administrator', mcp_admin: 'MCP Administrator', security_admin: 'Security Administrator', auditor: 'Auditor', viewer: 'Viewer', admin: 'Administrator (lokal)' };
/** Rechte je Rolle der lokalen Oberfläche (deny by default). `admin` ist der lokale Start-Token/Recovery-Zugang. */
export const OPERATOR_POSTS = ['/agents/run', '/agents/pause', '/agents/resume', '/agents/cancel', '/outbox/retry', '/test'];
const PREFIX = { workload_admin: ['/agents/'], provider_admin: ['/provider'], mcp_admin: ['/mcp/'], security_admin: ['/central/', '/auth/recovery-set'] };
export const isAdmin = (role) => role === 'admin' || role === 'runtime_admin';
export const mayPost = (role, path) => path === '/auth/logout' || path === '/theme' || isAdmin(role)
  || (['operator', 'workload_admin'].includes(role) && OPERATOR_POSTS.includes(path)) || (PREFIX[role] ?? []).some((p) => path.startsWith(p));
/** Darf die Rolle das Audit-Protokoll lesen? */
export const mayAudit = (role) => isAdmin(role) || ['security_admin', 'auditor'].includes(role);

export class Audit {
  constructor(db, now = Date.now) { this.db = db; this.now = now; }
  log(actor, role, action, target, outcome) {
    this.db.run('INSERT INTO audit (ts_ms, actor, role, action, target, outcome) VALUES (?,?,?,?,?,?)', this.now(), String(actor).slice(0, 64), role ? String(role).slice(0, 16) : null, String(action).slice(0, 40), target ? String(target).slice(0, 80) : null, String(outcome).slice(0, 40));
    this.db.run('DELETE FROM audit WHERE id <= (SELECT MAX(id) FROM audit) - 2000'); // begrenzter Umfang
  }
  recent(n = 30) { return this.db.all('SELECT ts_ms, actor, role, action, target, outcome FROM audit ORDER BY id DESC LIMIT ?', n); }
}

export class LocalAuth {
  constructor({ store, db, central, audit, conn, now = Date.now, port, env = process.env }) {
    Object.assign(this, { store, db, central, audit, conn, now, port, env });
    this.pending = new Map(); this.fails = [];
  }

  /** Persönliche Anmeldung ist möglich, sobald die Runtime gekoppelt ist. */
  configured() { return !!(this.conn?.paired && this.store.state().connectionId); }

  /** Benutzerliste der Runtime (zentral gepflegt) mit Aktualität. */
  users() {
    const list = this.central?.state().users ?? [];
    const ok = Number(this.db.get("SELECT value FROM meta WHERE key = 'users_ok_ms'")?.value ?? 0);
    return { list, fresh: ok > 0 && this.now() - ok <= USERS_TTL_MS, lastOkMs: ok || null };
  }
  /** Ist die persönliche Anmeldung maßgeblich? Dann wird der Start-Token nicht mehr als Zugang akzeptiert (Recovery bleibt). */
  loginActive() { return this.configured() && this.users().list.some((u) => u.role === 'runtime_admin'); }
  roleOf(oid) { const { list, fresh } = this.users(); const u = list.find((x) => x.oid === oid); if (!u) return { error: 'not_authorized' }; if (!fresh) return { error: 'offline_expired' }; return { role: u.role, sv: u.sv, name: u.name }; }
  /** Ist eine bestehende Sitzung weiterhin berechtigt (Rolle, Sperre, Widerruf, Aktualität)? @returns {{role:string}|null} */
  revalidate(sess) {
    if (!sess.oid) return { role: sess.role }; // lokaler Zugang (Start-Token, Recovery)
    const r = this.roleOf(sess.oid);
    if (r.error || r.sv !== sess.sv) return null;
    return { role: r.role };
  }

  /** Anmeldung beginnen: PKCE (S256) und State serverseitig gemerkt, 10 Minuten gültig. @returns {string} Adresse der Anmeldeseite auf BlogSite */
  begin() {
    if (!this.configured()) throw new Error('Anmeldung nicht möglich: Runtime ist nicht gekoppelt');
    for (const [k, v] of this.pending) if (v.exp < this.now()) this.pending.delete(k);
    if (this.pending.size > 50) throw new Error('Zu viele offene Anmeldungen');
    const state = b64u(randomBytes(24)), verifier = b64u(randomBytes(48));
    this.pending.set(state, { verifier, exp: this.now() + 600_000 });
    const q = new URLSearchParams({ rt: String(this.store.state().connectionId), state, challenge: b64u(createHash('sha256').update(verifier).digest()), redirect: this.redirectUri() });
    if (process.env.AGENT_DEBUG) console.log(`[agent:debug] Anmeldung: Server=${this.store.state().baseUrl} Verbindung=${this.store.state().connectionId} Redirect=${this.redirectUri()} (state/challenge nicht protokolliert)`);
    return `${this.store.state().baseUrl}/auth/agent?${q}`;
  }
  redirectUri() { return `http://localhost:${this.port}/auth/callback`; }

  /** @returns {Promise<{actor:string, role:string, oid:string, sv:number}>} @throws Error mit code */
  async finish(code, state) {
    const p = this.pending.get(state); this.pending.delete(state);
    const fail = (c) => Object.assign(new Error(c), { code: c });
    if (!p || p.exp < this.now() || typeof code !== 'string' || !code) throw fail('state');
    let r;
    try { r = await this.conn.request('POST', '/api/connect/agent/auth/exchange', { code, verifier: p.verifier }); } catch { throw fail('exchange'); }
    const u = r?.body?.user;
    if (r?.status !== 200 || typeof u?.oid !== 'string' || !/^au-\d{1,9}$/.test(u.oid)) throw fail('exchange');
    const local = this.roleOf(u.oid); // die lokal bestätigte Liste ist maßgeblich (noch nicht synchronisiert → später erneut versuchen)
    if (local.error) { this.audit?.log(u.oid, null, 'login', null, local.error); throw fail(local.error === 'not_authorized' ? 'not_synced' : local.error); }
    this.audit?.log(u.oid, local.role, 'login', null, 'ok');
    return { actor: local.name ?? u.name ?? u.oid, oid: u.oid, role: local.role, sv: local.sv };
  }

  /** Recovery-Zugang für den Notfall (Entra nicht erreichbar, Liste leer/abgelaufen): Passphrase wird einmal angezeigt, nur der scrypt-Hash bleibt. */
  setRecovery() {
    const pass = b64u(randomBytes(18)), salt = randomBytes(16);
    this.store.patchState({ auth: { ...(this.store.state().auth ?? {}), recovery: { salt: salt.toString('hex'), hash: scryptSync(pass, salt, 32).toString('hex') } } });
    return pass;
  }
  hasRecovery() { return !!this.store.state().auth?.recovery; }
  verifyRecovery(pass) {
    const t = this.now(); this.fails = this.fails.filter((x) => t - x < 600_000);
    if (this.fails.length >= 5) return 'locked';
    const r = this.store.state().auth?.recovery;
    if (!r || typeof pass !== 'string' || !eq(scryptSync(pass, Buffer.from(r.salt, 'hex'), 32).toString('hex'), r.hash)) { this.fails.push(t); this.audit?.log('recovery', null, 'login', null, 'denied'); return 'denied'; }
    this.audit?.log('recovery', 'admin', 'login', null, 'ok');
    return 'ok';
  }
}
