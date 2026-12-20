import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Db } from '../src/db.mjs';
import { AgentRepo } from '../src/repo.mjs';
import { Outbox } from '../src/outbox.mjs';
import { Scheduler } from '../src/scheduler.mjs';
import { PushClient } from '../src/push.mjs';

const KEY = 'age1' + 'q'.repeat(58), T0 = Date.parse('2026-12-20T10:00:00Z'), MIN = 60_000;
const base = { name: 'T', task: 't', instructions: 'i', provider: 'mock', review: true, recipients: [KEY], schedule: { kind: 'interval', minutes: 15 } };

/** Gefälschter BlogSite-Server mit denselben Regeln wie AgentPush (Idempotenz, Befehle, Widerruf). */
function server() {
  const s = { revoked: false, down: false, results: new Map(), events: [], syncs: [], commands: [], acked: new Map(), api: 2, grant: null, receipts: 0 };
  s.call = async (path, body) => {
    if (s.down) throw new Error('net');
    if (s.revoked) return { status: 401, body: { error: 'unauthorized' } };
    if (path.endsWith('/sync')) { s.syncs.push(body); return { status: 200, body: { api: s.api, grant: { valid_until: new Date(s.grant ?? T0 + 72 * 3600_000).toISOString() }, commands: s.commands.filter((c) => !s.acked.has(c.id)) } }; }
    if (path.endsWith('/events')) { s.events.push(...body.events); return { status: 200, body: { stored: true, receipt: 'ev' } }; }
    if (path.endsWith('/results')) { const k = `${body.agent_key}|${body.window_utc ?? body.trigger_id}`; const e = s.results.get(k);
      if (e) return e.cipher_sha256 === body.cipher_sha256 ? { status: 200, body: { stored: true, duplicate: true, receipt: e.receipt } } : { status: 409, body: { error: 'conflict' } };
      s.results.set(k, { ...body, receipt: 'res-' + (++s.receipts) }); return { status: 201, body: { stored: true, duplicate: false, receipt: 'res-' + s.receipts } }; }
    if (path.endsWith('/commands/ack')) { for (const a of body.acks) s.acked.set(a.id, a); return { status: 200, body: { stored: true, receipt: 'ack' } }; }
    return { status: 404, body: {} };
  };
  return s;
}

function env(srv, opts = {}) {
  const dir = opts.dir ?? mkdtempSync(join(tmpdir(), 'agpush-'));
  const clock = { t: opts.t ?? T0 }; const now = () => clock.t;
  const db = new Db(join(dir, 'agent.db')), repo = new AgentRepo(db, now), outbox = new Outbox({ db, now, rand: () => 0.5 });
  const sched = new Scheduler({ db, repo, outbox, now, rand: () => 0.5, runAdapter: async () => ({ text: 'x\n', costCents: 0, providerRunId: 'p' }), encrypt: async (r, t) => new TextEncoder().encode('age-encryption.org/v1\n' + t) });
  const push = new PushClient({ api: (p, b) => srv.call(p, b), db, repo, sched, outbox, version: '9.9.9', now });
  return { dir, db, repo, outbox, sched, push, clock, adv: (m) => { clock.t += m * MIN; } };
}
const cid = (n) => (n.toString(16).padStart(10, '0') + 'ab'.repeat(8));

test('Registrierung/Heartbeat meldet nur Tatsachen und übernimmt die Freigabe; ältere Server-API wird abgelehnt', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base);
  assert.equal((await e.push.sync()).ok, true);
  const b = srv.syncs[0]; assert.equal(b.agent_version, '9.9.9'); assert.equal(b.agents[0].key, 'a-1'); assert.equal(b.agents[0].schedule, 'interval'); assert.equal(b.scheduler.state, 'running');
  assert.equal(e.sched.grantValid(), true);
  srv.api = 1; assert.equal((await e.push.sync()).ok, false); assert.equal(e.push.blocked, true); assert.equal(e.push.lastError, 'server_too_old');
});

test('Befehle: genau einmal wirksam, erneute Lieferung wird nur erneut bestätigt, abgelaufene und unbekannte werden nicht ausgeführt', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base);
  srv.commands = [{ id: cid(1), agent_key: 'a-1', kind: 'run_now', params: {}, expires_at: new Date(T0 + 3600_000).toISOString() },
    { id: cid(2), agent_key: 'a-1', kind: 'pause', expires_at: new Date(T0 + 3600_000).toISOString() },
    { id: cid(3), agent_key: null, kind: 'publish', expires_at: new Date(T0 + 3600_000).toISOString() },
    { id: cid(4), agent_key: 'a-1', kind: 'run_now', expires_at: new Date(T0 - 1000).toISOString() },
    { id: cid(5), agent_key: 'nix', kind: 'run_now', expires_at: new Date(T0 + 3600_000).toISOString() }];
  await e.push.sync(); await e.sched.idle(); await e.push.ackPending();
  assert.equal(e.db.all("SELECT * FROM runs WHERE trigger = 'command'").length, 1);
  assert.equal(e.repo.get('a-1').paused, true);
  assert.equal(srv.acked.get(cid(1)).code, 'ok'); assert.equal(srv.acked.get(cid(3)).code, 'unsupported'); assert.equal(srv.acked.get(cid(5)).code, 'unknown_agent'); assert.equal(srv.acked.has(cid(4)), false, 'abgelaufen: keine Ausführung, keine Bestätigung');
  srv.acked.clear(); await e.push.sync(); await e.push.ackPending(); // Server liefert erneut (z. B. Bestätigung ging verloren)
  assert.equal(e.db.all("SELECT * FROM runs WHERE trigger = 'command'").length, 1, 'nicht doppelt ausgeführt');
  assert.equal(e.db.all('SELECT * FROM commands WHERE ack_sent = 0 AND status IN (\'applied\',\'rejected\')').length, 0);
});

