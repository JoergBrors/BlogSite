// Persönliche Anmeldung an der lokalen Oberfläche (ADR-PLATFORM-006/009): OIDC Authorization Code + PKCE direkt gegen Microsoft Entra ID.
// Der Agent hält kein Client-Geheimnis (öffentlicher Client). Tenant- und Client-ID sind keine Geheimnisse. Tokenprüfung mit `jose`
// (Signatur, Aussteller, Zielgruppe, Ablauf, Nonce, Mandant); keine eigene Kryptografie. Berechtigt ist nur, wer in der zentral
// gepflegten Benutzerliste dieser Runtime steht; die Liste gilt offline höchstens USERS_TTL_MS nach der letzten erfolgreichen Synchronisation.
import { createHash, randomBytes, scryptSync, timingSafeEqual } from 'node:crypto';
import { createLocalJWKSet, jwtVerify } from 'jose';

export const USERS_TTL_MS = 12 * 3600_000; // Offline-Begrenzung der Benutzerliste
export const SESSION_ABSOLUTE_MS = 4 * 3600_000;
export const SESSION_IDLE_MS = 30 * 60_000;
const GUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const LOGIN_BASE = 'https://login.microsoftonline.com';
const b64u = (b) => Buffer.from(b).toString('base64url');
const eq = (a, b) => { const x = Buffer.from(String(a)), y = Buffer.from(String(b)); return x.length === y.length && timingSafeEqual(x, y); };

/** Rechte je Rolle der lokalen Oberfläche: admin alles, operator Läufe steuern, viewer nur lesen. */
export const OPERATOR_POSTS = ['/agents/run', '/agents/pause', '/agents/resume', '/agents/cancel', '/outbox/retry', '/test'];
export const mayPost = (role, path) => path === '/auth/logout' || path === '/theme' || role === 'admin' || (role === 'operator' && OPERATOR_POSTS.includes(path));

export class Audit {
  constructor(db, now = Date.now) { this.db = db; this.now = now; }
  log(actor, role, action, target, outcome) {
    this.db.run('INSERT INTO audit (ts_ms, actor, role, action, target, outcome) VALUES (?,?,?,?,?,?)', this.now(), String(actor).slice(0, 64), role ? String(role).slice(0, 16) : null, String(action).slice(0, 40), target ? String(target).slice(0, 80) : null, String(outcome).slice(0, 40));
    this.db.run('DELETE FROM audit WHERE id <= (SELECT MAX(id) FROM audit) - 2000'); // begrenzter Umfang
  }
  recent(n = 30) { return this.db.all('SELECT ts_ms, actor, role, action, target, outcome FROM audit ORDER BY id DESC LIMIT ?', n); }
}

export class LocalAuth {
  constructor({ store, db, central, audit, fetchImpl = fetch, now = Date.now, port, authorityBase = LOGIN_BASE, env = process.env }) {
    Object.assign(this, { store, db, central, audit, fetchImpl, now, port, authorityBase, env });
    this.pending = new Map(); this.fails = []; this.jwks = null;
  }

  config() {
    const c = this.store.state().auth ?? {};
    const tenantId = c.tenantId ?? this.env.AGENT_OIDC_TENANT, clientId = c.clientId ?? this.env.AGENT_OIDC_CLIENT;
    return GUID.test(tenantId ?? '') && GUID.test(clientId ?? '') ? { tenantId: tenantId.toLowerCase(), clientId: clientId.toLowerCase() } : null;
  }
  configured() { return !!this.config(); }
  setConfig(tenantId, clientId) {
    if (!GUID.test(tenantId) || !GUID.test(clientId)) throw new Error('Tenant-ID und Client-ID müssen GUIDs sein (aus der Entra-App-Registrierung; keine Geheimnisse).');
    this.store.patchState({ auth: { ...(this.store.state().auth ?? {}), tenantId: tenantId.toLowerCase(), clientId: clientId.toLowerCase() } }); this.jwks = null;
  }

