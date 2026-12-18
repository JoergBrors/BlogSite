// Prüfung von Entra-Access-Tokens (RS256) am MCP-Endpunkt des Agenten. Keine Bibliothek: nur node:crypto.
// Geprüft werden Signatur (JWKS des Mandanten), Aussteller, Zielgruppe, Ablauf, Mandant und erlaubte Aufrufer (oid-Liste oder App-Rolle).
import { createPublicKey, createVerify } from 'node:crypto';

const b64u = (s) => Buffer.from(s, 'base64url');

export function createJwtVerifier({ tenantId, audience, allowedOids = [], requiredRole = null, fetchImpl = fetch, now = () => Date.now() / 1000, jwksTtl = 3600 }) {
  if (!tenantId || !audience) throw new Error('tenantId und audience sind nötig');
  let cache = { at: 0, keys: new Map() };
  async function key(kid) {
    if (!cache.keys.has(kid) || now() - cache.at > jwksTtl) {
      const r = await fetchImpl(`https://login.microsoftonline.com/${tenantId}/discovery/v2.0/keys`);
      if (!r.ok) throw new Error('jwks');
      const j = await r.json();
      cache = { at: now(), keys: new Map((j.keys ?? []).filter((k) => k.kty === 'RSA' && k.kid).map((k) => [k.kid, createPublicKey({ key: k, format: 'jwk' })])) };
    }
    return cache.keys.get(kid);
  }
  /** @returns {Promise<{oid:string, roles:string[]}|null>} null = abgelehnt (keine Gründe nach außen) */
  return async function verify(token) {
    try {
      const [h, p, s] = String(token).split('.');
      if (!h || !p || !s) return null;
      const head = JSON.parse(b64u(h).toString()); const pay = JSON.parse(b64u(p).toString());
      if (head.alg !== 'RS256' || typeof head.kid !== 'string') return null;
      const k = await key(head.kid);
      if (!k) return null;
      const v = createVerify('RSA-SHA256'); v.update(`${h}.${p}`);
      if (!v.verify(k, b64u(s))) return null;
      const t = now();
      if (pay.tid !== tenantId || ![`https://login.microsoftonline.com/${tenantId}/v2.0`, `https://sts.windows.net/${tenantId}/`].includes(pay.iss)) return null;
      if (pay.aud !== audience || typeof pay.exp !== 'number' || pay.exp < t - 60 || (typeof pay.nbf === 'number' && pay.nbf > t + 60)) return null;
      const roles = Array.isArray(pay.roles) ? pay.roles.filter((r) => typeof r === 'string') : [];
      if (typeof pay.oid !== 'string') return null;
      // Deny by Default: Aufrufer muss ausdrücklich erlaubt sein (Objekt-ID) oder die geforderte App-Rolle tragen.
      if (!allowedOids.includes(pay.oid) && !(requiredRole && roles.includes(requiredRole))) return null;
      return { oid: pay.oid, roles };
    } catch { return null; }
  };
}
