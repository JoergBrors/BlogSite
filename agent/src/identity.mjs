// Verbindungsidentität (ADR-CONNECT-002/006): P-256-Schlüssel und selbstsigniertes Zertifikat entstehen lokal.
// Kryptografie: WebCrypto/Node crypto und @peculiar/x509; keine eigenen Algorithmen. Der private Schlüssel verlässt diese Maschine nie.
import { createHash, createPrivateKey, randomBytes, sign as nodeSign, webcrypto } from 'node:crypto';
import * as x509 from '@peculiar/x509';

x509.cryptoProvider.set(webcrypto);
const ALG = { name: 'ECDSA', namedCurve: 'P-256', hash: 'SHA-256' };
const pem = (label, der) => `-----BEGIN ${label}-----\n${Buffer.from(der).toString('base64').replace(/.{1,64}/g, '$&\n')}-----END ${label}-----\n`;

/** @returns {Promise<{privatePem:string, certPem:string, fingerprint:string, notAfter:Date}>} */
export async function createIdentity(commonName, days = 365, now = new Date()) {
  if (days > 400) throw new Error('Gültigkeit höchstens 400 Tage');
  const keys = await webcrypto.subtle.generateKey(ALG, true, ['sign', 'verify']);
  const notAfter = new Date(now.getTime() + days * 86400e3);
  const cert = await x509.X509CertificateGenerator.createSelfSigned({
    serialNumber: randomBytes(16).toString('hex').replace(/^[89a-f]/, '1'),
    name: `CN=${commonName.replace(/[^A-Za-z0-9 ._-]/g, '').slice(0, 60) || 'blogsite-agent'}`,
    notBefore: new Date(now.getTime() - 60e3), notAfter, signingAlgorithm: ALG, keys,
  });
  const privatePem = pem('PRIVATE KEY', await webcrypto.subtle.exportKey('pkcs8', keys.privateKey));
  return { privatePem, certPem: cert.toString('pem'), fingerprint: fingerprintOf(cert.toString('pem')), notAfter };
}

export function fingerprintOf(certPem) {
  const der = Buffer.from(certPem.replace(/-----[^-]+-----|\s+/g, ''), 'base64');
  return createHash('sha256').update(der).digest('hex');
}

export function certNotAfter(certPem) {
  return new x509.X509Certificate(certPem).notAfter;
}

/** Roh-ECDSA (r||s, 64 Byte) wie in RFC 9421 ecdsa-p256-sha256 gefordert. */
const rawSign = (privatePem, data) => nodeSign('sha256', Buffer.from(data), { key: createPrivateKey(privatePem), dsaEncoding: 'ieee-p1363' });

export const normalizeCode = (code) => String(code).toUpperCase().replace(/[^A-Z2-7]/g, '');

/** Besitznachweis für das Pairing: Signatur über Hash des Codes, Fingerabdruck und Zeit. Der Code selbst wird nicht übertragen außer im Pairing-Aufruf. */
export function pairingProof(privatePem, code, fingerprint, created) {
  const hash = createHash('sha256').update(normalizeCode(code)).digest('hex');
  return rawSign(privatePem, `blogsite-connect-pair-v1\n${hash}\n${fingerprint}\n${created}`).toString('base64');
}

export const contentDigest = (body) => `sha-256=:${createHash('sha256').update(body).digest('base64')}:`;

/** RFC-9421-Header für eine Anfrage; Ziel-URL muss exakt der öffentlichen Adresse der BlogSite entsprechen. */
export function signRequest({ method, url, body = '', privatePem, fingerprint, now = Date.now(), ttl = 120 }) {
  const created = Math.floor(now / 1000);
  const digest = contentDigest(body);
  const comps = ['@method', '@target-uri', 'content-digest', 'content-type'];
  const paramLine = `(${comps.map((c) => `"${c}"`).join(' ')});created=${created};expires=${created + ttl};nonce="${randomBytes(12).toString('hex')}";keyid="${fingerprint}";alg="ecdsa-p256-sha256"`;
  const base = [`"@method": ${method.toUpperCase()}`, `"@target-uri": ${url}`, `"content-digest": ${digest}`, '"content-type": application/json', `"@signature-params": ${paramLine}`].join('\n');
  return { 'content-digest': digest, 'signature-input': `sig1=${paramLine}`, signature: `sig1=:${rawSign(privatePem, base).toString('base64')}:` };
}
