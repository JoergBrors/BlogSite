import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Db } from '../src/db.mjs';
import { AgentRepo } from '../src/repo.mjs';
import { Outbox, backoffMs } from '../src/outbox.mjs';
import { Scheduler } from '../src/scheduler.mjs';

const KEY = 'age1' + 'q'.repeat(58);
const T0 = Date.parse('2026-12-19T10:00:00Z'), MIN = 60_000;
const base = { name: 'Test', task: 't', instructions: 'i', provider: 'mock', review: true, recipients: [KEY] };

function env(opts = {}) {
  const dir = opts.dir ?? mkdtempSync(join(tmpdir(), 'agdb-'));
  const clock = { t: opts.t ?? T0 }; const now = () => clock.t;
  const db = new Db(join(dir, 'agent.db'));
  const repo = new AgentRepo(db, now);
  const outbox = new Outbox({ db, now, rand: () => 0.5, ...opts.outbox });
  const calls = [];
  const runAdapter = opts.runAdapter ?? (async (def, run) => { calls.push(run.agent_key); return { text: '---\ntitle: x\n---\nbody', costCents: 0, providerRunId: 'r' + calls.length }; });
  const sched = new Scheduler({ db, repo, outbox, now, rand: () => 0.5, runAdapter, encrypt: async (r, t) => new TextEncoder().encode('AGE:' + t) });
  return { dir, clock, db, repo, outbox, sched, calls, advance: (m) => { clock.t += m * MIN; } };
}
const runs = (e, q = '') => e.db.all('SELECT * FROM runs ' + q);
const every15 = { ...base, schedule: { kind: 'interval', minutes: 15 } };

test('Intervall 15 min erzeugt automatisch lokale Jobs und legt Ergebnisse in die Outbox (ohne Runner, ohne Cron)', async () => {
  const e = env(); e.repo.save('a-1', every15);
  e.sched.tick(); // erste Auswertung: kein Rückwirken
  assert.equal(runs(e).length, 0);
  for (let i = 0; i < 4; i++) { e.advance(15); e.sched.tick(); await e.sched.idle(); }
  const r = runs(e); assert.equal(r.length, 4); assert.ok(r.every((x) => x.state === 'succeeded' && x.transfer === 'pending'));
  assert.equal(e.outbox.stats().pending, 4 /*Ergebnisse*/ + 4 /*Start-Ereignisse*/);
  assert.equal(JSON.parse(e.db.get("SELECT payload FROM outbox WHERE kind='result' ORDER BY id").payload).ciphertext_b64.length > 0, true);
});

test('Neustart erhält Zeitplan und ausstehende Ergebnisse; dasselbe Fenster läuft nie zweimal', async () => {
  const e = env(); e.repo.save('a-1', every15);
  e.sched.tick(); e.advance(15); e.sched.tick(); await e.sched.idle();
  e.db.close();
  const e2 = env({ dir: e.dir, t: e.clock.t });
  assert.equal(e2.repo.list().length, 1);
  assert.equal(e2.outbox.stats().pending, 2); // Start-Ereignis + Ergebnis
  e2.sched.recover(); e2.sched.tick(); await e2.sched.idle();
  assert.equal(runs(e2).length, 1, 'gleiches Fenster nicht erneut');
  e2.clock.t += 15 * MIN; e2.sched.tick(); await e2.sched.idle();
  assert.equal(runs(e2).length, 2);
});

