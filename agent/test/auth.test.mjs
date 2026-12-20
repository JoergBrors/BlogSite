import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createServer } from 'node:net';
import { createHash } from 'node:crypto';
import { Db } from '../src/db.mjs';
import { AgentRepo } from '../src/repo.mjs';
import { Central } from '../src/central.mjs';
import { Store } from '../src/store.mjs';
import { createUi } from '../src/ui.mjs';
import { LocalAuth, Audit, USERS_TTL_MS, mayPost } from '../src/auth.mjs';

const T0 = Date.parse('2026-12-20T10:00:00Z');
const freePort = () => new Promise((r) => { const s = createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => r(p)); }); });
const USERS = [{ oid: 'au-1', role: 'runtime_admin', name: 'Admin', sv: 1 }, { oid: 'au-2', role: 'operator', name: 'Operator', sv: 1 }, { oid: 'au-3', role: 'viewer', name: 'Viewer', sv: 1 }];
const pack = (users, version = 1) => { const text = JSON.stringify({ schema: 1, connection: 7, workloads: [], providers: [], users }); return { version, checksum: createHash('sha256').update(text).digest('hex'), package: text }; };

async function setup({ users = USERS, paired = true } = {}) {
  const clock = { t: T0 }, now = () => clock.t;
  const db = new Db(':memory:'), repo = new AgentRepo(db, now), central = new Central({ db, repo, connectionId: () => 7, now });
  central.handle(pack(users)); central.touchSynced();
  const store = new Store(mkdtempSync(join(tmpdir(), 'agauth-')));
  if (paired) store.saveState({ baseUrl: 'https://blog.example', connectionId: 7 });
  // Simulierter BlogSite-Server: gibt Autorisierungscodes aus und löst sie runtime-gebunden, einmalig und mit PKCE-Prüfung ein
  const server = { codes: new Map(), calls: [], conn: 7 };
  const conn = { paired, info: () => ({ paired, baseUrl: 'https://blog.example', name: 'test', fingerprint: null, certNotAfter: null, lastContact: null, lastError: null }), async request(method, path, body) {
    server.calls.push({ method, path, body });
    const c = server.codes.get(body.code); server.codes.delete(body.code);
    if (!c || c.conn !== server.conn || createHash('sha256').update(body.verifier).digest('base64url') !== c.challenge) return { status: 400, body: { error: 'invalid_grant' } };
    return { status: 200, body: { user: { oid: c.oid, name: 'X' }, role: 'operator', sv: 1 } };
  } };
  const port = await freePort();
  const auth = new LocalAuth({ store, conn, db, central, audit: new Audit(db, now), now, port });
  const ui = createUi({ auth, conn, definitions: repo, profile: 'connect', version: '0', port, now, env: {}, runtime: null, log: (m) => process.env.DBG && console.log(m) });
  await ui.listen();
  const base = `http://127.0.0.1:${port}`;
  /** Anmeldung durchspielen: Anmeldeseite (BlogSite) → Code → Rückleitung an die lokale Oberfläche. */
  const login = async (oid, o = {}) => {
    const r = await fetch(base + '/auth/login', { redirect: 'manual' });
    const loc = new URL(r.headers.get('location'));
    const code = 'code-' + Math.random().toString(36).slice(2) + 'x'.repeat(10);
    server.codes.set(code, { oid, conn: o.conn ?? 7, challenge: loc.searchParams.get('challenge') });
    const cb = await fetch(`${base}/auth/callback?code=${o.code ?? code}&state=${o.state ?? loc.searchParams.get('state')}`, { redirect: 'manual' });
    return { status: cb.status, cookie: (cb.headers.get('set-cookie') ?? '').split(';')[0], loc, code, body: cb.status === 403 ? await cb.text() : '' };
  };
  return { ui, base, auth, db, clock, port, store, login, central, server, close: () => ui.close() };
}
const get = (e, path, cookie) => fetch(e.base + path, { redirect: 'manual', headers: { cookie } });
const csrfOf = async (e, cookie) => (await (await get(e, '/?b=agenten', cookie)).text()).match(/name="csrf" value="([0-9a-f]+)"/)?.[1];
const post = (e, path, cookie, csrf, body = {}) => fetch(e.base + path, { method: 'POST', redirect: 'manual', headers: { cookie, 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf, ...body }) });

