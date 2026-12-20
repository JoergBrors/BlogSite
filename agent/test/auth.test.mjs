import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createServer } from 'node:net';
import { createHash } from 'node:crypto';
import { SignJWT, exportJWK, generateKeyPair } from 'jose';
import { Db } from '../src/db.mjs';
import { AgentRepo } from '../src/repo.mjs';
import { Central } from '../src/central.mjs';
import { Store } from '../src/store.mjs';
import { Connection } from '../src/connect.mjs';
import { createUi } from '../src/ui.mjs';
import { LocalAuth, Audit, USERS_TTL_MS } from '../src/auth.mjs';

const TENANT = '11111111-1111-4111-8111-111111111111', CLIENT = '22222222-2222-4222-8222-222222222222', T0 = Date.parse('2026-12-20T10:00:00Z');
const freePort = () => new Promise((r) => { const s = createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => r(p)); }); });
const pack = (users) => { const text = JSON.stringify({ schema: 1, connection: 7, workloads: [], providers: [], users }); return { version: 1, checksum: createHash('sha256').update(text).digest('hex'), package: text }; };

async function setup({ users = [{ oid: 'oid-admin', role: 'admin' }, { oid: 'oid-op', role: 'operator' }, { oid: 'oid-view', role: 'viewer' }], configure = true } = {}) {
  const clock = { t: T0 }, now = () => clock.t;
  const db = new Db(':memory:'), repo = new AgentRepo(db, now), central = new Central({ db, repo, connectionId: () => 7, now });
  central.handle(pack(users)); central.touchSynced();
  const store = new Store(mkdtempSync(join(tmpdir(), 'agauth-'))), conn = new Connection({ store });
  const { publicKey, privateKey } = await generateKeyPair('RS256', { extractable: true });
  const jwk = { ...(await exportJWK(publicKey)), kid: 'k1', alg: 'RS256', use: 'sig' };
  const idp = { claims: {}, key: privateKey, good: privateKey, tokenCalls: [], fail: false };
  const fetchImpl = async (url, o = {}) => {
    if (String(url).endsWith('/discovery/v2.0/keys')) return { ok: true, json: async () => ({ keys: [jwk] }) };
    if (String(url).endsWith('/oauth2/v2.0/token')) {
      idp.tokenCalls.push(new URLSearchParams(String(o.body)));
      if (idp.fail) return { ok: false, json: async () => ({}) };
      const jwt = await new SignJWT({ tid: TENANT, oid: 'oid-admin', nonce: idp.nonce, ...idp.claims }).setProtectedHeader({ alg: 'RS256', kid: 'k1' }).setIssuer(idp.iss ?? `https://login.microsoftonline.com/${TENANT}/v2.0`).setAudience(idp.aud ?? CLIENT)
        .setIssuedAt(Math.floor(clock.t / 1000)).setExpirationTime(Math.floor(clock.t / 1000) + (idp.ttl ?? 3600)).sign(idp.key);
      return { ok: true, json: async () => ({ id_token: jwt }) };
    }
    throw new Error('unerwartet ' + url);
  };
  const port = await freePort();
  const auth = new LocalAuth({ store, db, central, audit: new Audit(db, now), fetchImpl, now, port });
  if (configure) auth.setConfig(TENANT, CLIENT);
  const ui = createUi({ auth, conn, definitions: repo, profile: 'connect', version: '0', port, now, env: {}, runtime: null });
  await ui.listen();
  const base = `http://127.0.0.1:${port}`;
  /** Anmeldung durchspielen; liefert Cookie oder Statuscode. */
  const login = async (oid, tweak = {}) => {
    const r = await fetch(base + '/auth/login', { redirect: 'manual' });
    const loc = new URL(r.headers.get('location'));
    idp.nonce = loc.searchParams.get('nonce'); Object.assign(idp, tweak, { claims: { oid, ...(tweak.claims ?? {}) } });
    const cb = await fetch(`${base}/auth/callback?code=c1&state=${tweak.state ?? loc.searchParams.get('state')}`, { redirect: 'manual' });
    return { status: cb.status, cookie: (cb.headers.get('set-cookie') ?? '').split(';')[0], loc, body: cb.status === 403 ? await cb.text() : '' };
  };
  return { ui, base, auth, idp, db, clock, port, store, login, central, close: () => ui.close() };
}
const get = (e, path, cookie) => fetch(e.base + path, { redirect: 'manual', headers: { cookie } });
const csrfOf = async (e, cookie) => (await (await get(e, '/?b=agenten', cookie)).text()).match(/name="csrf" value="([0-9a-f]+)"/)?.[1];
const post = (e, path, cookie, csrf, body = {}) => fetch(e.base + path, { method: 'POST', redirect: 'manual', headers: { cookie, 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf, ...body }) });