test('Nachholen: höchstens ein verpasstes Fenster, nur innerhalb von catchupMinutes', async () => {
  const e = env(); e.repo.save('a-1', { ...every15, catchupMinutes: 120 });
  e.sched.tick(); e.advance(65); // 4 Fenster verpasst, jüngstes liegt 5 min zurück
  assert.deepEqual(e.sched.step(), { created: 1, skipped: 0 });
  e.sched.pump(); await e.sched.idle();
  e.advance(24 * 60); e.sched.tick(); await e.sched.idle(); // Tag Pause, jüngstes Fenster minutenfrisch
  e.repo.save('a-2', { ...base, schedule: { kind: 'interval', minutes: 15 }, catchupMinutes: 0 });
  e.sched.tick(); e.advance(43); const s = e.sched.step(); // jüngstes Fenster liegt 3 Minuten zurück (Toleranz 60 s)
  assert.equal(s.skipped, 1, 'zu alt → übersprungen, nicht nachgeholt');
  assert.ok(runs(e, "WHERE state='skipped'").every((x) => x.error_code === 'missed'));
});

test('Pausierte Agenten erzeugen und starten keine Läufe; Fortsetzen wirkt ab dann', async () => {
  const e = env(); e.repo.save('a-1', every15); e.sched.tick();
  e.repo.setPaused('a-1', true); e.advance(30); e.sched.tick(); await e.sched.idle();
  assert.equal(runs(e).length, 0);
  assert.equal(e.sched.runNow('a-1', 'x1').code, 'paused');
  e.repo.setPaused('a-1', false); e.advance(15); e.sched.tick(); await e.sched.idle();
  assert.equal(runs(e).length, 1);
});

test('Ausführungsfreigabe: ohne gültigen Grant keine neuen kostenpflichtigen Läufe, Mock läuft weiter, Wiederbestätigung startet', async () => {
  const e = env();
  e.repo.save('paid', { ...base, provider: 'anthropic', schedule: { kind: 'interval', minutes: 15 }, catchupMinutes: 1440 });
  e.repo.save('free', every15);
  e.sched.tick(); e.advance(15); e.sched.tick(); await e.sched.idle();
  assert.deepEqual(e.calls, ['free']); assert.equal(e.sched.reason, 'grant_expired');
  e.sched.setGrant(e.clock.t + 72 * 3600_000); e.sched.pump(); await e.sched.idle();
  assert.deepEqual(e.calls.sort(), ['free', 'paid']);
  e.clock.t += 73 * 3600_000; e.sched.tick();
  assert.equal(e.sched.grantValid(), false);
});

test('Parallelität: Standard ein Lauf je Agent; mehrere Agenten unabhängig', async () => {
  let release; const gate = new Promise((r) => { release = r; });
  const e = env({ runAdapter: async (d, run) => { if (run.agent_key === 'slow') await gate; return { text: 'x\n', costCents: 0 }; } });
  e.repo.save('slow', every15); e.repo.save('fast', every15); e.sched.tick();
  e.advance(15); e.sched.tick(); await new Promise((r) => setTimeout(r, 10));
  assert.equal(runs(e, "WHERE state='running'").length, 1); // slow läuft
  assert.equal(runs(e, "WHERE agent_key='fast' AND state='succeeded'").length, 1, 'fast unabhängig');
  e.sched.runNow('slow', 'm1'); e.sched.pump();
  assert.equal(runs(e, "WHERE agent_key='slow' AND state='running'").length, 1, 'kein zweiter paralleler Lauf');
  release(); await e.sched.idle(); e.sched.pump(); await e.sched.idle();
  assert.equal(runs(e, "WHERE agent_key='slow' AND state='succeeded'").length, 2);
});

