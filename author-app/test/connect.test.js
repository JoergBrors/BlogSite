import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, verify, X509Certificate } from 'node:crypto';
import { Instances, checkBaseUrl, createIdentity, pairingProof, signRequest } from '../src/connect.js';

const CODE = 'ABCD-EFGH-IJKL-MNOP-QRST-UVWX-YZ';
const memDb = () => { const m = new Map(); return { get: async (i) => m.get(i), put: async (r) => void m.set(r.id, r), del: async (i) => void m.delete(i), list: async () => [...m.values()], m }; };
const ok = (status, body) => ({ status, json: async () => body });
const verifyRaw = (certPem, data, sigB64) => verify('sha256', Buffer.from(data), { key: new X509Certificate(certPem).publicKey, dsaEncoding: 'ieee-p1363' }, Buffer.from(sigB64, 'base64'));

test('Identität: P-256, Fingerabdruck = SHA-256 der DER-Daten, privater Schlüssel nicht exportierbar', async () => {
  const id = await createIdentity('Test App');
  const x = new X509Certificate(id.certPem);
  assert.equal(x.publicKey.asymmetricKeyDetails.namedCurve, 'prime256v1');
  assert.equal(id.fingerprint, createHash('sha256').update(x.raw).digest('hex'));
  assert.equal(id.privateKey.extractable, false);
  await assert.rejects(crypto.subtle.exportKey('pkcs8', id.privateKey));
  await assert.rejects(createIdentity('x', 900));
});

test('Signatur: RFC-9421-Basis entspricht dem Serverformat (gleiche Basis wie der Agent) und ist mit dem Zertifikat prüfbar', async () => {
  const id = await createIdentity('t');
  const h = await signRequest({ method: 'post', url: 'https://blog.example/api/x', body: '{"a":1}', privateKey: id.privateKey, fingerprint: id.fingerprint, now: 1_800_000_000_000, nonce: 'aabbccddeeff001122334455' });
  assert.equal(h['content-digest'], `sha-256=:${createHash('sha256').update('{"a":1}').digest('base64')}:`, 'RFC 9530, wie im Agent');
  const params = /^sig1=(.*)$/.exec(h['signature-input'])[1];
  assert.match(params, /created=1800000000;expires=1800000120;nonce="aabbccddeeff001122334455";keyid="[0-9a-f]{64}";alg="ecdsa-p256-sha256"$/);
  const base = ['"@method": POST', '"@target-uri": https://blog.example/api/x', `"content-digest": ${h['content-digest']}`, '"content-type": application/json', `"@signature-params": ${params}`].join('\n');
  assert.equal(verifyRaw(id.certPem, base, /^sig1=:(.*):$/.exec(h.signature)[1]), true);
  assert.equal(verifyRaw(id.certPem, base + 'x', /^sig1=:(.*):$/.exec(h.signature)[1]), false);
});

test('Pairing-Besitznachweis entspricht dem Serverformat', async () => {
  const id = await createIdentity('t');
  const proof = await pairingProof(id.privateKey, CODE, id.fingerprint, 1700000000);
  const hash = createHash('sha256').update('ABCDEFGHIJKLMNOPQRSTUVWXYZ'.slice(0, 0) + CODE.toUpperCase().replace(/[^A-Z2-7]/g, '')).digest('hex');
  assert.equal(verifyRaw(id.certPem, `blogsite-connect-pair-v1\n${hash}\n${id.fingerprint}\n1700000000`, proof), true);
});

test('Instanzen: mehrere, Code wird nicht gespeichert, Liste ohne Schlüsselmaterial, signierte Prüfung, Entfernen', async () => {
  const db = memDb(); const calls = [];
  const fetchImpl = async (url, init) => { calls.push({ url, init }); return url.endsWith('/pair') ? ok(200, { connection_id: 7, status: 'pending' }) : ok(200, { status: 'active', scopes: ['agent.claim'] }); };
  const inst = new Instances({ db, fetchImpl });
  const a = await inst.pair({ baseUrl: 'https://a.example', name: 'A', code: CODE });
  const b = await inst.pair({ baseUrl: 'https://b.example', name: 'B', code: CODE });
  assert.notEqual(a.id, b.id); assert.equal((await inst.list()).length, 2);
  assert.ok(!JSON.stringify(await inst.list()).includes('PRIVATE'));
  assert.ok(!JSON.stringify([...db.m.values()].map(({ privateKey, ...r }) => r)).includes(CODE), 'Code nicht gespeichert');
  assert.equal((await inst.check(a.id)).ok, true);
  const last = calls.at(-1); assert.equal(last.url, 'https://a.example/api/connect/status'); assert.ok(last.init.headers.signature && last.init.headers['signature-input']);
  assert.match(last.init.headers['signature-input'], new RegExp(`keyid="${a.fingerprint}"`));
  await inst.remove(a.id); assert.equal((await inst.list()).length, 1);
});