test('PKCE: S256-Challenge passt zum gesendeten Verifier; Umleitung nur auf localhost; kein Client-Geheimnis', async () => {
  const e = await setup();
  try {
    const l = await e.login('oid-admin');
    assert.equal(l.status, 303);
    assert.equal(l.loc.origin + l.loc.pathname, `https://login.microsoftonline.com/${TENANT}/oauth2/v2.0/authorize`);
    assert.equal(l.loc.searchParams.get('code_challenge_method'), 'S256'); assert.equal(l.loc.searchParams.get('redirect_uri'), `http://localhost:${e.port}/auth/callback`);
    const sent = e.idp.tokenCalls[0];
    assert.equal(createHash('sha256').update(sent.get('code_verifier')).digest('base64url'), l.loc.searchParams.get('code_challenge'));
    assert.equal(sent.has('client_secret'), false);
  } finally { await e.close(); }
});

test('Anmeldung: Rolle aus der zentralen Benutzerliste; Operator steuert nur Läufe, Viewer liest nur; Audit schreibt mit', async () => {
  const e = await setup();
  try {
    const adm = await e.login('oid-admin'); assert.equal(adm.status, 303); assert.ok(adm.cookie.startsWith('sid='));
    const page = await (await get(e, '/?b=benutzer', adm.cookie)).text();
    assert.match(page, /oid-admin/); assert.match(page, /Administrator/); assert.match(page, /Start-Token<\/th><td>abgeschaltet/);
    const op = await e.login('oid-op'), vw = await e.login('oid-view');
    const [aC, oC, vC] = await Promise.all([csrfOf(e, adm.cookie), csrfOf(e, op.cookie), csrfOf(e, vw.cookie)]);
    assert.equal((await post(e, '/agents/save', op.cookie, oC, { id: 'x1' })).status, 403, 'Operator darf nicht konfigurieren');
    assert.notEqual((await post(e, '/agents/pause', op.cookie, oC, { id: 'x1' })).status, 403, 'Operator darf Läufe steuern (hier 404: keine Runtime im Test)');
    assert.equal((await post(e, '/agents/pause', vw.cookie, vC, { id: 'x1' })).status, 403, 'Viewer darf nichts');
    assert.equal((await post(e, '/auth/config', op.cookie, oC, { tenant: TENANT, client: CLIENT })).status, 403);
    assert.equal((await post(e, '/auth/recovery-set', adm.cookie, aC)).status, 303);
    const log = e.db.all('SELECT actor, action, outcome FROM audit ORDER BY id');
    assert.ok(log.some((x) => x.actor === 'oid-op' && x.action === '/agents/save' && x.outcome === 'denied'));
    assert.ok(log.some((x) => x.actor === 'oid-admin' && x.action === 'login' && x.outcome === 'ok'));
    assert.equal((await post(e, '/auth/logout', adm.cookie, aC)).status, 303);
    assert.equal((await get(e, '/?b=agenten', adm.cookie)).status, 401, 'nach Abmeldung ungültig');
  } finally { await e.close(); }
});