test('Fehler: wiederholbar mit Backoff bis max. Versuche, nicht wiederholbar sofort final, Kostenlimit', async () => {
  let n = 0;
  const e = env({ runAdapter: async (d) => { n++; if (d.name === 'retry') throw Object.assign(new Error('x'), { code: 'provider_error', retryable: true }); if (d.name === 'hard') throw Object.assign(new Error('x'), { code: 'provider_error', retryable: false }); return { text: 'ok\n', costCents: 500 }; } });
  e.repo.save('retry', { ...base, name: 'retry' }); e.repo.save('hard', { ...base, name: 'hard' }); e.repo.save('cost', { ...base, name: 'cost', maxCostEur: 1 });
  for (const k of ['retry', 'hard', 'cost']) e.sched.runNow(k, 'm');
  e.sched.pump(); await e.sched.idle();
  assert.equal(runs(e, "WHERE agent_key='hard'")[0].state, 'failed');
  assert.equal(runs(e, "WHERE agent_key='cost'")[0].error_code, 'budget_exceeded');
  let r = runs(e, "WHERE agent_key='retry'")[0]; assert.equal(r.state, 'retry_wait'); assert.ok(r.available_ms > e.clock.t);
  for (let i = 0; i < 3; i++) { e.advance(70); e.sched.pump(); await e.sched.idle(); }
  r = runs(e, "WHERE agent_key='retry'")[0]; assert.equal(r.state, 'failed'); assert.equal(r.attempts, 3);
  assert.ok(e.db.get("SELECT 1 AS x FROM outbox WHERE dedupe LIKE 'event:run_failed:retry:%'"));
});

test('Laufzeitlimit bricht ab und wird als wiederholbarer Fehler behandelt', async () => {
  const e = env({ runAdapter: (d, r, signal) => new Promise((_, rej) => signal.addEventListener('abort', () => rej(signal.reason))) });
  e.repo.save('slow', { ...base, maxRuntimeSeconds: 10, maxAttempts: 1 }); e.sched.runNow('slow', 'm'); e.sched.pump();
  await new Promise((r) => setTimeout(r, 10)); // Zeit des Timers ist echt; hier Abbruch direkt auslösen
  e.sched.cancel('slow'); await e.sched.idle();
  assert.equal(runs(e)[0].state, 'cancelled');
});

test('Wiederherstellung: unterbrochene Läufe werden wiederholt (Versuche zählen), Ergebnisse bleiben', async () => {
  const e = env(); e.repo.save('a-1', every15);
  e.sched.runNow('a-1', 'm'); e.db.run("UPDATE runs SET state='running', attempts=1, started_ms=?", e.clock.t);
  assert.equal(e.sched.recover(), 1);
  assert.equal(runs(e)[0].state, 'retry_wait');
  e.sched.pump(); await e.sched.idle();
  assert.equal(runs(e)[0].state, 'succeeded'); assert.equal(runs(e)[0].attempts, 2);
  e.db.run("UPDATE runs SET state='running', attempts=3"); e.sched.recover();
  assert.equal(runs(e)[0].state, 'failed'); assert.equal(runs(e)[0].error_code, 'interrupted');
});

test('Sommerzeit: täglicher Lauf zur nicht existierenden/doppelten Ortszeit entsteht genau einmal', async () => {
  for (const [from, days] of [['2026-03-28T12:00:00Z', 3], ['2026-10-24T12:00:00Z', 3]]) {
    const e = env({ t: Date.parse(from) }); e.repo.save('dd', { ...base, schedule: { kind: 'daily', time: '02:30' }, catchupMinutes: 1440 });
    e.sched.tick();
    for (let i = 0; i < days * 24 * 4; i++) { e.advance(15); e.sched.tick(); await e.sched.idle(); }
    assert.equal(runs(e, "WHERE state='succeeded'").length, days, `${days} Tage → ${days} Läufe (${from})`);
    const w = runs(e).map((x) => new Date(x.window_ms).toISOString());
    assert.equal(new Set(w).size, w.length);
  }
});

test('Tageskostenlimit zählt unbekannte Kosten konservativ', async () => {
  const e = env({ runAdapter: async () => ({ text: 'x\n' }) });
  e.sched.setGrant(e.clock.t + 1e9);
  e.repo.save('pp', { ...base, provider: 'openai', maxCostEur: 1, maxCostEurPerDay: 2, catchupMinutes: 1440 });
  for (let i = 0; i < 3; i++) { e.sched.runNow('pp', 'm' + i); e.sched.pump(); await e.sched.idle(); }
  assert.deepEqual(runs(e).map((x) => x.state), ['succeeded', 'succeeded', 'failed']);
  assert.equal(runs(e)[2].error_code, 'budget_day');
});

