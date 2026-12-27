import test from 'node:test';
import assert from 'node:assert/strict';
import { runProbe } from '../src/probes.mjs';

const fakeGateway = (servers, tools) => ({ servers: new Map(servers.map((s) => [s, {}])), discover: async (id) => { if (id === 'kaputt') throw new Error('x'); }, registry: { list: () => tools } });

test('mcp-Prüfung ohne Kennung meldet alle Werkzeuge als server/werkzeug und kaputte Server getrennt', async () => {
  const gw = fakeGateway(['blog', 'kaputt'], [{ server: 'blog', name: 'article_search' }, { server: 'blog', name: 'bad name!' }]);
  const r = await runProbe({ type: 'mcp' }, { gateway: gw });
  assert.equal(r.code, 'ok');
  assert.deepEqual(r.data.t, ['blog/article_search']);
  assert.deepEqual(r.data.f, ['kaputt']);
  assert.ok(JSON.stringify(r.data).length < 2048);
});

test('mcp-Prüfung ohne Server meldet no_servers', async () => {
  assert.equal((await runProbe({ type: 'mcp' }, { gateway: fakeGateway([], []) })).code, 'no_servers');
});

test('health: MCP-Redaktionsworker braucht keinen Empfänger, andere Komponenten schon', async () => {
  const { health } = await import('../src/health.mjs');
  assert.deepEqual(health({ component: 'mcp-worker', recipients: [] }).issues, []);
  assert.deepEqual(health({ component: 'research', recipients: [] }).issues, ['no_recipients']);
  assert.deepEqual(health({ component: 'research', recipients: [], delivery: 'plain' }).issues, [], 'Klartext-Komponente braucht keinen Empfänger');
});

test('Definition: MCP-Redaktionsworker ohne Werkzeuge und ohne Empfänger ist gültig, MCP-Workflow ohne Werkzeuge nicht', async () => {
  const { validateDefinition } = await import('../src/definition.mjs');
  const base = { name: 'W', task: 't', instructions: 'i', provider: 'mock', review: true, schedule: { kind: 'manual' }, tools: [], sources: [], recipients: [] };
  assert.equal(validateDefinition({ ...base, component: 'mcp-worker' }).ok, true);
  assert.equal(validateDefinition({ ...base, component: 'mcp-workflow' }).ok, false);
});

test('Adapter direct: übernimmt den mitgesendeten Text unverändert ohne KI, sonst klarer Fehlercode', async () => {
  const { direct } = await import('../../runner/src/adapters/direct.mjs');
  const r = await direct.run({ input: { markdown: '# Titel\r\n\r\nEin fertiger Absatz des Artikels.\r\n' }, attempt: 1 });
  assert.equal(r.text, '# Titel\n\nEin fertiger Absatz des Artikels.\n');
  assert.equal(r.costCents, 0);
  await assert.rejects(direct.run({ input: { topic: 'x' }, attempt: 1 }), { code: 'no_text' });
  await assert.rejects(direct.run({ input: { markdown: 'kurz' }, attempt: 1 }), { code: 'no_text' });
  await assert.rejects(direct.run({ input: { markdown: 'x'.repeat(50001) }, attempt: 1 }), { code: 'text_too_long' });
  const { validateDefinition } = await import('../src/definition.mjs');
  const base = { name: 'W', task: 't', instructions: 'i', provider: 'direct', review: true, schedule: { kind: 'manual' }, component: 'mcp-worker' };
  assert.equal(validateDefinition(base).ok, true);
});