  /** Benutzerliste der Runtime (zentral gepflegt) mit Aktualität. */
  users() {
    const list = this.central?.state().users ?? [];
    const ok = Number(this.db.get("SELECT value FROM meta WHERE key = 'users_ok_ms'")?.value ?? 0);
    return { list, fresh: ok > 0 && this.now() - ok <= USERS_TTL_MS, lastOkMs: ok || null };
  }
  /** Ist die persönliche Anmeldung maßgeblich? Dann wird der Start-Token nicht mehr als Zugang akzeptiert (Recovery bleibt). */
  oidcActive() { return this.configured() && this.users().list.some((u) => u.role === 'admin'); }
  roleOf(oid) { const { list, fresh } = this.users(); const u = list.find((x) => x.oid === oid); if (!u) return { error: 'not_authorized' }; if (!fresh) return { error: 'offline_expired' }; return { role: u.role }; }

  /** Anmeldung beginnen: PKCE (S256), State und Nonce serverseitig gemerkt, 10 Minuten gültig. */
  begin() {
    const c = this.config(); if (!c) throw new Error('Anmeldung nicht eingerichtet');
    for (const [k, v] of this.pending) if (v.exp < this.now()) this.pending.delete(k);
    if (this.pending.size > 50) throw new Error('Zu viele offene Anmeldungen');
    const state = b64u(randomBytes(24)), nonce = b64u(randomBytes(24)), verifier = b64u(randomBytes(48));
    this.pending.set(state, { verifier, nonce, exp: this.now() + 600_000 });
    const q = new URLSearchParams({ client_id: c.clientId, response_type: 'code', redirect_uri: this.redirectUri(), response_mode: 'query', scope: 'openid', state, nonce, code_challenge: b64u(createHash('sha256').update(verifier).digest()), code_challenge_method: 'S256', prompt: 'select_account' });
    return `${this.authorityBase}/${c.tenantId}/oauth2/v2.0/authorize?${q}`;
  }
  redirectUri() { return `http://localhost:${this.port}/auth/callback`; }

  /** @returns {Promise<{actor:string, role:string}>} @throws Error mit code */
  async finish(code, state) {
    const p = this.pending.get(state); this.pending.delete(state);
    const fail = (c) => Object.assign(new Error(c), { code: c });
    if (!p || p.exp < this.now() || typeof code !== 'string' || !code) throw fail('state');
    const c = this.config(); if (!c) throw fail('not_configured');
    let tok;
    try {
      const r = await this.fetchImpl(`${this.authorityBase}/${c.tenantId}/oauth2/v2.0/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ client_id: c.clientId, grant_type: 'authorization_code', code, redirect_uri: this.redirectUri(), code_verifier: p.verifier, scope: 'openid' }) });
      if (!r.ok) throw fail('token');
      tok = await r.json();
    } catch (e) { throw e.code ? e : fail('token'); }
    if (typeof tok?.id_token !== 'string') throw fail('token');
    let claims;
    try {
      const { payload } = await jwtVerify(tok.id_token, await this.#keys(c), { issuer: `${LOGIN_BASE}/${c.tenantId}/v2.0`, audience: c.clientId, algorithms: ['RS256'], clockTolerance: 60, currentDate: new Date(this.now()) });
      claims = payload;
    } catch { throw fail('invalid_token'); }
    if (claims.tid !== c.tenantId || !eq(claims.nonce ?? '', p.nonce) || typeof claims.oid !== 'string' || !/^[A-Za-z0-9._-]{1,64}$/.test(claims.oid)) throw fail('invalid_token');
    const r = this.roleOf(claims.oid);
    if (r.error) { this.audit?.log(claims.oid, null, 'login', null, r.error); throw fail(r.error); }
    this.audit?.log(claims.oid, r.role, 'login', null, 'ok');
    return { actor: claims.oid, role: r.role };
  }
  async #keys(c) {
    if (!this.jwks || this.jwks.exp < this.now()) {
      const r = await this.fetchImpl(`${this.authorityBase}/${c.tenantId}/discovery/v2.0/keys`); if (!r.ok) throw new Error('jwks');
      this.jwks = { set: createLocalJWKSet(await r.json()), exp: this.now() + 3600_000 };
    }
    return this.jwks.set;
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