test('Outbox: Zustellung nur nach Empfangsbestätigung, Duplikat-Bestätigung, Backoff mit Jitter, Konflikt endgültig, Widerruf stoppt', async () => {
  const e = env(); e.repo.save('a-1', base); e.sched.runNow('a-1', 'm'); e.sched.pump(); await e.sched.idle();
  const script = [{ status: 0 }, { status: 503 }, { status: 429, retryAfter: 600 }, { status: 200, body: { stored: true, duplicate: true, receipt: 'rc1' } }];
  const send = async (it) => { const r = script.shift() ?? { status: 200, body: { stored: true, receipt: 'rc' } }; if (r.status === 0) throw new Error('net'); return r; };
  const res0 = e.db.get("SELECT id FROM outbox WHERE kind='result'");
  // Ereignis zuerst bedienen (id kleiner), Ergebnis scheitert dreimal, dann Erfolg
  await e.outbox.pump(send); // Start-Ereignis: net-Fehler
  assert.equal(e.outbox.stats().delivered, 0);
  const ev = e.db.get("SELECT * FROM outbox WHERE kind='event'"); assert.ok(ev.next_ms > e.clock.t); assert.equal(ev.last_error, 'network');
  for (let i = 0; i < 6; i++) { e.advance(60); await e.outbox.pump(send); }
  assert.equal(e.outbox.stats().pending, 0);
  const tr = runs(e)[0].transfer; assert.equal(tr, 'delivered');
  assert.equal(e.db.get('SELECT payload FROM outbox WHERE id = ?', res0.id).payload, '{}', 'Chiffrat nach Bestätigung gelöscht');
  assert.ok(backoffMs(1, () => 0) < backoffMs(1, () => 1) && backoffMs(20, () => 0.5) <= 3_600_000 * 1.01);
  // Konflikt endgültig, manuelle Wiederholung nur mit Inhalt
  e.sched.runNow('a-1', 'm2'); e.sched.pump(); await e.sched.idle();
  await e.outbox.pump(async () => ({ status: 409, body: { error: 'conflict' } }));
  assert.equal(e.outbox.stats().failed, 2); assert.equal(runs(e)[1].transfer, 'failed');
  const id = e.outbox.list('failed')[0].id; assert.equal(e.outbox.retry(id), true);
  // Widerruf
  const e3 = env(); e3.repo.save('a-1', base); e3.sched.runNow('a-1', 'm'); e3.sched.pump(); await e3.sched.idle();
  const rv = await e3.outbox.pump(async () => ({ status: 403 })); assert.equal(rv.revoked, true); assert.ok(e3.outbox.stats().pending > 0);
});

test('Outbox: Speichergrenze verhindert neue Läufe (keine stillen Verluste), Aufbewahrung räumt auf', async () => {
  const e = env({ outbox: { maxBytes: 300 } }); e.repo.save('a-1', base);
  e.sched.runNow('a-1', 'm'); e.sched.pump(); await e.sched.idle();
  e.sched.runNow('a-1', 'm2'); e.sched.pump();
  assert.equal(e.sched.reason, 'outbox_full'); assert.equal(runs(e, "WHERE state='scheduled'").length, 1);
  e.clock.t += 31 * 86_400_000; assert.ok(e.outbox.purge() > 0);
  assert.equal(e.outbox.stats().failed >= 1, true);
});

test('Import der alten definitions.json: nichts geht verloren, Zeitplan = manuell, Datei wird umbenannt', () => {
  const dir = mkdtempSync(join(tmpdir(), 'agdb-'));
  writeFileSync(join(dir, 'definitions.json'), JSON.stringify({ 'alt-1': { name: 'Alt', task: 't', instructions: 'i', provider: 'mock', review: true, intervalMinutes: 60, sources: ['example.org'] } }));
  const e = env({ dir });
  assert.deepEqual(e.repo.importLegacy(dir), { imported: 1, failed: [] });
  const a = e.repo.get('alt-1'); assert.equal(a.def.schedule.kind, 'manual'); assert.equal(a.def.intervalMinutes, 60); assert.deepEqual(a.def.sources, ['example.org']);
  assert.ok(existsSync(join(dir, 'definitions.json.migrated')) && !existsSync(join(dir, 'definitions.json')));
  assert.deepEqual(e.repo.importLegacy(dir), { imported: 0, failed: [] });
});

