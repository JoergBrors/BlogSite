// Connect-Client der Author App (ADR-AUTHOR-APP-002/004). Verbindungsschlüssel (ECDSA P-256) entsteht im Browser als
// NICHT exportierbarer CryptoKey und bleibt in IndexedDB; er ist vom age-Schlüssel getrennt. Mehrere Instanzen möglich.
// Kryptografie ausschließlich WebCrypto und @peculiar/x509. Die App darf einreichen, nie veröffentlichen.
import * as x509 from '@peculiar/x509';

const ALG = { name: 'ECDSA', namedCurve: 'P-256', hash: 'SHA-256' };
const enc = new TextEncoder();
const b64 = (buf) => { let s = ''; for (const b of new Uint8Array(buf)) s += String.fromCharCode(b); return btoa(s); };
const hex = (buf) => [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
const sha256 = (data) => crypto.subtle.digest('SHA-256', typeof data === 'string' ? enc.encode(data) : data);
const pemOf = (der) => `-----BEGIN CERTIFICATE-----\n${b64(der).replace(/.{1,64}/g, '$&\n')}-----END CERTIFICATE-----\n`;
export const normalizeCode = (c) => String(c).toUpperCase().replace(/[^A-Z2-7]/g, '');

export function checkBaseUrl(u) {
  const url = new URL(u);
  if (url.protocol !== 'https:' && !['127.0.0.1', 'localhost'].includes(url.hostname)) throw new Error('Die BlogSite-Adresse muss mit https:// beginnen.');
  if (url.username || url.password || url.search || url.hash) throw new Error('Adresse ohne Zugangsdaten, Parameter oder Anker angeben.');
  return url.origin;
}

export async function createIdentity(commonName, days = 365, now = new Date()) {
  if (days > 400) throw new Error('Gültigkeit höchstens 400 Tage');
  const keys = await crypto.subtle.generateKey(ALG, false, ['sign', 'verify']); // privater Schlüssel: nicht exportierbar
  const cert = await x509.X509CertificateGenerator.createSelfSigned({
    serialNumber: hex(crypto.getRandomValues(new Uint8Array(16))).replace(/^[89a-f]/, '1'),
    name: `CN=${String(commonName).replace(/[^A-Za-z0-9 ._-]/g, '').slice(0, 60) || 'blogsite-author-app'}`,
    notBefore: new Date(now.getTime() - 60e3), notAfter: new Date(now.getTime() + days * 86400e3), signingAlgorithm: ALG, keys,
  });
  return { privateKey: keys.privateKey, certPem: pemOf(cert.rawData), fingerprint: hex(await sha256(cert.rawData)), notAfter: cert.notAfter };
}

const rawSign = async (key, data) => b64(await crypto.subtle.sign(ALG, key, enc.encode(data))); // WebCrypto liefert r||s (P1363), wie RFC 9421 verlangt

export async function pairingProof(key, code, fingerprint, created) {
  return rawSign(key, `blogsite-connect-pair-v1\n${hex(await sha256(normalizeCode(code)))}\n${fingerprint}\n${created}`);
}

export async function signRequest({ method, url, body = '', privateKey, fingerprint, now = Date.now(), ttl = 120, nonce, contentType = 'application/json' }) {
  const created = Math.floor(now / 1000);
  const digest = `sha-256=:${b64(await sha256(body))}:`;
  const comps = ['@method', '@target-uri', 'content-digest', 'content-type'];
  nonce ??= hex(crypto.getRandomValues(new Uint8Array(12)));
  const paramLine = `(${comps.map((c) => `"${c}"`).join(' ')});created=${created};expires=${created + ttl};nonce="${nonce}";keyid="${fingerprint}";alg="ecdsa-p256-sha256"`;
  const base = [`"@method": ${method.toUpperCase()}`, `"@target-uri": ${url}`, `"content-digest": ${digest}`, `"content-type": ${contentType}`, `"@signature-params": ${paramLine}`].join('\n');
  return { 'content-digest': digest, 'signature-input': `sig1=${paramLine}`, signature: `sig1=:${await rawSign(privateKey, base)}:` };
}

/** Instanzen-Verwaltung. `db`: { get(id), put(rec), del(id), list() } – in der App IndexedDB, im Test eine Map. */
export class Instances {
  constructor({ db, fetchImpl = (...a) => fetch(...a), now = () => Date.now() }) { Object.assign(this, { db, fetchImpl, now }); }
  async list() { return (await this.db.list()).map(({ privateKey, certPem, ...pub }) => pub); }

  async pair({ baseUrl, name, code }) {
    const origin = checkBaseUrl(baseUrl);
    const id = await createIdentity(name || 'blogsite-author-app');
    const created = Math.floor(this.now() / 1000);
    const res = await this.fetchImpl(origin + '/api/connect/pair', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ code, certificate: id.certPem, proof: await pairingProof(id.privateKey, code, id.fingerprint, created), created }) });
    const body = await res.json().catch(() => ({}));
    if (res.status !== 200) throw new Error(res.status === 429 ? 'Zu viele Versuche. Bitte später erneut versuchen.' : 'Kopplung abgelehnt (Code falsch, abgelaufen oder bereits verwendet).');
    const rec = { id: crypto.randomUUID(), baseUrl: origin, name: name || 'BlogSite', fingerprint: id.fingerprint, certPem: id.certPem, privateKey: id.privateKey, certNotAfter: id.notAfter.toISOString(), pairedAt: new Date(this.now()).toISOString(), connectionId: body.connection_id, serverStatus: body.status, lastContact: null, lastError: null };
    await this.db.put(rec); // der Kopplungscode wird nicht gespeichert
    return (await this.list()).find((r) => r.id === rec.id);
  }

  async request(instanceId, method, path, bodyObj) {
    const r = await this.db.get(instanceId); if (!r) throw new Error('Instanz unbekannt');
    const url = r.baseUrl + path; const body = bodyObj === undefined ? '' : JSON.stringify(bodyObj);
    const headers = { 'content-type': 'application/json', ...(await signRequest({ method, url, body, privateKey: r.privateKey, fingerprint: r.fingerprint, now: this.now() })) };
    const res = await this.fetchImpl(url, { method, headers, ...(body ? { body } : {}) });
    return { status: res.status, body: await res.json().catch(() => null) };
  }

  /** Überträgt ein bereits lokal mit age verschlüsseltes Chiffrat (Uint8Array) als Entwurf des zugeordneten Autors. Klartext verlässt die App nie. */
  async sendDraft(instanceId, cipher, draftId) {
    const r = await this.db.get(instanceId); if (!r) throw new Error('Instanz unbekannt');
    const head = new TextDecoder().decode(cipher.slice(0, 22));
    if (head !== 'age-encryption.org/v1\n') throw new Error('Nur age-verschlüsselte Daten werden übertragen.');
    if (draftId !== undefined && !/^[0-9A-Z]{26}$/.test(draftId)) throw new Error('Entwurfs-ID ungültig.');
    const url = `${r.baseUrl}/api/connect/drafts${draftId ? '/' + draftId : ''}`;
    const contentType = 'application/octet-stream';
    const headers = { 'content-type': contentType, ...(await signRequest({ method: 'POST', url, body: cipher, privateKey: r.privateKey, fingerprint: r.fingerprint, now: this.now(), contentType })) };
    const res = await this.fetchImpl(url, { method: 'POST', headers, body: cipher });
    return { status: res.status, body: await res.json().catch(() => null) };
  }

  listDrafts(instanceId) { return this.request(instanceId, 'GET', '/api/connect/drafts'); }

  async check(instanceId) {
    const r = await this.db.get(instanceId);
    try {
      const x = await this.request(instanceId, 'GET', '/api/connect/status');
      if (x.status === 200) { await this.db.put({ ...r, lastContact: new Date(this.now()).toISOString(), lastError: null, serverStatus: x.body.status, scopes: x.body.scopes }); return { ok: true, status: x.body.status, scopes: x.body.scopes }; }
      await this.db.put({ ...r, lastError: `HTTP ${x.status}` });
      return { ok: false, error: x.status === 401 ? 'Abgelehnt (widerrufen, deaktiviert, abgelaufen oder Uhrzeit abweichend)' : `HTTP ${x.status}` };
    } catch { await this.db.put({ ...r, lastError: 'Server nicht erreichbar' }); return { ok: false, error: 'BlogSite nicht erreichbar' }; }
  }

  /** Entfernt die Instanz samt Schlüssel lokal. Die Verbindung in BlogSite muss dort widerrufen werden. */
  async remove(instanceId) { await this.db.del(instanceId); }
}

/** IndexedDB-Adapter (eigene Datenbank, getrennt vom Entwurfsspeicher und vom age-Tresor). */
export function idbInstances(name = 'blogsite-author-connect') {
  const open = () => new Promise((res, rej) => { const r = indexedDB.open(name, 1); r.onupgradeneeded = () => r.result.createObjectStore('instances', { keyPath: 'id' }); r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
  const run = async (mode, fn) => { const db = await open(); return new Promise((res, rej) => { const t = db.transaction('instances', mode); const rq = fn(t.objectStore('instances')); t.oncomplete = () => { db.close(); res(rq?.result); }; t.onerror = () => rej(t.error); }); };
  return { get: (id) => run('readonly', (s) => s.get(id)), put: (rec) => run('readwrite', (s) => s.put(rec)), del: (id) => run('readwrite', (s) => s.delete(id)), list: () => run('readonly', (s) => s.getAll()).then((x) => x ?? []) };
}
