// Runtime Health Protocol V2 (ADR-CONNECT-021): Fähigkeiten, Komponentenzustand, Delta, Takt/Backoff, keine Rechteerweiterung durch Serverdaten.
import test from 'node:test';
import assert from 'node:assert/strict';
import { COMMANDS, PushClient } from '../src/push.mjs';
import { deriveCapabilities, buildComponents, revision, HealthReporter, PROTOCOL, HEALTH_INTERVAL_MS } from '../src/runtime-health.mjs';

const inp = (o = {}) => ({ state: 'running', outbox: { pending: 0, failed: 0 }, dbOk: true, worker: true, caps: deriveCapabilities(COMMANDS, { worker: true }), ...o });

test('Fähigkeiten werden aus Befehlen und Worker-Konfiguration abgeleitet, nicht aus dem Profilnamen', () => {
  const w = deriveCapabilities(COMMANDS, { worker: true });
  assert.ok(w.includes('engineering.run') && w.includes('engineering.execute') && w.includes('catalog.enrich'));
  const plain = deriveCapabilities(COMMANDS, { worker: false });
  assert.ok(!plain.includes('catalog.enrich') && plain.includes('engineering.run'));
  assert.ok(!deriveCapabilities(['run_now']).includes('engineering.execute'));
  assert.ok(w.length <= 40 && w.every((c) => /^[a-z_.]{2,30}$/.test(c)));
});

test('Komponentenzustand: Unbekanntes bleibt unknown, Fehler werden sichtbar', () => {
  const ok = buildComponents(inp());
  assert.equal(ok.scheduler, 'ready'); assert.equal(ok.storage, 'ready'); assert.equal(ok.provider, 'unknown'); assert.equal(ok.engineering, 'ready');
  const bad = buildComponents(inp({ state: 'outbox_full', dbOk: false, outbox: { pending: 900, failed: 2 }, caps: [] }));
  assert.equal(bad.storage, 'unavailable'); assert.equal(bad.scheduler, 'degraded'); assert.equal(bad.outbox, 'degraded'); assert.equal(bad.engineering, 'unavailable');
  assert.equal(buildComponents(inp({ worker: false })).catalog, 'not_applicable');
});

test('Revision ist stabil und reihenfolgeunabhängig', () => {
  assert.equal(revision({ a: 'ready', b: 'degraded' }), revision({ b: 'degraded', a: 'ready' }));
  assert.notEqual(revision({ a: 'ready' }), revision({ a: 'degraded' }));
  assert.match(revision({ a: 'ready' }), /^[0-9a-f]{16}$/);
});

test('Delta: Health wird bei Änderung und alle 5 Minuten gesendet, Fähigkeiten nur einmal', () => {
  let t = 1_000_000; const r = new HealthReporter({ now: () => t, random: () => 0.5 });
  const a = r.part(inp()); assert.equal(a.protocol, PROTOCOL); assert.ok(a.health && a.capabilities);
  r.accept({ runtimeAssessment: { healthRev: r.current.rev, reasonCodes: [] }, polling: { nextSyncSeconds: 20 } });
  t += 20_000; const b = r.part(inp()); assert.equal(b.health, undefined, 'unverändert: kein erneutes Senden'); assert.equal(b.capabilities, undefined); assert.equal(b.health_rev, r.current.rev);
  const c = r.part(inp({ dbOk: false })); assert.ok(c.health, 'Änderung wird sofort gesendet');
  r.accept({}); t += HEALTH_INTERVAL_MS; assert.ok(r.part(inp({ dbOk: false })).health, 'spätestens nach 5 Minuten');
});

test('Takt: Serverempfehlung nur in festen Grenzen, Backoff mit Jitter, Wiederverbindung setzt zurück', () => {
  const r = new HealthReporter({ random: () => 0.5 });
  assert.equal(r.nextDelayMs(20_000), 20_000);
  r.accept({ polling: { nextSyncSeconds: 5 } }); assert.equal(r.nextDelayMs(), 10_000, 'mindestens 10 s');
  r.accept({ polling: { nextSyncSeconds: 99999 } }); assert.equal(r.nextDelayMs(), 300_000, 'höchstens 300 s');
  r.accept({ polling: { nextSyncSeconds: 20 } });
  r.fail(); r.fail(); assert.equal(r.nextDelayMs(), 80_000);
  for (let i = 0; i < 20; i++) r.fail(); assert.ok(r.nextDelayMs() <= 330_000, 'Backoff gedeckelt');
  r.accept({ polling: { nextSyncSeconds: 20 } }); assert.equal(r.failures, 0); assert.equal(r.nextDelayMs(), 20_000);
  const j = new HealthReporter({ random: () => 0 }); j.fail(); assert.equal(j.nextDelayMs(20_000), Math.round(20_000 * 2 * 0.9));
});

