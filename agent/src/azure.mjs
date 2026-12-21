// Azure Queue Storage auf der Runtime (ADR-INFRA-008): Entra client_credentials mit lokal erzeugtem RSA-Zertifikat,
// Nachrichten abholen / Sichtbarkeit verlängern / löschen. Der private Schlüssel verlässt die Runtime nie; Tokens nur im Speicher.
import { createHash, createSign, randomBytes, webcrypto } from 'node:crypto';
import { readFileSync, writeFileSync, existsSync, chmodSync, mkdirSync } from 'node:fs';
import { join } from 'node:path';
import * as x509 from '@peculiar/x509';

x509.cryptoProvider.set(webcrypto);
const RSA = { name: 'RSASSA-PKCS1-v1_5', modulusLength: 3072, publicExponent: new Uint8Array([1, 0, 1]), hash: 'SHA-256' };
const pem = (label, der) => `-----BEGIN ${label}-----\n${Buffer.from(der).toString('base64').replace(/.{1,64}/g, '$&\n')}-----END ${label}-----\n`;
const b64u = (b) => Buffer.from(b).toString('base64url');
const derOf = (certPem) => Buffer.from(certPem.replace(/-----[^-]+-----|\s+/g, ''), 'base64');
export const thumbprint = (certPem) => createHash('sha256').update(derOf(certPem)).digest('hex');
export const API_VERSION = '2023-11-03';

/** Erzeugt Schlüssel + Zertifikat lokal (nur wenn noch keins existiert, außer force). @returns {{certPem:string, thumbprint:string, notAfter:Date, created:boolean}} */
export async function ensureAzureCertificate(dir, { days = 365, force = false, now = new Date() } = {}) {
  mkdirSync(dir, { recursive: true });
  const kf = join(dir, 'azure.key'), cf = join(dir, 'azure.crt');
  if (!force && existsSync(kf) && existsSync(cf)) { const c = readFileSync(cf, 'utf8'); return { certPem: c, thumbprint: thumbprint(c), notAfter: new x509.X509Certificate(c).notAfter, created: false }; }
  const keys = await webcrypto.subtle.generateKey(RSA, true, ['sign', 'verify']);
  const notAfter = new Date(now.getTime() + days * 86400e3);
  const cert = await x509.X509CertificateGenerator.createSelfSigned({ serialNumber: randomBytes(16).toString('hex').replace(/^[89a-f]/, '1'), name: 'CN=blogsite-runtime-azure', notBefore: new Date(now.getTime() - 60e3), notAfter, signingAlgorithm: RSA, keys });
  writeFileSync(kf, pem('PRIVATE KEY', await webcrypto.subtle.exportKey('pkcs8', keys.privateKey)), { mode: 0o600 }); try { chmodSync(kf, 0o600); } catch { /* Windows */ }
  const certPem = cert.toString('pem'); writeFileSync(cf, certPem);
  return { certPem, thumbprint: thumbprint(certPem), notAfter, created: true };
}

export function clientAssertion({ clientId, audience, privatePem, certPem, now = Date.now() }) {
  const head = { alg: 'RS256', typ: 'JWT', 'x5t#S256': b64u(createHash('sha256').update(derOf(certPem)).digest()) };
  const t = Math.floor(now / 1000);
  const body = { iss: clientId, sub: clientId, aud: audience, jti: randomBytes(16).toString('hex'), nbf: t, exp: t + 600 };
  const input = `${b64u(JSON.stringify(head))}.${b64u(JSON.stringify(body))}`;
  return `${input}.${b64u(createSign('RSA-SHA256').update(input).sign(privatePem))}`;
}

