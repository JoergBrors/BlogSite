import test from 'node:test';
import assert from 'node:assert/strict';
import { createPublicKey, verify, X509Certificate } from 'node:crypto';
import { mkdtempSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { contentDigest, createIdentity, fingerprintOf, normalizeCode, pairingProof, signRequest } from '../src/identity.mjs';
import { Store } from '../src/store.mjs';
import { Connection } from '../src/connect.mjs';
import { createUi } from '../src/ui.mjs';

const tmp = () => mkdtempSync(join(tmpdir(), 'agent-'));
const jsonRes = (status, body) => ({ status, json: async () => body });
const CODE = 'ABCD-EFGH-IJKL-MNOP-QRST-UVWX-YZ';

test('Identität: P-256-Zertifikat, Fingerabdruck = SHA-256 der DER-Daten, ≤ 400 Tage', async () => {
  const id = await createIdentity('test agent');
  const x = new X509Certificate(id.certPem);
  assert.equal(x.publicKey.asymmetricKeyDetails.namedCurve, 'prime256v1');
  assert.equal(id.fingerprint, fingerprintOf(id.certPem));
  assert.equal(id.fingerprint, (await import('node:crypto')).createHash('sha256').update(x.raw).digest('hex'));
  assert.ok(new Date(x.validTo) - new Date(x.validFrom) <= 401 * 86400e3);
  await assert.rejects(createIdentity('x', 900));
});

test('RFC 9421: Signatur ist über Methode, Ziel und Inhalt gebunden und mit dem Zertifikat prüfbar', async () => {
  const id = await createIdentity('t');
  const h = signRequest({ method: 'post', url: 'https://blog.example/api/agent/jobs/claim', body: '{"a":1}', privatePem: id.privatePem, fingerprint: id.fingerprint, now: 1_800_000_000_000 });
  assert.equal(h['content-digest'], contentDigest('{"a":1}'));
  const [, params] = /^sig1=(.*)$/.exec(h['signature-input']);
  assert.match(params, /created=1800000000;expires=1800000120;nonce="[0-9a-f]{24}";keyid="[0-9a-f]{64}";alg="ecdsa-p256-sha256"/);
  const base = (m, u) => [`"@method": ${m}`, `"@target-uri": ${u}`, `"content-digest": ${h['content-digest']}`, '"content-type": application/json', `"@signature-params": ${params}`].join('\n');
  const sig = Buffer.from(/:(.*):/.exec(h.signature)[1], 'base64');
  assert.equal(sig.length, 64);
  const key = createPublicKey(id.certPem);
  const ok = (b) => verify('sha256', Buffer.from(b), { key, dsaEncoding: 'ieee-p1363' }, sig);
  assert.ok(ok(base('POST', 'https://blog.example/api/agent/jobs/claim')));
  assert.ok(!ok(base('GET', 'https://blog.example/api/agent/jobs/claim')));
  assert.ok(!ok(base('POST', 'https://blog.example/api/agent/jobs/tick')));
});

test('Pairing: Code wird weder gespeichert noch bei Fehlern behalten; Schlüssel 0600; Antworten ohne Grund', async () => {
  const dir = tmp();
  const store = new Store(dir);
  let sent;
  const ok = new Connection({ store, fetchImpl: async (url, o) => { sent = { url, body: JSON.parse(o.body) }; return jsonRes(200, { connection_id: 7, status: 'pending' }); } });
  const r = await ok.pair({ baseUrl: 'https://blog.example', name: 'meiner', code: CODE });
  assert.equal(r.status, 'pending');
  assert.equal(sent.url, 'https://blog.example/api/connect/pair');
  assert.equal(sent.body.code, CODE);
  assert.ok(!sent.body.certificate.includes('PRIVATE'), 'privater Schlüssel wird nie übertragen');
  assert.ok(!JSON.stringify(sent.body).includes((await import('node:fs')).readFileSync(join(dir, 'key.pem'), 'utf8').replace(/-----[^-]+-----|\s/g, '').slice(20, 60)));
  for (const f of readdirSync(dir)) { const t = readFileSync(join(dir, f), 'utf8'); assert.ok(!t.includes(normalizeCode(CODE)) && !t.includes(CODE), `Code steht in ${f}`); }
  if (process.platform !== 'win32') assert.equal(statSync(join(dir, 'key.pem')).mode & 0o777, 0o600);
  const dir2 = tmp();
  const bad = new Connection({ store: new Store(dir2), fetchImpl: async () => jsonRes(400, { error: 'invalid_pairing' }) });
  await assert.rejects(bad.pair({ baseUrl: 'https://blog.example', name: 'x', code: CODE }), /abgelehnt/);
  assert.equal(new Store(dir2).hasIdentity(), false, 'bei Fehler bleibt kein Schlüssel zurück');
  await assert.rejects(new Connection({ store: new Store(tmp()) }).pair({ baseUrl: 'http://evil.example', name: 'x', code: CODE }), /https/);
  await assert.rejects(new Connection({ store: new Store(tmp()) }).pair({ baseUrl: 'https://u:p@blog.example', name: 'x', code: CODE }));
});

test('Proof-Format entspricht dem Server (Hash des normalisierten Codes)', async () => {
  const id = await createIdentity('t');
  const p = pairingProof(id.privatePem, 'abcd-efgh-ijkl-mnop-qrst-uvwx-yz', id.fingerprint, 1_800_000_000);
  const hash = (await import('node:crypto')).createHash('sha256').update(CODE.replaceAll('-', '')).digest('hex');
  assert.ok(verify('sha256', Buffer.from(`blogsite-connect-pair-v1\n${hash}\n${id.fingerprint}\n1800000000`), { key: createPublicKey(id.certPem), dsaEncoding: 'ieee-p1363' }, Buffer.from(p, 'base64')));
});

test('Erneuerung: alter Schlüssel bleibt, wenn der neue nicht akzeptiert wird; sonst wird er nach Erfolg gelöscht', async () => {
  const store = new Store(tmp());
  let mode = 'ok';
  const fetchImpl = async (url, o) => {
    if (url.endsWith('/pair')) return jsonRes(200, { connection_id: 1, status: 'pending' });
    if (url.endsWith('/renew')) return jsonRes(200, { staged: 'x' });
    return mode === 'ok' ? jsonRes(200, { status: 'active', scopes: ['agent.claim'] }) : jsonRes(401, {});
  };
  const c = new Connection({ store, fetchImpl });
  await c.pair({ baseUrl: 'https://blog.example', name: 'a', code: CODE });
  const before = store.identity().certPem;
  mode = 'ok';
  await c.renew();
  assert.notEqual(store.identity().certPem, before);
  assert.equal(store.hasOld(), false, 'alter Schlüssel nach erster erfolgreicher Anfrage gelöscht');
  const mid = store.identity().certPem;
  let calls = 0;
  const c2 = new Connection({ store, fetchImpl: async (url) => (url.endsWith('/renew') ? jsonRes(200, {}) : (++calls, jsonRes(401, {}))) });
  await assert.rejects(c2.renew(), /alter Schlüssel bleibt/);
  assert.equal(store.identity().certPem, mid, 'alter Schlüssel wiederhergestellt');
});

async function startUi() {
  const store = new Store(tmp());
  const conn = new Connection({ store, fetchImpl: async () => jsonRes(200, { connection_id: 1, status: 'pending' }) });
  const ui = createUi({ conn, profile: 'connect', version: '0.0.0', port: 0, env: { ANTHROPIC_API_KEY: 'sk-geheim-1234567890' } });
  const port = await new Promise((r) => ui.server.listen(0, '127.0.0.1', () => r(ui.server.address().port)));
  // Port ist erst nach dem Start bekannt: Host-Prüfung nachziehen
  const ui2 = createUi({ conn, profile: 'connect', version: '0.0.0', port, env: { ANTHROPIC_API_KEY: 'sk-geheim-1234567890' } });
  await new Promise((r) => ui.server.close(r));
  await ui2.listen();
  return { ui: ui2, port, store, base: `http://127.0.0.1:${port}` };
}

test('Oberfläche: Host-Prüfung, Token, Cookie, CSRF, Origin, CSP, keine Geheimnisse', async () => {
  const { ui, base, port, store } = await startUi();
  try {
    assert.equal((await fetch(base + '/healthz')).status, 200);
    const http = await import('node:http');
    const rebind = await new Promise((r) => { http.request({ host: '127.0.0.1', port, path: '/healthz', headers: { host: 'evil.example' } }, (res) => { res.resume(); r(res.statusCode); }).end(); });
    assert.equal(rebind, 421, 'DNS-Rebinding-Schutz');
    assert.equal((await fetch(base + '/', { redirect: 'manual' })).status, 401, 'ohne Token kein Zugriff');
    assert.equal((await fetch(base + '/?t=falsch', { redirect: 'manual' })).status, 401);
    const first = await fetch(base + `/?t=${ui.startToken}`, { redirect: 'manual' });
    assert.equal(first.status, 303);
    const cookie = first.headers.get('set-cookie');
    assert.match(cookie, /HttpOnly; SameSite=Lax/);
    const sid = cookie.split(';')[0];
    const page = await fetch(base + '/?b=provider', { headers: { cookie: sid } });
    const html = await page.text();
    const connHtml = await (await fetch(base + '/?b=verbindungen', { headers: { cookie: sid } })).text();
    assert.match(page.headers.get('content-security-policy'), /default-src 'none'/);
    assert.match(page.headers.get('content-security-policy'), /style-src 'self'/);
    assert.ok(!/unsafe-inline|unsafe-eval|script-src/.test(page.headers.get('content-security-policy')), 'CSP ohne unsafe-*');
    for (const a of ['tokens', 'agent']) { const c = await fetch(base + `/assets/${a}.css`); assert.equal(c.status, 200, a); assert.match(c.headers.get('content-type'), /text\/css/); assert.match(await c.text(), /var\(--/); }
    assert.equal((await fetch(base + '/assets/../../etc/passwd')).status === 200, false, 'keine Pfadauflösung außerhalb der Stylesheets');
    assert.equal((await fetch(base + '/assets/evil.css')).status, 401, 'nur die zwei Stylesheets sind öffentlich');
    assert.equal(page.headers.get('cache-control'), 'no-store');
    assert.ok(!html.includes('sk-geheim'), 'Provider-Schlüssel nie im HTML');
    assert.match(html, /ANTHROPIC_API_KEY<\/th><td>gesetzt/);
    const csrf = /name="csrf" value="([0-9a-f]+)"/.exec(connHtml)[1];
    const post = (path, fields, headers = {}) => fetch(base + path, { method: 'POST', redirect: 'manual', headers: { cookie: sid, 'content-type': 'application/x-www-form-urlencoded', ...headers }, body: new URLSearchParams(fields).toString() });
    assert.equal((await post('/pair', { url: 'https://blog.example', name: 'x', code: CODE })).status, 403, 'ohne CSRF');
    assert.equal((await post('/pair', { csrf, url: 'https://blog.example', name: 'x', code: CODE }, { origin: 'http://evil.example' })).status, 403, 'fremde Origin');
    assert.equal((await fetch(base + '/pair', { method: 'POST', redirect: 'manual', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'csrf=' + csrf })).status, 401, 'ohne Sitzung');
    assert.equal((await post('/pair', { csrf, url: 'https://blog.example', name: 'x', code: CODE }, { origin: 'null' })).status, 403, 'Origin null ohne same-origin');
    assert.equal((await post('/pair', { csrf, url: 'https://blog.example', name: 'x', code: CODE }, { origin: 'null', 'sec-fetch-site': 'cross-site' })).status, 403, 'Origin null cross-site');
    const ok0 = await post('/test', { csrf }, { origin: 'null', 'sec-fetch-site': 'same-origin' });
    assert.notEqual(ok0.status, 500, 'Origin null mit same-origin führt nicht zu einem Fehler');
    const ok = await post('/pair', { csrf, url: 'https://blog.example', name: 'x', code: CODE }, { origin: base });
    assert.equal(ok.status, 303);
    assert.ok(store.hasIdentity());
    const after = await (await fetch(base + '/?b=verbindungen', { headers: { cookie: sid } })).text();
    assert.ok(!after.includes(CODE) && /gekoppelt/.test(after));
    for (const b of ['uebersicht', 'verbindungen', 'agenten', 'zeitplaene', 'laufend', 'historie', 'provider', 'mcp-server', 'mcp-tools', 'uebertragungen', 'zertifikate', 'diagnose', 'unbekannt']) {
      const r = await fetch(base + '/?b=' + b, { headers: { cookie: sid } }); const t = await r.text();
      assert.equal(r.status, 200, b); assert.match(t, /<nav class="side" aria-label="Bereiche">/, b);
      assert.ok(!/<style|\sstyle=|<script|\son[a-z]+=/i.test(t), 'keine Inline-Stile, Skripte oder Ereignisattribute in ' + b);
      assert.match(t, /<main class="main" id="inhalt"/, b);
      assert.ok(!t.includes('sk-geheim') && !t.includes('PRIVATE') && !t.includes(CODE), 'keine Geheimnisse in ' + b);
    }
    assert.equal(ok.headers.get('location'), '/?b=verbindungen', 'Rücksprung in den passenden Bereich');
    const th = await post('/theme', { csrf, theme: 'dark' }, { origin: base });
    assert.match(th.headers.get('set-cookie'), /theme=dark;.*SameSite=Strict/);
    assert.match(await (await fetch(base + '/?b=uebersicht', { headers: { cookie: sid + '; theme=dark' } })).text(), /<html lang="de" data-theme="dark">/);
    assert.match(await (await fetch(base + '/?b=uebersicht', { headers: { cookie: sid + '; theme=boese' } })).text(), /<html lang="de"><head>/, 'unbekannte Werte fallen auf System zurück');
    assert.equal((await post('/theme', { csrf, theme: '"><x' }, { origin: base })).status, 303, 'ungültiger Wert wird nur als Fehlermeldung behandelt');
    const diag = await (await fetch(base + '/diagnose', { headers: { cookie: sid } })).text();
    assert.ok(!diag.includes('sk-geheim') && !diag.includes('PRIVATE') && !diag.includes(CODE));
    assert.equal(JSON.parse(diag).providerKeysPresent.ANTHROPIC_API_KEY, true);
    assert.equal((await post('/unpair', { csrf })).status, 303);
    assert.equal(store.hasIdentity(), false, 'Entkoppeln löscht den Schlüssel');
  } finally { await ui.close(); }
});

test('Verbindungen-Bereich: gekoppelt zeigt "Neu koppeln" vorbefüllt, ungekoppelt "Koppeln"', async () => {
  const { renderArea } = await import('../src/areas.mjs');
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const mk = (i) => renderArea('verbindungen', { esc, row: (a, b) => `<tr><td>${a}</td><td>${b}</td></tr>`, i: { scopes: [], ...i }, sess: { csrf: 'x' }, f: () => '', notice: null, notes: '', when: (x) => x });
  const paired = mk({ paired: true, baseUrl: 'https://blog.example', name: 'mein-agent' });
  assert.match(paired, /Neu koppeln/);
  assert.match(paired, /value="https:\/\/blog\.example"/);
  assert.match(paired, /action="\/pair"/);
  const fresh = mk({ paired: false });
  assert.match(fresh, /Mit BlogSite koppeln/);
  assert.doesNotMatch(fresh, /<details>/);
});