test('Serverangaben werden bereinigt und erweitern keine Rechte', () => {
  const r = new HealthReporter();
  r.accept({ server: { protocolVersion: 2, status: 'pwned', maintenance: 'ja', timeUtc: 'x'.repeat(99) }, runtimeAssessment: { eligible: true, ready: 'yes', reasonCodes: ['OK_CODE', 'böse', 5, 'x'.repeat(50)], missingCapabilities: ['a', 3], recommendation: 'r'.repeat(900), healthRev: 'zzz' } });
  const v = r.view();
  assert.equal(v.server.status, 'unknown'); assert.equal(v.server.maintenance, false); assert.equal(v.server.timeUtc.length, 24);
  assert.equal(v.assessment.ready, false); assert.deepEqual(v.assessment.reasonCodes, ['OK_CODE']); assert.equal(v.assessment.recommendation.length, 600);
  assert.equal(r.serverRev, null);
  // Berechtigungen bleiben unberührt: kein Feld der Serverantwort erweitert die lokal gemeldeten Fähigkeiten
  const caps = deriveCapabilities(COMMANDS, { worker: false });
  r.accept({ runtimeAssessment: { eligible: true }, capabilities: ['root.shell'], commands: ['exec'] });
  assert.ok(!r.part(inp({ caps })).capabilities?.includes('root.shell'));
});

test('PushClient sendet V2-Felder, übernimmt die Antwort, puffert bei Serverausfall und verbindet sich wieder', async () => {
  const sent = []; let mode = 'ok';
  const api = async (p, b) => { sent.push(b); if (mode === 'down') throw new Error('net'); return { status: 200, body: { api: 2, grant: { valid_until: new Date(Date.now() + 3600_000).toISOString() }, commands: [], server: { protocolVersion: 2, status: 'operational', maintenance: false }, runtimeAssessment: { eligible: true, ready: true, reasonCodes: ['READY'], healthRev: null }, polling: { nextSyncSeconds: 30 } } }; };
  const db = { get: () => ({ x: 1 }), run: () => {} };
  const sched = { reason: null, snapshot: () => [], setGrant: () => {} }, outbox = { stats: () => ({ pending: 0, failed: 0 }) };
  const c = new PushClient({ api, db, repo: {}, sched, outbox, version: '0.2.7', worker: true, random: () => 0.5 });
  assert.equal((await c.sync()).ok, true);
  const b = sent[0]; assert.equal(b.protocol, 2); assert.ok(b.capabilities.includes('engineering.run')); assert.ok(b.health.components.scheduler); assert.match(b.time_utc, /Z$/); assert.ok(b.commands.includes('engineering.run'), 'Altfeld bleibt');
  assert.equal(c.healthReporter.view().assessment.ready, true); assert.equal(c.healthReporter.nextSyncSeconds, 30);
  mode = 'down'; assert.equal((await c.sync()).ok, false); assert.equal(c.healthReporter.failures, 1); assert.ok(c.healthReporter.nextDelayMs() > 30_000);
  mode = 'ok'; assert.equal((await c.sync()).ok, true); assert.equal(c.healthReporter.failures, 0);
  assert.ok(sent[2].health, 'nach Ausfall wird die Health-Matrix erneut gesendet, solange der Server keine Revision bestätigt hat');
});

test('Lokales Agent-Cockpit zeigt dieselbe Matrix und maskiert Markup', async () => {
  const { healthRows } = await import('../src/ui.mjs');
  const r = new HealthReporter();
  r.part(inp({ dbOk: false }));
  r.accept({ server: { protocolVersion: 2, status: 'operational' }, runtimeAssessment: { ready: false, reasonCodes: ['STORAGE_UNAVAILABLE'], recommendation: '<b>x</b>' } });
  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const html = healthRows({ push: { healthReporter: r } }, (k, v) => `<tr><th>${k}</th><td>${v}</td></tr>`, esc);
  assert.match(html, /storage: nicht verfügbar/); assert.match(html, /STORAGE_UNAVAILABLE/); assert.match(html, /in Betrieb/);
  assert.ok(!html.includes('<b>x</b>'), 'Empfehlung wird maskiert'); assert.match(html, /&lt;b&gt;/);
  assert.equal(healthRows({}, () => 'x', esc), '');
});

test('Adapter-Snapshot: kompakt, ohne Secrets, nur beim Health-Senden', () => {
  let t = 1_000_000; const r = new HealthReporter({ now: () => t, random: () => 0.5 });
  const a = r.part(inp());
  assert.ok(a.adapters && Array.isArray(a.adapters.items) && a.adapters.items.length > 0 && a.adapters.items.length <= 40);
  assert.ok(a.adapters.items.every((i) => /^[a-z0-9._-]{2,64}$/.test(i.id)));
  assert.doesNotMatch(JSON.stringify(a.adapters), /token|secret|password|apikey/i);
  r.accept({ runtimeAssessment: { healthRev: r.current.rev, reasonCodes: [] }, polling: { nextSyncSeconds: 20 } });
  t += 20_000; assert.equal(r.part(inp()).adapters, undefined);
});
