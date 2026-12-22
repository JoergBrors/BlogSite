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
});