test('Pausierter Agent: run_now wird abgelehnt', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base); e.repo.setPaused('a-1', true);
  srv.commands = [{ id: cid(7), agent_key: 'a-1', kind: 'run_now', expires_at: new Date(T0 + 3600_000).toISOString() }];
  await e.push.sync(); await e.push.ackPending();
  assert.equal(srv.acked.get(cid(7)).code, 'paused'); assert.equal(e.db.all('SELECT * FROM runs').length, 0);
});

test('Serverausfall: lokale Ausführung läuft weiter, Ergebnisse bleiben erhalten und werden nach Wiederverbindung genau einmal übertragen (auch über Neustart)', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base);
  e.sched.setGrant(T0 + 72 * 3600_000); e.sched.tick();
  srv.down = true;
  for (let i = 0; i < 4; i++) { e.adv(15); e.sched.tick(); await e.sched.idle(); await e.push.flush(); }
  assert.equal(e.db.all("SELECT * FROM runs WHERE state='succeeded'").length, 4);
  assert.equal(srv.results.size, 0); assert.ok(e.outbox.stats().pending >= 8);
  e.db.close();
  const e2 = env(srv, { dir: e.dir, t: e.clock.t }); srv.down = false;
  e2.adv(60); // Backoff abwarten
  for (let i = 0; i < 6; i++) { await e2.push.flush(); e2.adv(5); }
  assert.equal(srv.results.size, 4); assert.equal(e2.outbox.stats().pending, 0);
  assert.equal(e2.db.all("SELECT * FROM runs WHERE transfer='delivered'").length, 4);
  // erneute (doppelte) Übertragung desselben Laufs ändert nichts
  const first = [...srv.results.values()][0];
  assert.equal((await srv.call('/api/connect/agent/results', first)).body.duplicate, true);
});

test('Widerruf: nichts wird mehr gesendet, keine neuen Läufe, Einträge bleiben erhalten; nach Wiederherstellung geht es weiter', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base); e.sched.setGrant(T0 + 1e9); e.sched.tick();
  e.adv(15); e.sched.tick(); await e.sched.idle();
  srv.revoked = true;
  assert.equal((await e.push.sync()).status, 401); assert.equal(e.push.blocked, true);
  const r = await e.push.flush(); assert.equal(r.revoked, true); assert.equal(srv.results.size, 0); assert.ok(e.outbox.stats().pending > 0);
  srv.revoked = false; assert.equal((await e.push.sync()).ok, true); assert.equal(e.push.blocked, false);
  e.adv(5); await e.push.flush(); assert.equal(srv.results.size, 1);
});

test('Konflikt (gleicher Lauf, anderer Inhalt) wird nie stillschweigend überschrieben: Übertragung gilt als fehlgeschlagen', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base);
  e.sched.runNow('a-1', 'm1'); e.sched.pump(); await e.sched.idle();
  const row = e.db.get("SELECT payload FROM outbox WHERE kind='result'"); const p = JSON.parse(row.payload);
  srv.results.set(`a-1|${p.trigger_id}`, { ...p, cipher_sha256: 'f'.repeat(64), receipt: 'res-x' });
  await e.push.flush();
  assert.equal(e.outbox.stats().failed, 1); assert.equal(e.db.get('SELECT transfer FROM runs').transfer, 'failed');
});

test('Zwei Agenten laufen unabhängig; Diagnose liefert nur Kennzahlen', async () => {
  const srv = server(), e = env(srv); e.repo.save('a-1', base); e.repo.save('b-2', { ...base, schedule: { kind: 'interval', minutes: 30 } });
  e.sched.tick(); e.adv(30); e.sched.tick(); await e.sched.idle();
  const n = (k) => e.db.all('SELECT * FROM runs WHERE agent_key = ?', k).length;
  assert.equal(n('a-1'), 1); assert.equal(n('b-2'), 1);
  srv.commands = [{ id: cid(9), agent_key: null, kind: 'request_diagnostics', expires_at: new Date(T0 + 7200_000).toISOString() }];
  await e.push.sync(); await e.push.ackPending();
  const d = srv.acked.get(cid(9)).data; assert.equal(d.runs.succeeded, 2); assert.ok(JSON.stringify(d).length < 2048); assert.ok(!JSON.stringify(d).includes('age1'));
});
