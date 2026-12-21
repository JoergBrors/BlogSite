import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { ensureAzureCertificate, AzureTokens, QueueApi } from '../src/azure.mjs';
import { startAzureMock } from '../../tests/e2e/azure-mock.mjs';

const setup = async () => {
  const dir = mkdtempSync(join(tmpdir(), 'az-')); const cert = await ensureAzureCertificate(dir);
  const mock = await startAzureMock(); mock.register('rt-client', cert.certPem, 'processor'); mock.register('bs-client', cert.certPem, 'sender');
  const tokens = (id) => new AzureTokens({ tenant: 't1', clientId: id, privatePem: readFileSync(join(dir, 'azure.key'), 'utf8'), certPem: cert.certPem, authority: mock.authority });
  return { dir, cert, mock, tokens };
};

test('Azure: Zertifikat lokal erzeugt (RSA, Schlüssel 0600), zweiter Aufruf erzeugt nichts Neues', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'az-')); const a = await ensureAzureCertificate(dir); const b = await ensureAzureCertificate(dir);
  assert.equal(a.created, true); assert.equal(b.created, false); assert.equal(a.thumbprint, b.thumbprint); assert.match(a.thumbprint, /^[0-9a-f]{64}$/);
  if (process.platform !== 'win32') assert.equal(statSync(join(dir, 'azure.key')).mode & 0o077, 0);
  assert.ok(a.notAfter > new Date());
});

test('Azure: Token per Zertifikat, Nachricht senden/abholen/Sichtbarkeit/Löschen, Rollen getrennt, kein Zugriff mit falscher Identität', async () => {
  const { mock, tokens, dir, cert } = await setup();
  try {
    const sender = new QueueApi({ account: 'acct01', queue: 'jobs-a', tokens: tokens('bs-client'), endpoint: mock.endpoint });
    const proc = new QueueApi({ account: 'acct01', queue: 'jobs-a', tokens: tokens('rt-client'), endpoint: mock.endpoint });
    // Sender-Rolle darf nicht lesen (Message Sender ≠ Processor)
    await assert.rejects(sender.receive(1), { code: 'queue_forbidden' });
    const put = await fetch(`${mock.url}/jobs-a/messages`, { method: 'POST', headers: { authorization: `Bearer ${await tokens('bs-client').token()}` }, body: `<QueueMessage><MessageText>${Buffer.from('{"jobId":"j1"}').toString('base64')}</MessageText></QueueMessage>` });
    assert.equal(put.status, 201);
    const [m] = await proc.receive(1, 30); assert.equal(m.text, '{"jobId":"j1"}'); assert.equal(m.dequeueCount, 1);
    assert.deepEqual(await proc.receive(1, 30), [], 'während der Sichtbarkeitsfrist unsichtbar');
    const r2 = await proc.extend(m.id, m.receipt, 0); // sofort wieder sichtbar
    const [m2] = await proc.receive(1, 30); assert.equal(m2.id, m.id); assert.equal(m2.dequeueCount, 2);
    assert.equal(await proc.remove(m2.id, m.receipt), false, 'altes Pop-Receipt ist ungültig');
    assert.equal(await proc.remove(m2.id, m2.receipt), true);
    assert.equal(mock.queues.get('jobs-a').length, 0);
    const bad = new AzureTokens({ tenant: 't1', clientId: 'fremd', privatePem: readFileSync(join(dir, 'azure.key'), 'utf8'), certPem: cert.certPem, authority: mock.authority });
    await assert.rejects(bad.token(), { code: 'azure_auth' });
    assert.ok(mock.stats.rejected >= 1);
    assert.ok(r2);
  } finally { await mock.close(); }
});

test('Azure: ungültige Konto-/Queue-Namen werden abgelehnt', () => {
  assert.throws(() => new QueueApi({ account: 'A!', queue: 'jobs', tokens: {} }));
  assert.throws(() => new QueueApi({ account: 'acct01', queue: 'Bad_Name', tokens: {} }));
});