test('PKCE: Anmeldeseite liegt auf BlogSite, Challenge S256 passt zum eingelösten Verifier, Rückleitung nur auf localhost; kein Entra, kein Geheimnis', async () => {
  const e = await setup();
  try {
    const l = await e.login('au-1');
    assert.equal(l.status, 303);
    assert.equal(l.loc.origin + l.loc.pathname, 'https://blog.example/auth/agent');
    assert.equal(l.loc.searchParams.get('rt'), '7'); assert.equal(l.loc.searchParams.get('redirect'), `http://localhost:${e.port}/auth/callback`);
    const sent = e.server.calls[0];
    assert.equal(sent.path, '/api/connect/agent/auth/exchange');
    assert.equal(createHash('sha256').update(sent.body.verifier).digest('base64url'), l.loc.searchParams.get('challenge'));
    assert.deepEqual(Object.keys(sent.body).sort(), ['code', 'verifier']);
  } finally { await e.close(); }
});

test('Anmeldung: Rolle aus der zentralen Benutzerliste; Operator steuert nur Läufe, Viewer liest nur; Audit schreibt mit', async () => {
  const e = await setup();
  try {
    const adm = await e.login('au-1'); assert.equal(adm.status, 303); assert.ok(adm.cookie.startsWith('sid='));
    const page = await (await get(e, '/?b=benutzer', adm.cookie)).text();
    assert.match(page, /au-1/); assert.match(page, /Runtime Administrator/); assert.match(page, /Start-Token<\/th><td>abgeschaltet/);
    const op = await e.login('au-2'), vw = await e.login('au-3');
    const [aC, oC, vC] = await Promise.all([csrfOf(e, adm.cookie), csrfOf(e, op.cookie), csrfOf(e, vw.cookie)]);
    assert.equal((await post(e, '/agents/save', op.cookie, oC, { id: 'x1' })).status, 403, 'Operator darf nicht konfigurieren');
    assert.notEqual((await post(e, '/agents/pause', op.cookie, oC, { id: 'x1' })).status, 403, 'Operator darf Läufe steuern (hier 404: keine Runtime im Test)');
    assert.equal((await post(e, '/agents/pause', vw.cookie, vC, { id: 'x1' })).status, 403, 'Viewer darf nichts');
    assert.equal((await post(e, '/auth/recovery-set', op.cookie, oC)).status, 403);
    assert.equal((await post(e, '/auth/recovery-set', adm.cookie, aC)).status, 303);
    const log = e.db.all('SELECT actor, action, outcome FROM audit ORDER BY id');
    assert.ok(log.some((x) => x.actor === 'Operator' && x.action === '/agents/save' && x.outcome === 'denied'));
    assert.ok(log.some((x) => x.actor === 'Admin' && x.action === 'login' || x.action === 'login'));
    assert.equal((await post(e, '/auth/logout', adm.cookie, aC)).status, 303);
    assert.equal((await get(e, '/?b=agenten', adm.cookie)).status, 401, 'nach Abmeldung ungültig');
  } finally { await e.close(); }
});

test('Rollenmatrix der lokalen Oberfläche (deny by default)', () => {
  assert.equal(mayPost('runtime_admin', '/agents/save'), true);
  assert.equal(mayPost('workload_admin', '/agents/save'), true); assert.equal(mayPost('workload_admin', '/central/approve'), false);
  assert.equal(mayPost('operator', '/agents/run'), true); assert.equal(mayPost('operator', '/agents/save'), false);
  assert.equal(mayPost('security_admin', '/central/approve'), true); assert.equal(mayPost('security_admin', '/agents/run'), false);
  assert.equal(mayPost('mcp_admin', '/mcp/approve'), true); assert.equal(mayPost('mcp_admin', '/central/approve'), false);
  assert.equal(mayPost('auditor', '/agents/run'), false); assert.equal(mayPost('viewer', '/agents/run'), false);
  assert.equal(mayPost('unbekannt', '/agents/run'), false); assert.equal(mayPost('viewer', '/theme'), true);
});

test('Autorisierungscode: nur einmal, nur für diese Runtime, nur mit zugehörigem Verifier; State nur einmal', async () => {
  const e = await setup();
  try {
    const l = await e.login('au-1'); assert.equal(l.status, 303);
    const replay = await fetch(`${e.base}/auth/callback?code=${l.code}&state=${l.loc.searchParams.get('state')}`, { redirect: 'manual' }); assert.equal(replay.status, 403, 'State-Replay');
    assert.equal((await fetch(`${e.base}/auth/callback?code=x&state=erfunden`, { redirect: 'manual' })).status, 403);
    assert.equal((await e.login('au-1', { conn: 9 })).status, 403, 'Code einer anderen Runtime');
    assert.equal((await e.login('au-1', { code: 'unbekannt-unbekannt-12345' })).status, 403, 'unbekannter Code');
    assert.equal((await e.login('au-1', { state: 'fremder-state' })).status, 403, 'fremder State');
  } finally { await e.close(); }
});

