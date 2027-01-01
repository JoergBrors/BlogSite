import test from 'node:test';
import assert from 'node:assert/strict';
import { runAdapterCommand } from '../src/adapters/exec.mjs';
import { COMMANDS } from '../src/push.mjs';

test('adapter.test ist ein gemeldeter Befehl', () => assert.ok(COMMANDS.includes('adapter.test')));

test('Suite läuft lokal als Fixture und liefert eine kompakte Quittung (≤ 2048 Zeichen)', async () => {
  const r = await runAdapterCommand({ suite: 'transport-faults' });
  assert.equal(r.code, 'ok'); assert.equal(r.data.m, 'fixture'); assert.equal(r.data.o, 'PASS'); assert.ok(r.data.c.PASS > 5);
  assert.ok(JSON.stringify(r.data).length <= 2048);
});

test('Adapter-Test filtert auf dessen Testfälle; unbekannt ⇒ nichts behauptet; ungültige Eingaben abgelehnt', async () => {
  const r = await runAdapterCommand({ adapter: 'http.transport' }); assert.equal(r.code, 'ok'); assert.ok(r.data.c.PASS >= 1);
  assert.equal((await runAdapterCommand({ adapter: 'gibt.es.nicht' })).code, 'no_tests');
  assert.equal((await runAdapterCommand({ suite: 'gibt-es-nicht' })).code, 'unknown_suite');
  assert.equal((await runAdapterCommand({})).code, 'invalid');
  assert.equal((await runAdapterCommand({ suite: '../x' })).code, 'invalid');
  assert.equal((await runAdapterCommand({ suite: 'transport-faults', adapter: 'http.transport' })).code, 'invalid');
});
