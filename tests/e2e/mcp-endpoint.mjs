// E2E: öffentlicher MCP-Endpunkt und OAuth-Metadaten gegen einen eigenen PHP-Server (Port 8767; Dev-Server 8765 bleibt unberührt).
import { spawn, spawnSync } from 'node:child_process';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url)), PORT = 8767, BASE = `http://127.0.0.1:${PORT}`;
const env = { ...process.env, APP_URL: BASE };
const php = (...a) => spawnSync('powershell', ['-NoProfile', '-File', 'tools/php.ps1', ...a], { cwd: ROOT, env, encoding: 'utf8' }).stdout.trim();
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
const post = (body, token, extra = {}) => fetch(`${BASE}/mcp`, { method: 'POST', redirect: 'manual', headers: { 'content-type': 'application/json', ...(token ? { authorization: `Bearer ${token}` } : {}), ...extra }, body: JSON.stringify(body) });
try {
  for (let i = 0; i < 40; i++) { try { await fetch(BASE + '/'); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  const t = php('tests/e2e/mcp-tool.php', 'token', 'articles:read'); assert.match(t, /^bsm_/);
  let r = await post({ jsonrpc: '2.0', id: 1, method: 'ping' });
  assert.equal(r.status, 401); assert.match(r.headers.get('www-authenticate'), /resource_metadata="http:\/\/127\.0\.0\.1:8767\/\.well-known\/oauth-protected-resource\/mcp"/);
  assert.equal((await post({ jsonrpc: '2.0', id: 1, method: 'ping' }, 'bsm_' + 'x'.repeat(43))).status, 401);
  assert.equal((await fetch(`${BASE}/mcp`)).status, 405, 'GET (SSE) wird nicht angeboten');
  assert.equal((await post({ jsonrpc: '2.0', id: 1, method: 'ping' }, t, { origin: 'https://evil.example' })).status, 403, 'fremde Origin');
  r = await post({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18' } }, t); const init = await r.json();
  assert.equal(r.status, 200); assert.equal(init.result.protocolVersion, '2025-06-18');
  const list = await (await post({ jsonrpc: '2.0', id: 2, method: 'tools/list' }, t)).json();
  assert.ok(list.result.tools.every((x) => x.annotations.readOnlyHint) && list.result.tools.some((x) => x.name === 'article_search'), 'Leser sieht nur Lesewerkzeuge');
  const s = await (await post({ jsonrpc: '2.0', id: 3, method: 'tools/call', params: { name: 'article_search', arguments: { query: 'blog' } } }, t)).json();
  assert.equal(s.result.isError, false);
  const w = await (await post({ jsonrpc: '2.0', id: 4, method: 'tools/call', params: { name: 'article_create_draft', arguments: { topic: 'Thema X' } } }, t)).json();
  assert.ok(w.error, 'Schreibwerkzeug ohne Scope abgelehnt');
  // OAuth-Metadaten
  const pr = await (await fetch(`${BASE}/.well-known/oauth-protected-resource/mcp`)).json();
  assert.equal(pr.resource, `${BASE}/mcp`);
  const as = await (await fetch(`${BASE}/.well-known/oauth-authorization-server`)).json();
  assert.deepEqual(as.code_challenge_methods_supported, ['S256']); assert.equal(as.token_endpoint, `${BASE}/oauth/token`);
  // Registrierung nur für bekannte Hosts
  const bad = await fetch(`${BASE}/oauth/register`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ client_name: 'E2E Evil', redirect_uris: ['https://evil.example/cb'] }) });
  assert.equal(bad.status, 400);
  const good = await fetch(`${BASE}/oauth/register`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ client_name: 'E2E Client', redirect_uris: ['https://claude.ai/api/mcp/auth_callback'] }) });
  assert.equal(good.status, 201); const reg = await good.json(); assert.match(reg.client_id, /^mcpc_/);
  // Authorize: ungültige Redirect-URI wird nie weitergeleitet; gültige Anfrage ohne Sitzung führt zur Anmeldung
  const chal = 'A'.repeat(43);
  let a = await fetch(`${BASE}/oauth/authorize?response_type=code&client_id=${reg.client_id}&redirect_uri=${encodeURIComponent('https://evil.example/cb')}&code_challenge=${chal}&code_challenge_method=S256`, { redirect: 'manual' });
  assert.equal(a.status, 400);
  a = await fetch(`${BASE}/oauth/authorize?response_type=code&client_id=${reg.client_id}&redirect_uri=${encodeURIComponent('https://claude.ai/api/mcp/auth_callback')}&code_challenge=${chal}&code_challenge_method=S256`, { redirect: 'manual' });
  assert.ok([302, 303].includes(a.status) && /\/auth\/login/.test(a.headers.get('location')), 'ohne Anmeldung keine Zustimmung');
  const tok = await fetch(`${BASE}/oauth/token`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ grant_type: 'authorization_code', client_id: reg.client_id, code: 'bsc_' + 'x'.repeat(43), code_verifier: 'v'.repeat(50), redirect_uri: 'https://claude.ai/api/mcp/auth_callback' }) });
  assert.equal(tok.status, 400); assert.equal((await tok.json()).error, 'invalid_grant');
  console.log('mcp-endpoint: OK');
} finally {
  php('tests/e2e/mcp-tool.php', 'cleanup'); spawnSync('taskkill', ['/PID', String(server.pid), '/T', '/F']);
}