test('Instanzen: abgelehntes Pairing speichert nichts; 401 und Netzfehler werden ohne Details gemeldet; unsichere Adresse abgelehnt', async () => {
  const db = memDb();
  await assert.rejects(new Instances({ db, fetchImpl: async () => ok(401, {}) }).pair({ baseUrl: 'https://a.example', name: 'A', code: CODE }), /abgelehnt/);
  await assert.rejects(new Instances({ db, fetchImpl: async () => ok(429, {}) }).pair({ baseUrl: 'https://a.example', name: 'A', code: CODE }), /Zu viele/);
  assert.equal((await new Instances({ db }).list()).length, 0);
  for (const u of ['http://blog.example', 'https://u:p@blog.example', 'https://blog.example/?x=1']) assert.throws(() => checkBaseUrl(u));
  assert.equal(checkBaseUrl('http://127.0.0.1:8765'), 'http://127.0.0.1:8765');
  const good = new Instances({ db, fetchImpl: async (u) => (u.endsWith('/pair') ? ok(200, { connection_id: 1, status: 'pending' }) : ok(401, {})) });
  const r = await good.pair({ baseUrl: 'https://a.example', name: 'A', code: CODE });
  assert.match((await good.check(r.id)).error, /Abgelehnt/);
  const down = new Instances({ db, fetchImpl: async () => { throw new Error('ECONNREFUSED geheim-host'); } });
  assert.deepEqual(await down.check(r.id), { ok: false, error: 'BlogSite nicht erreichbar' });
});

test('Entwurf senden: nur age-Chiffrat, binär mit octet-stream signiert, Digest über die Rohbytes, ungültige ID/Klartext abgelehnt', async () => {
  const db = memDb(); const calls = [];
  const fetchImpl = async (url, init) => { calls.push({ url, init }); return url.endsWith('/pair') ? ok(200, {}) : ok(201, { id: 'X'.repeat(26), version: 1 }); };
  const inst = new Instances({ db, fetchImpl });
  const a = await inst.pair({ baseUrl: 'https://a.example', name: 'A', code: CODE });
  const cipher = new Uint8Array([...Buffer.from('age-encryption.org/v1\n'), ...Array(64).fill(7)]);
  const r = await inst.sendDraft(a.id, cipher);
  assert.equal(r.status, 201);
  const c = calls.at(-1);
  assert.equal(c.url, 'https://a.example/api/connect/drafts'); assert.equal(c.init.headers['content-type'], 'application/octet-stream');
  assert.equal(c.init.headers['content-digest'], `sha-256=:${createHash('sha256').update(cipher).digest('base64')}:`);
  const rec = await db.get(a.id);
  const params = /^sig1=(.*)$/.exec(c.init.headers['signature-input'])[1];
  const base = [`"@method": POST`, `"@target-uri": ${c.url}`, `"content-digest": ${c.init.headers['content-digest']}`, '"content-type": application/octet-stream', `"@signature-params": ${params}`].join('\n');
  assert.ok(verifyRaw(rec.certPem, base, /^sig1=:(.*):$/.exec(c.init.headers.signature)[1]), 'Signatur deckt den Content-Type octet-stream ab');
  await assert.rejects(inst.sendDraft(a.id, new TextEncoder().encode('# Klartext, den es nie geben darf, mit viel Text drumherum')), /age/);
  await assert.rejects(inst.sendDraft(a.id, cipher, '../x'), /ID/);
  assert.equal(calls.length, 2, 'bei Ablehnung geht nichts raus');
});