export class AzureTokens {
  constructor({ tenant, clientId, privatePem, certPem, authority = 'https://login.microsoftonline.com', fetchImpl = fetch, now = Date.now }) { Object.assign(this, { tenant, clientId, privatePem, certPem, authority, fetchImpl, now }); this.cache = null; }
  async token(scope = 'https://storage.azure.com/.default') {
    if (this.cache && this.cache.until > this.now() + 60000) return this.cache.token;
    const endpoint = `${this.authority}/${this.tenant}/oauth2/v2.0/token`;
    const r = await this.fetchImpl(endpoint, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, signal: AbortSignal.timeout(15000),
      body: new URLSearchParams({ grant_type: 'client_credentials', client_id: this.clientId, scope, client_assertion_type: 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', client_assertion: clientAssertion({ clientId: this.clientId, audience: endpoint, privatePem: this.privatePem, certPem: this.certPem, now: this.now() }) }).toString() });
    let j = null; try { j = await r.json(); } catch { /* keine JSON-Antwort */ }
    if (r.status !== 200 || typeof j?.access_token !== 'string') throw Object.assign(new Error('Azure-Anmeldung abgelehnt'), { code: 'azure_auth', status: r.status });
    this.cache = { token: j.access_token, until: this.now() + (Number(j.expires_in) || 300) * 1000 };
    return this.cache.token;
  }
}

const tag = (x, n) => { const m = new RegExp(`<${n}>([\\s\\S]*?)</${n}>`).exec(x); return m ? m[1] : ''; };
const QNAME = /^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){1,61}[a-z0-9]$/;

export class QueueApi {
  constructor({ account, queue, tokens, endpoint = 'https://%s.queue.core.windows.net', fetchImpl = fetch }) {
    if (!/^[a-z0-9]{3,24}$/.test(account) || !QNAME.test(queue)) throw new Error('Speicherkonto oder Queue ungültig');
    Object.assign(this, { account, queue, tokens, fetchImpl }); this.base = endpoint.replace('%s', account);
  }
  async #call(method, path, body) {
    const r = await this.fetchImpl(this.base + path, { method, signal: AbortSignal.timeout(20000), headers: { authorization: `Bearer ${await this.tokens.token()}`, 'x-ms-version': API_VERSION, ...(body ? { 'content-type': 'application/xml' } : {}) }, ...(body ? { body } : {}) });
    return { status: r.status, text: await r.text(), headers: r.headers };
  }
  /** @returns {Promise<Array<{id:string, receipt:string, dequeueCount:number, text:string}>>} text ist Base64-dekodiert */
  async receive(max = 4, visibilitySec = 120) {
    const r = await this.#call('GET', `/${this.queue}/messages?numofmessages=${Math.min(32, Math.max(1, max))}&visibilitytimeout=${Math.min(3600, Math.max(30, visibilitySec))}`);
    if (r.status === 403 || r.status === 401) throw Object.assign(new Error('Queue-Zugriff verweigert'), { code: 'queue_forbidden' });
    if (r.status !== 200) throw Object.assign(new Error('Queue nicht lesbar'), { code: 'queue_error', status: r.status });
    return [...r.text.matchAll(/<QueueMessage>([\s\S]*?)<\/QueueMessage>/g)].map((m) => ({ id: tag(m[1], 'MessageId'), receipt: tag(m[1], 'PopReceipt'), dequeueCount: Number(tag(m[1], 'DequeueCount')) || 1, text: Buffer.from(tag(m[1], 'MessageText'), 'base64').toString('utf8') }));
  }
  /** Leseprobe ohne Zustandsänderung (Peek): prüft Token und Queue-Recht. */
  async peek() {
    const r = await this.#call('GET', `/${this.queue}/messages?peekonly=true&numofmessages=1`);
    if (r.status === 403 || r.status === 401) throw Object.assign(new Error('Queue-Zugriff verweigert'), { code: 'queue_forbidden' });
    if (r.status !== 200) throw Object.assign(new Error('Queue nicht lesbar'), { code: 'queue_error', status: r.status });
    return true;
  }
  async extend(id, receipt, sec) {
    const r = await this.#call('PUT', `/${this.queue}/messages/${encodeURIComponent(id)}?popreceipt=${encodeURIComponent(receipt)}&visibilitytimeout=${Math.min(3600, Math.max(0, sec))}`);
    if (r.status !== 204) throw Object.assign(new Error('Sichtbarkeit nicht verlängert'), { code: 'queue_error', status: r.status });
    return r.headers.get('x-ms-popreceipt') ?? receipt;
  }
  async remove(id, receipt) {
    const r = await this.#call('DELETE', `/${this.queue}/messages/${encodeURIComponent(id)}?popreceipt=${encodeURIComponent(receipt)}`);
    return r.status === 204;
  }
}
