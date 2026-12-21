// OAuth 2.1 (Authorization Code + PKCE S256) für ausgehende MCP-Verbindungen (ADR-CONNECT-011): läuft nur auf der Runtime,
// Tokens liegen nur im lokalen Datenordner (Datei 0600) und werden weder gemeldet noch geloggt.
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync, writeFileSync, renameSync, chmodSync } from 'node:fs';
import { join } from 'node:path';
import { safeFetch } from './ssrf.mjs';

const b64u = (b) => Buffer.from(b).toString('base64url');
export const newVerifier = () => b64u(randomBytes(48));
export const challengeOf = (v) => b64u(createHash('sha256').update(v).digest());
export const newState = () => b64u(randomBytes(24));

/** Protected-Resource-Metadata → Authorization-Server-Metadata. @param {{allowHosts:string[], fetchImpl?:Function, resolve?:Function}} o */
export async function discoverOAuth(resourceUrl, o) {
  const u = new URL(resourceUrl);
  const getJson = async (url) => { const r = await safeFetch(url, { ...o, headers: { accept: 'application/json' }, maxBytes: 200_000 }); if (r.status !== 200) throw new Error('Metadaten nicht abrufbar'); return JSON.parse(r.text); };
  const pr = await getJson(`${u.origin}/.well-known/oauth-protected-resource${u.pathname === '/' ? '' : u.pathname}`);
  const issuer = Array.isArray(pr.authorization_servers) ? pr.authorization_servers[0] : null;
  if (typeof issuer !== 'string') throw new Error('Kein Authorization Server angegeben');
  const iu = new URL(issuer);
  const as = await getJson(`${iu.origin}/.well-known/oauth-authorization-server${iu.pathname === '/' ? '' : iu.pathname}`);
  if (as.issuer !== issuer) throw new Error('Issuer stimmt nicht überein'); // Schutz vor Metadaten-Umlenkung
  if (!Array.isArray(as.code_challenge_methods_supported) || !as.code_challenge_methods_supported.includes('S256')) throw new Error('Server unterstützt kein PKCE S256');
  for (const k of ['authorization_endpoint', 'token_endpoint']) if (new URL(as[k]).protocol !== 'https:') throw new Error('Endpunkt nicht https');
  return { resource: pr.resource ?? resourceUrl, issuer, authorization_endpoint: as.authorization_endpoint, token_endpoint: as.token_endpoint, registration_endpoint: as.registration_endpoint ?? null, scopes: pr.scopes_supported ?? [] };
}

export function buildAuthUrl(meta, { clientId, redirectUri, scope, state, verifier }) {
  const u = new URL(meta.authorization_endpoint);
  for (const [k, v] of Object.entries({ response_type: 'code', client_id: clientId, redirect_uri: redirectUri, state, code_challenge: challengeOf(verifier), code_challenge_method: 'S256', resource: meta.resource, ...(scope ? { scope } : {}) })) u.searchParams.set(k, v);
  return u.href;
}

async function tokenCall(meta, params, o) {
  const r = await safeFetch(meta.token_endpoint, { ...o, method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded', accept: 'application/json' }, body: new URLSearchParams({ ...params, resource: meta.resource }).toString(), maxBytes: 100_000 });
  let j; try { j = JSON.parse(r.text); } catch { throw new Error('Ungültige Token-Antwort'); }
  if (r.status !== 200 || typeof j.access_token !== 'string') throw new Error('Token abgelehnt');
  return { access_token: j.access_token, refresh_token: typeof j.refresh_token === 'string' ? j.refresh_token : undefined, expires_at: Date.now() + Math.max(30, Number(j.expires_in) || 3600) * 1000 };
}
export const exchangeCode = (meta, { clientId, redirectUri, code, verifier }, o) => tokenCall(meta, { grant_type: 'authorization_code', code, client_id: clientId, redirect_uri: redirectUri, code_verifier: verifier }, o);
export const refreshToken = (meta, { clientId, refresh }, o) => tokenCall(meta, { grant_type: 'refresh_token', refresh_token: refresh, client_id: clientId }, o);

/** Lokaler Token-Speicher je MCP-Server (Datei 0600). */
export class TokenStore {
  constructor(dir) { this.file = join(dir, 'mcp-oauth.json'); }
  #load() { try { return JSON.parse(readFileSync(this.file, 'utf8')); } catch { return {}; } }
  get(serverId) { return this.#load()[serverId] ?? null; }
  set(serverId, tok) { const d = this.#load(); d[serverId] = tok; const t = this.file + '.tmp'; writeFileSync(t, JSON.stringify(d), { mode: 0o600 }); chmodSync(t, 0o600); renameSync(t, this.file); }
  remove(serverId) { const d = this.#load(); delete d[serverId]; const t = this.file + '.tmp'; writeFileSync(t, JSON.stringify(d), { mode: 0o600 }); renameSync(t, this.file); }
  /** Gültiges Access-Token; erneuert bei Bedarf über das Refresh-Token (rotierend). */
  async bearer(serverId, meta, clientId, o) {
    const t = this.get(serverId); if (!t) return null;
    if (t.expires_at > Date.now() + 15000) return t.access_token;
    if (!t.refresh_token) return null;
    const n = await refreshToken(meta, { clientId, refresh: t.refresh_token }, o);
    this.set(serverId, { ...n, refresh_token: n.refresh_token ?? t.refresh_token });
    return n.access_token;
  }
}