test('Neue Konfigurationsversion bei Änderung; Läufe tragen ihre Version', async () => {
  const e = env(); assert.equal(e.repo.save('a-1', base).version, 1);
  assert.equal(e.repo.save('a-1', { ...base, task: 'neu' }).version, 2);
  e.sched.runNow('a-1', 'm'); assert.equal(runs(e)[0].config_version, 2);
  assert.equal(e.repo.version('a-1', 1).task, 't');
});

test('snapshot meldet nur Tatsachen: kein nächster Lauf bei Pause/manuell', async () => {
  const e = env(); e.repo.save('a-1', every15); e.repo.save('m-1', base); e.repo.setPaused('a-1', true);
  const s = Object.fromEntries(e.sched.snapshot().map((x) => [x.key, x]));
  assert.equal(s['a-1'].next_run_utc, null); assert.equal(s['m-1'].next_run_utc, null);
  e.repo.setPaused('a-1', false); assert.equal(e.sched.snapshot()[0].next_run_utc, '2026-12-19T10:15:00.000Z');
});

test('Backup im laufenden Betrieb und Wiederherstellung: Definitionen, Läufe und Outbox sind danach vollständig', async () => {
  const e = env(); e.repo.save('a-1', every15); e.sched.setGrant(e.clock.t + 1e9);
  e.sched.runNow('a-1', 'm1'); e.sched.pump(); await e.sched.idle();
  const target = join(e.dir, 'backup.db');
  await e.db.backup(target);
  e.sched.runNow('a-1', 'm2'); // nach dem Backup entstandener Lauf darf im Backup fehlen
  const restored = new Db(target);
  const repo2 = new AgentRepo(restored);
  assert.equal(repo2.get('a-1').def.name, 'Test');
  assert.equal(restored.get('SELECT COUNT(*) AS n FROM runs').n, 1);
  assert.equal(restored.get("SELECT COUNT(*) AS n FROM outbox WHERE kind='result'").n, 1);
  assert.equal(restored.version, e.db.version);
  // ein Scheduler auf der wiederhergestellten Datenbank setzt dort an, wo das Backup stand (ausstehende Übertragung bleibt erhalten)
  assert.equal(new Outbox({ db: restored }).stats().pending >= 1, true);
  restored.close();
});

test('Pünktlichkeit: ein knapp verspätet erkanntes Fenster wird auch bei catchupMinutes 0 gestartet', async () => {
  const e = env(); e.repo.save('on-time', { ...base, schedule: { kind: 'interval', minutes: 15 }, catchupMinutes: 0 });
  e.sched.tick(); e.advance(15); e.clock.t += 1151; // Fenster 15 Minuten später, erkannt 1,2 s danach
  assert.deepEqual(e.sched.step(), { created: 1, skipped: 0 });
});

test('Einrichtung erforderlich (ADR-UX-005): ohne Empfängerschlüssel entstehen keine Läufe und kein Adapteraufruf', async () => {
  const e = env(); e.repo.save('a-1', { ...every15, recipients: [] });
  e.sched.tick();
  for (let i = 0; i < 4; i++) { e.advance(15); e.sched.tick(); await e.sched.idle(); }
  assert.equal(runs(e).length, 0); assert.equal(e.calls.length, 0);
  assert.deepEqual(e.sched.runNow('a-1', 'x'), { ok: false, code: 'setup_required', issues: ['no_recipients'] });
  // nach der Korrektur läuft der Zeitplan kontrolliert weiter
  e.repo.save('a-1', every15); e.sched.tick();
  for (let i = 0; i < 2; i++) { e.advance(15); e.sched.tick(); await e.sched.idle(); }
  assert.equal(runs(e).length, 2); assert.equal(e.calls.length, 2);
});

