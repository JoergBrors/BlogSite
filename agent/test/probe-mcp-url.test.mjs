import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runProbe } from '../src/probes.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const json = (obj, status = 200) => ({ status, headers: new Headers({ 'content-type': 'application/json' }), arrayBuffer: async () => new TextEncoder().encode(JSON.stringify(obj)).buffer, text: async () => JSON.stringify(obj), body: null });

test('MCP per URL ohne Anmeldung: Werkzeuge gelistet, Auth none', async () => {
  const fetchImpl = async (url, init) => { const m = JSON.parse(init.body); return json(m.method === 'initialize' ? { jsonrpc: '2.0', id: m.id, result: {} } : m.method === 'tools/list' ? { jsonrpc: '2.0', id: m.id, result: { tools: [{ name: 'search' }, { name: 'bad name!' }] } } : { jsonrpc: '2.0', id: m.id, result: {} }); };
  const r = await runProbe({ type: 'mcp', name: 'cve', url: 'https://mcp.example.org/mcp' }, { fetchOpts: { fetchImpl, resolve: pub } });
  assert.equal(r.code, 'ok'); assert.equal(r.data.a, 'none'); assert.deepEqual(r.data.t, ['cve/search']);
});

test('MCP per URL mit 401: OAuth-Discovery erkannt, keine Werkzeuge', async () => {
  const fetchImpl = async (url) => {
    if (url === 'https://mcp.example.org/mcp') return json({}, 401);
    if (url.includes('oauth-protected-resource')) return json({ resource: 'https://mcp.example.org/mcp', authorization_servers: ['https://auth.example.org'] });
    if (url.includes('oauth-authorization-server')) return json({ issuer: 'https://auth.example.org', authorization_endpoint: 'https://auth.example.org/a', token_endpoint: 'https://auth.example.org/t', registration_endpoint: 'https://auth.example.org/r', code_challenge_methods_supported: ['S256'] });
    return json({}, 404);
  };
  const r = await runProbe({ type: 'mcp', name: 'cve', url: 'https://mcp.example.org/mcp' }, { fetchOpts: { fetchImpl, resolve: pub } });
  assert.equal(r.code, 'auth_required'); assert.equal(r.data.a, 'oauth'); assert.equal(r.data.dcr, true); assert.equal(r.data.issuer, 'auth.example.org');
});

test('MCP per URL: 401 ohne Metadaten = Schlüssel; Name Pflicht; http gesperrt', async () => {
  const fetchImpl = async (url) => json({}, url === 'https://mcp.example.org/mcp' ? 401 : 404);
  assert.equal((await runProbe({ type: 'mcp', name: 'x1', url: 'https://mcp.example.org/mcp' }, { fetchOpts: { fetchImpl, resolve: pub } })).data.a, 'key');
  assert.equal((await runProbe({ type: 'mcp', url: 'https://mcp.example.org/mcp' }, {})).code, 'invalid');
  assert.equal((await runProbe({ type: 'mcp', name: 'x1', url: 'http://mcp.example.org/mcp' }, {})).code, 'blocked');
});