test('Gefälschte oder fehlerhafte Tokens werden abgewiesen', async () => {
  const e = await setup();
  try {
    const other = (await generateKeyPair('RS256')).privateKey;
    assert.equal((await e.login('oid-admin')).status, 303, 'Kontrolle: ohne Manipulation gelingt die Anmeldung');
    for (const [name, tweak] of [['fremde Signatur', { key: other }], ['falsche Zielgruppe', { aud: 'x' }], ['falscher Aussteller', { iss: 'https://evil.example/v2.0' }], ['abgelaufen', { ttl: -3600 }], ['falscher Mandant', { claims: { tid: '33333333-3333-4333-8333-333333333333' } }], ['falsche Nonce', { claims: { nonce: 'x' } }], ['kein oid', { claims: { oid: undefined } }], ['Tokenendpunkt lehnt ab', { fail: true }]]) {
      Object.assign(e.idp, { key: e.idp.good, aud: undefined, iss: undefined, ttl: undefined, fail: false });
      const l = await e.login('oid-admin', tweak);
      assert.equal(l.status, 403, name); assert.equal(l.cookie, '', name);
    }
  } finally { await e.close(); }
});

test('State nur einmal verwendbar; unbekanntes Konto und veraltete Benutzerliste werden abgewiesen', async () => {
  const e = await setup();
  try {
    const l = await e.login('oid-admin'); assert.equal(l.status, 303);
    const replay = await fetch(`${e.base}/auth/callback?code=c1&state=${l.loc.searchParams.get('state')}`, { redirect: 'manual' }); assert.equal(replay.status, 403, 'State-Replay');
    assert.equal((await fetch(`${e.base}/auth/callback?code=c1&state=erfunden`, { redirect: 'manual' })).status, 403);
    const stranger = await e.login('oid-fremd'); assert.equal(stranger.status, 403); assert.match(stranger.body, /nicht freigegeben/);
    e.clock.t += USERS_TTL_MS + 1000; // 12 h ohne Synchronisation
    const stale = await e.login('oid-admin'); assert.equal(stale.status, 403); assert.match(stale.body, /veraltet/);
    e.central.touchSynced(); assert.equal((await e.login('oid-admin')).status, 303, 'nach Synchronisation wieder möglich');
    assert.ok(e.db.all('SELECT outcome FROM audit').some((x) => x.outcome === 'offline_expired'));
  } finally { await e.close(); }
});

test('Sitzung läuft im Leerlauf ab; Entzug in der Benutzerliste gilt für neue Anmeldungen', async () => {
  const e = await setup();
  try {
    const a = await e.login('oid-op'); assert.equal((await get(e, '/?b=agenten', a.cookie)).status, 200);
    e.clock.t += 31 * 60_000; e.central.touchSynced();
    assert.equal((await get(e, '/?b=agenten', a.cookie)).status, 401, 'Leerlauf > 30 min');
    e.central.handle({ ...pack([{ oid: 'oid-admin', role: 'admin' }]), version: 2, checksum: undefined, package: undefined }); // ungültiges Paket ändert nichts
    const text = JSON.stringify({ schema: 1, connection: 7, workloads: [], providers: [], users: [{ oid: 'oid-admin', role: 'admin' }] });
    e.central.handle({ version: 2, checksum: createHash('sha256').update(text).digest('hex'), package: text });
    assert.equal((await e.login('oid-op')).status, 403, 'entzogen');
  } finally { await e.close(); }
});

test('Start-Token: nur in der Ersteinrichtung; danach nur persönliche Anmeldung oder Recovery (mit Sperre nach Fehlversuchen)', async () => {
  const first = await setup({ users: [], configure: false });
  try {
    const tok = first.ui.startToken, r = await fetch(`${first.base}/?t=${tok}`, { redirect: 'manual' });
    assert.equal(r.status, 303, 'Ersteinrichtung: Start-Token gilt');
  } finally { await first.close(); }
  const e = await setup();
  try {
    assert.equal((await fetch(`${e.base}/?t=${e.ui.startToken}`, { redirect: 'manual' })).status, 401, 'Start-Token abgeschaltet');
    const adm = await e.login('oid-admin'); const csrf = await csrfOf(e, adm.cookie);
    const flash = await (await fetch(e.base + '/?b=benutzer', { headers: { cookie: adm.cookie } })).text(); void flash;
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