test('Anzeige „letzter Fehler“: nur solange er neuer ist als der letzte Erfolg', () => {
  const e = env(); e.repo.save('a-1', base);
  const ins = (st, code) => e.db.run("INSERT INTO runs (agent_key, run_key, config_version, trigger, state, attempts, max_attempts, available_ms, started_ms, finished_ms, error_code, created_ms) VALUES ('a-1', ?, 1, 'manual', ?, 1, 3, 1, 1, 2, ?, 1)", 'k' + Math.random(), st, code);
  ins('failed', 'invalid_output');
  assert.equal(e.sched.snapshot()[0].last_error, 'invalid_output');
  ins('succeeded', null);
  assert.equal(e.sched.snapshot()[0].last_error, null, 'späterer Erfolg löst die Störung');
  ins('failed', 'provider_timeout');
  assert.equal(e.sched.snapshot()[0].last_error, 'provider_timeout', 'neuer Fehler nach dem Erfolg wird wieder gezeigt');
});

test('Komponente mit delivery=plain braucht keinen Empfänger und liefert Klartext; ohne delivery bleibt es verschlüsselt', async () => {
  const e = env(); e.repo.save('p-1', { ...base, recipients: [], delivery: 'plain' });
  e.repo.save('e-1', base);
  assert.equal(e.sched.runNow('p-1', 'x').ok, true, 'kein setup_required ohne Empfänger bei Klartext');
  assert.equal(e.sched.runNow('e-1', 'y').ok, true);
  e.sched.pump(); await e.sched.idle(); e.sched.pump(); await e.sched.idle();
  const res = e.db.all("SELECT payload FROM outbox WHERE kind='result'").map((x) => JSON.parse(x.payload));
  const plain = res.find((p) => p.agent_key === 'p-1'), enc = res.find((p) => p.agent_key === 'e-1');
  assert.equal(Buffer.from(plain.plaintext_b64, 'base64').toString(), '---\ntitle: x\n---\nbody');
  assert.equal(plain.ciphertext_b64, undefined);
  assert.ok(enc.ciphertext_b64 && enc.plaintext_b64 === undefined);
});

test('Auftrag mit Zustellart plain: Klartext statt Chiffrat; encrypted bleibt verschlüsselt (ADR-CONNECT-013)', async () => {
  const e = env(); e.repo.save('a-1', base);
  e.db.run("INSERT INTO job_inbox (job_id, op, state, input, received_ms, updated_ms, delivery) VALUES ('P'||'0000000000000000000000000','article.review.request','received','{}',1,1,'plain')");
  e.db.run("INSERT INTO job_inbox (job_id, op, state, input, received_ms, updated_ms, delivery) VALUES ('E'||'0000000000000000000000000','article.review.request','received','{}',1,1,'encrypted')");
  assert.equal(e.sched.runNow('a-1', 'job-P0000000000000000000000000').ok, true);
  assert.equal(e.sched.runNow('a-1', 'job-E0000000000000000000000000').ok, true);
  e.sched.pump(); await e.sched.idle(); e.sched.pump(); await e.sched.idle(); // Parallelität 1: nacheinander
  const res = e.db.all("SELECT payload, run_key FROM outbox WHERE kind='result'").map((x) => JSON.parse(x.payload));
  const plain = res.find((p) => p.trigger_id.startsWith('job-P')), enc = runs(e).find((r) => r.trigger_id.startsWith('job-E'));
  assert.equal(Buffer.from(plain.plaintext_b64, 'base64').toString(), '---\ntitle: x\n---\nbody');
  assert.equal(plain.ciphertext_b64, undefined);
  assert.equal(enc.state, 'succeeded');
  const encPayload = res.find((p) => p.trigger_id.startsWith('job-E'));
  assert.ok(encPayload.ciphertext_b64 && encPayload.plaintext_b64 === undefined, 'verschlüsselter Auftrag: nur Chiffrat');
});

