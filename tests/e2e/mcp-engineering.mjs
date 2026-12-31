// E2E (AP16): lokaler MCP-Transport für den Engineering-Workflow — Authentifizierung, Scope-Prüfung, Werkzeugfreigabe und Workflow über HTTP/JSON-RPC.
// Eigener PHP-Server auf Port 8768 (Dev-Server 8765 bleibt unberührt); nur synthetische Daten (Besitzer tst-e2e-eng*), alles wird aufgeräumt. Keine Live-Abrufe, keine Aktivierung.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import assert from 'node:assert/strict';
import { writeFileSync, mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url)), PORT = 8768, BASE = `http://127.0.0.1:${PORT}`;
const env = { ...process.env, APP_URL: BASE };
const php = (...a) => spawnSync('powershell', ['-NoProfile', '-File', 'tools/php.ps1', ...a], { cwd: ROOT, env, encoding: 'utf8' }).stdout.trim();
const helper = (...a) => php('tests/e2e/mcp-engineering.php', ...a);
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
// node:http statt fetch (Node 24/undici bricht beim Verbindungsende des PHP-Entwicklungsservers mit einer Assertion ab; gilt auch für tests/e2e/mcp-endpoint.mjs)
const send = (path, method, headers, body) => new Promise((res, rej) => { const q = http.request({ host: '127.0.0.1', port: PORT, path, method, headers: { connection: 'close', ...headers, ...(body ? { 'content-length': Buffer.byteLength(body) } : {}) } }, (r) => { let d = ''; r.setEncoding('utf8'); r.on('data', (c) => (d += c)); r.on('end', () => res({ status: r.statusCode, headers: r.headers, text: d })); }); q.on('error', rej); q.setTimeout(20000, () => q.destroy(new Error('timeout'))); if (body) q.write(body); q.end(); });
const post = async (body, token) => { const r = await send('/mcp', 'POST', { 'content-type': 'application/json', ...(token ? { authorization: `Bearer ${token}` } : {}) }, JSON.stringify(body)); return { status: r.status, headers: r.headers, json: async () => JSON.parse(r.text) }; };
let id = 0; const rpc = async (token, method, params) => { const r = await post({ jsonrpc: '2.0', id: ++id, method, ...(params ? { params } : {}) }, token); return { status: r.status, body: await r.json().catch(() => null) }; };
const call = async (token, name, args = {}) => { const r = await rpc(token, 'tools/call', { name, arguments: args }); return { ...r, err: r.body?.error ?? null, isError: !!r.body?.result?.isError, data: r.body?.result?.structuredContent ?? null }; };
const checks = []; const check = (name, fn) => { try { fn(); checks.push({ name, status: 'PASS' }); } catch (e) { checks.push({ name, status: 'FAIL', error: String(e.message).slice(0, 200) }); throw e; } };
const CAT = { schemaVersion: 1, id: 'tst-e2e-eng-cat', name: 'E2E', visibility: 'public', sources: [{ id: 's1', name: 'S', type: 'rss', url: 'https://example.org/feed.xml', enabled: false, trust: 'official' }] };
let created = '';
try {
  for (let i = 0; i < 40; i++) { try { await send('/', 'GET', {}); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  created = helper('grants-existing'); // Werkzeuge ohne vorhandene Freigabezeile (nur diese werden am Ende wieder entfernt)
  helper('user', 'tst-e2e-eng', 'BlogSite.Admin'); helper('user', 'tst-e2e-eng2', 'BlogSite.Admin'); helper('user', 'tst-e2e-eng-author', 'BlogSite.Author');
  const scoped = helper('token', 'tst-e2e-eng', 'engineering:propose,articles:read'), readOnly = helper('token', 'tst-e2e-eng', 'articles:read'), other = helper('token', 'tst-e2e-eng2', 'engineering:propose'), notAdmin = helper('token', 'tst-e2e-eng-author', 'engineering:propose');
  for (const t of [scoped, readOnly, other, notAdmin]) assert.match(t, /^bsm_/);
  // Authentifizierung
  let r = await rpc(null, 'ping'); check('ohne Token: 401 mit Challenge', () => assert.equal(r.status, 401));
  r = await rpc('bsm_' + 'x'.repeat(43), 'ping'); check('ungültiges Token: 401', () => assert.equal(r.status, 401));
  r = await rpc(notAdmin, 'ping'); check('Token eines Nicht-Administrators: Scope wirkungslos (401)', () => assert.equal(r.status, 401));
  // Werkzeugfreigabe (Standard: aus) und Scope
  let list = await rpc(scoped, 'tools/list'); const names = (l) => l.body.result.tools.map((x) => x.name);
  check('Engineering-Werkzeuge sind ohne Freigabe nicht sichtbar', () => assert.ok(!names(list).includes('engineering_start')));
  helper('grants', 'on');
  list = await rpc(scoped, 'tools/list'); check('mit Freigabe und Scope sichtbar (Orchestrierung in wenigen Aufrufen)', () => { for (const n of ['engineering_start', 'engineering_overview', 'engineering_dispatch', 'draft_submit', 'quality_report_get']) assert.ok(names(list).includes(n), n); });
  list = await rpc(readOnly, 'tools/list'); check('ohne Scope engineering:propose nicht sichtbar', () => assert.ok(!names(list).includes('engineering_start')));
  r = await call(readOnly, 'engineering_start', { goal: 'Apple Security Releases' }); check('ohne Scope: Aufruf abgelehnt (JSON-RPC-Fehler)', () => assert.ok(r.err));
  // Workflow über den Transport
  const run = await call(scoped, 'engineering_start', { goal: 'E2E Apple Security Releases', idempotencyKey: 'e2e-1' }); check('engineering_start', () => { assert.equal(run.isError, false); assert.match(run.data.id, /^[0-9A-Z]{26}$/); assert.equal(run.data.dispatched, false); });
  const rid = run.data.id;
  const again = await call(scoped, 'engineering_start', { goal: 'E2E Apple Security Releases', idempotencyKey: 'e2e-1' }); check('idempotent', () => assert.equal(again.data.id, rid));
  r = await call(other, 'engineering_status', { runId: rid }); check('fremder Besitzer sieht den Lauf nicht', () => assert.equal(r.isError, true));
  r = await call(other, 'engineering_overview', { runId: rid }); check('fremder Besitzer: auch kein Überblick', () => assert.equal(r.isError, true));
  const sv = await call(scoped, 'draft_save', { runId: rid, kind: 'catalog', target: CAT.id, json: JSON.stringify(CAT) }); check('draft_save (validiert, versioniert)', () => { assert.equal(sv.isError, false); assert.equal(sv.data.version, 1); });
  const bad = await call(scoped, 'draft_save', { runId: rid, kind: 'catalog', target: CAT.id, json: JSON.stringify({ ...CAT, sources: [{ ...CAT.sources[0], url: 'http://127.0.0.1/x' }] }) }); check('ungültige/unsichere Konfiguration wird abgelehnt', () => assert.equal(bad.isError, true));
  const va = await call(scoped, 'draft_validate', { runId: rid, version: 1 }); check('draft_validate erzeugt Konfigurationsbericht', () => assert.equal(va.isError, false));
  const ov = await call(scoped, 'engineering_overview', { runId: rid }); check('engineering_overview: ein Aufruf zeigt fehlende Berichte (dryrun/quality) als nicht nachgewiesen', () => { assert.equal(ov.isError, false); assert.deepEqual(ov.data.missingReports.sort(), ['dryrun', 'quality']); assert.equal(ov.data.submittable, false); assert.equal(ov.data.draft.version, 1); });
  const act = await call(scoped, 'catalog_get', { catalog: CAT.id }); check('Entwurf ist kein aktiver Catalog (nichts aktiviert)', () => assert.ok(act.isError || act.err || !act.data?.definition));
  const cn = await call(scoped, 'engineering_cancel', { runId: rid }); check('engineering_cancel', () => assert.equal(cn.data.state, 'cancelled'));
  r = await call(scoped, 'draft_get', { runId: rid }); check('Entwurf bleibt nach Abbruch erhalten', () => assert.equal(r.isError, false));
  const out = { generated: new Date().toISOString(), synthetic: true, live: false, port: PORT, checks }; mkdirSync(`${ROOT}artifacts/capability-coverage`, { recursive: true }); writeFileSync(`${ROOT}artifacts/capability-coverage/mcp-engineering-e2e.json`, JSON.stringify(out, null, 2));
  console.log(`mcp-engineering: ${checks.filter((c) => c.status === 'PASS').length} PASS, ${checks.filter((c) => c.status !== 'PASS').length} FAIL`);
} finally {
  helper('cleanup'); helper('grants-cleanup', created); spawnSync('taskkill', ['/PID', String(server.pid), '/T', '/F']);
}