test('Unbekanntes Konto, noch nicht synchronisierte Zuordnung und veraltete Benutzerliste werden abgewiesen', async () => {
  const e = await setup();
  try {
    const stranger = await e.login('au-99'); assert.equal(stranger.status, 403); assert.match(stranger.body, /noch nicht bekannt/);
    e.clock.t += USERS_TTL_MS + 1000; // zu lange ohne Synchronisation
    const stale = await e.login('au-1'); assert.equal(stale.status, 403); assert.match(stale.body, /veraltet/);
    e.central.touchSynced(); assert.equal((await e.login('au-1')).status, 303, 'nach Synchronisation wieder möglich');
    assert.ok(e.db.all('SELECT outcome FROM audit').some((x) => x.outcome === 'offline_expired'));
  } finally { await e.close(); }
});

test('Sitzung: Leerlauf, Rollenentzug, Sperre und Sitzungswiderruf wirken mit der nächsten Synchronisation', async () => {
  const e = await setup();
  try {
    const a = await e.login('au-2'); assert.equal((await get(e, '/?b=agenten', a.cookie)).status, 200);
    e.clock.t += 31 * 60_000; e.central.touchSynced();
    assert.equal((await get(e, '/?b=agenten', a.cookie)).status, 401, 'Leerlauf > 30 min');
    const b = await e.login('au-2'); assert.equal((await get(e, '/?b=agenten', b.cookie)).status, 200);
    e.central.handle(pack(USERS.map((u) => u.oid === 'au-2' ? { ...u, sv: 2 } : u), 2)); // Sitzungen widerrufen (sv erhöht)
    assert.equal((await get(e, '/?b=agenten', b.cookie)).status, 401, 'Sitzungswiderruf');
    const c = await e.login('au-2'); assert.equal(c.status, 303);
    e.central.handle(pack(USERS.filter((u) => u.oid !== 'au-2'), 3)); // Entzug/Sperre: Konto fehlt in der Liste
    assert.equal((await get(e, '/?b=agenten', c.cookie)).status, 401, 'entzogen');
    assert.equal((await e.login('au-2')).status, 403, 'entzogen: keine neue Anmeldung');
    e.central.handle(pack(USERS.map((u) => u.oid === 'au-1' ? { ...u, role: 'viewer' } : u), 4));
    const d = await e.login('au-1'); const page = await (await get(e, '/?b=agenten', d.cookie)).text();
    assert.equal((await post(e, '/agents/pause', d.cookie, page.match(/name="csrf" value="([0-9a-f]+)"/)?.[1], { id: 'x' })).status, 403, 'Rolle herabgestuft');
  } finally { await e.close(); }
});

test('Start-Token: nur in der Ersteinrichtung; danach nur persönliche Anmeldung oder Recovery (mit Sperre nach Fehlversuchen)', async () => {
  const first = await setup({ users: [], paired: false });
  try {
    const tok = first.ui.startToken, r = await fetch(`${first.base}/?t=${tok}`, { redirect: 'manual' });
    assert.equal(r.status, 303, 'Ersteinrichtung: Start-Token gilt');
  } finally { await first.close(); }
  const e = await setup();
  try {
    assert.equal((await fetch(`${e.base}/?t=${e.ui.startToken}`, { redirect: 'manual' })).status, 401, 'Start-Token abgeschaltet');
    const adm = await e.login('au-1'); const csrf = await csrfOf(e, adm.cookie);
    await post(e, '/auth/recovery-set', adm.cookie, csrf);
    const msg = (await (await get(e, '/?b=benutzer', adm.cookie)).text()).match(/Passphrase[^:]*: ([A-Za-z0-9_-]{20,})/)?.[1];
    assert.ok(msg, 'Passphrase wird einmal angezeigt');
    assert.equal((await get(e, '/?b=benutzer', adm.cookie).then((r) => r.text())).includes(msg), false, 'und danach nicht mehr');
    assert.ok(!JSON.stringify(e.store.state()).includes(msg), 'nur der Hash wird gespeichert');
    const rec = (p) => fetch(e.base + '/auth/recovery', { method: 'POST', redirect: 'manual', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ passphrase: p }) });
    const ok = await rec(msg); assert.equal(ok.status, 303); assert.ok(ok.headers.get('set-cookie').startsWith('sid='));
    for (let i = 0; i < 5; i++) assert.equal((await rec('falsch' + i)).status, 403);
    assert.equal((await rec(msg)).status, 429, 'gesperrt nach Fehlversuchen');
    assert.ok(e.db.all('SELECT actor, outcome FROM audit').some((x) => x.actor === 'recovery' && x.outcome === 'ok'));
  } finally { await e.close(); }
});
