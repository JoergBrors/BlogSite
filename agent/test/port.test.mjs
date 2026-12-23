import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:net';
import { pickPort, isFree } from '../src/port.mjs';

test('freier Port wird unverändert gewählt', async () => {
  assert.equal(await pickPort(8787, { check: async () => true }), 8787);
});
test('belegter Port: nächster freier Port, begrenzt durch die Suchweite', async () => {
  const busy = new Set([8787, 8788]);
  const check = async (p) => !busy.has(p);
  assert.equal(await pickPort(8787, { search: 5, check }), 8789);
  assert.equal(await pickPort(8787, { search: 1, check }), null);
  assert.equal(await pickPort(8787, { search: 0, check }), null);
});
test('Suche endet bei 65535 und ist auf 200 begrenzt', async () => {
  assert.equal(await pickPort(65535, { search: 10, check: async () => false }), null);
  let n = 0; await pickPort(1024, { search: 9999, check: async () => { n++; return false; } });
  assert.equal(n, 201);
});
test('isFree erkennt einen echt belegten Port', async () => {
  const s = createServer(); await new Promise((r) => s.listen(0, '127.0.0.1', r));
  const p = s.address().port;
  assert.equal(await isFree(p), false);
  await new Promise((r) => s.close(r));
  assert.equal(await isFree(p), true);
});