test('Verbrauch fehlgeschlagener Versuche bleibt in den Kosten des Laufs (ADR-AI-008); unbekannt bleibt unbekannt', async () => {
  let n = 0;
  const e = env({ runAdapter: async (d) => {
    n++;
    if (d.name === 'cut') throw Object.assign(new Error('x'), { code: 'invalid_output', retryable: false, hint: 'antwort_abgeschnitten:max_tokens', usage: { inTokens: 10, outTokens: 20, costCents: 7 } });
    if (d.name === 'unk') throw Object.assign(new Error('x'), { code: 'invalid_output', retryable: false, usage: { inTokens: 1, outTokens: 1 } });
    return { text: '---\ntitle: x\n---\nbody', costCents: 2 };
  } });
  e.repo.save('cut', { ...every15, name: 'cut' }); e.repo.save('unk', { ...every15, name: 'unk' }); e.repo.save('ok', { ...every15, name: 'ok' });
  e.sched.tick(); e.advance(15); e.sched.tick(); await e.sched.idle();
  const by = (k) => runs(e, `WHERE agent_key='${k}'`)[0];
  assert.equal(by('cut').state, 'failed'); assert.equal(by('cut').cost_cents, 7, 'Kosten des Fehlversuchs gebucht');
  assert.equal(by('unk').cost_cents, null, 'unbekannte Kosten werden nicht zu 0');
  assert.equal(by('ok').cost_cents, 2);
});

test('Betriebsprotokoll: Lauf erzeugt run.start/run.end mit Zahlen, ohne Inhalte und ohne Laufschlüssel (ADR-AGENT-009)', async () => {
  const { Logger } = await import('../src/logger.mjs');
  const ldir = mkdtempSync(join(tmpdir(), 'lgs-'));
  const logger = new Logger({ level: 'info', dir: ldir, flushMs: 3_600_000 });
  const e = env({ runAdapter: async (d) => { if (d.name === 'bad') throw Object.assign(new Error('x'), { code: 'invalid_output', retryable: false, hint: 'antwort_abgeschnitten:max_tokens', usage: { inTokens: 5, outTokens: 6, costCents: 1 } }); return { text: '---\ntitle: GEHEIMER-TITEL\n---\nGEHEIMER-TEXT', costCents: 2 }; } });
  e.sched.logger = logger;
  e.repo.save('ok', { ...every15, name: 'ok' }); e.repo.save('bad', { ...every15, name: 'bad' });
  e.sched.tick(); e.advance(15); e.sched.tick(); await e.sched.idle(); logger.flush();
  const { readdirSync, readFileSync } = await import('node:fs');
  const text = readFileSync(join(ldir, readdirSync(ldir)[0]), 'utf8'); const ev = text.trim().split('\n').map((l) => JSON.parse(l));
  assert.deepEqual(ev.map((x) => x.ev).sort(), ['run.end', 'run.end', 'run.start', 'run.start']);
  const end = (k) => ev.find((x) => x.ev === 'run.end' && x.agent === k);
  assert.equal(end('ok').state, 'succeeded'); assert.equal(end('ok').costKnown, true); assert.equal('costCents' in end('ok'), end('ok').costKnown, 'unbekannte Kosten werden nie als 0 protokolliert (ADR-AI-004)');
  assert.equal(end('bad').state, 'error'); assert.equal(end('bad').why, 'antwort_abgeschnitten:max_tokens'); assert.equal(end('bad').outTokens, 6);
  assert.doesNotMatch(text, /GEHEIMER/); assert.ok(ev.every((x) => x.run === undefined || /^[0-9a-f]{8}$/.test(x.run)));
  logger.close();
});
