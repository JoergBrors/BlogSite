// Interop Node-Agent ↔ PHP-Server (Dev-Server 8765) für autonome Agenten ohne Runner und ohne Cron (ADR-AGENT-003/004, ADR-CONNECT-009):
// Kopplung, Registrierung, lokaler Zeitplan, Ergebnisübertragung, Idempotenz, Steuerbefehle, Zertifikatserneuerung, Widerruf. Synthetische Daten.
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Connection } from '../../agent/src/connect.mjs';
import { Store } from '../../agent/src/store.mjs';
import { createRuntime } from '../../agent/src/runtime.mjs';
import { createApi } from '../../runner/src/runner.mjs';
import { mock } from '../../runner/src/adapters/mock.mjs';

let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', 'tools/php.ps1', ...a], { encoding: 'utf8', cwd: new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1') }).trim();
const BASE = process.env.WS || 'http://127.0.0.1:8765';
const state = (id) => JSON.parse(php('tests/e2e/connect-tool.php', 'state', id));
const until = async (f, ms, what) => { const end = Date.now() + ms; for (;;) { const v = f(); if (v) return v; if (Date.now() > end) { ok(false, 'Zeitüberschreitung: ' + what); return null; } await new Promise((r) => setTimeout(r, 1000)); } };

const [id, code] = php('tests/e2e/connect-tool.php', 'begin').split(' ');
const dir = mkdtempSync(join(tmpdir(), 'interop-'));
const conn = new Connection({ store: new Store(dir) });
let rt;
try {
  await conn.pair({ baseUrl: BASE, name: 'interop', code });
  ok(conn.store.hasIdentity(), 'Pairing erfolgreich');
  await conn.pair({ baseUrl: BASE, name: 'interop2', code }).then(() => ok(false, 'Code zweimal verwendbar'), () => ok(true, 'Code ist einmalig'));
  let c = await conn.check();
  ok(c.ok && c.status === 'pending', 'vor der Bestätigung meldet der Server „pending“');
  const raw = createApi({ baseUrl: BASE, sign: conn.signer() });
  ok((await raw('/api/connect/agent/sync', { scheduler: { state: 'running' }, agents: [] })).status === 401, 'vor der Bestätigung ist die Push-Schnittstelle gesperrt');
  php('tests/e2e/connect-tool.php', 'confirm', id);
  c = await conn.check();
  ok(c.ok && c.status === 'active' && c.scopes.includes('agent.sync') && !c.scopes.includes('agent.tick'), 'aktiv mit Scope agent.sync, ohne agent.tick');
  ok([404, 405].includes((await raw('/api/agent/jobs/tick')).status) && [404, 405].includes((await raw('/api/agent/jobs/claim')).status), 'alte Scheduler-/Abrufwege existieren nicht mehr (404/405)');

  // Lokaler Agent mit Zeitplan „täglich, nächste volle Minute“ (UTC) – kein Runner, kein Cron
  const age = await import('../../runner/node_modules/age-encryption/dist/index.js');
  const recipient = await age.identityToRecipient(await age.generateIdentity());
  const spied = []; // Kopie der übertragenen Ergebnisse für den Duplikat-Test
  const apiFactory = () => { const a = createApi({ baseUrl: BASE, sign: conn.signer() }); return async (p, b) => { const r = await a(p, b); if (p.endsWith('/results') && r.status < 300) spied.push(b); return r; }; };
  rt = createRuntime({ dir, conn, profile: 'worker', worker: true, version: 'e2e', adapters: { mock }, apiFactory, syncMs: 2000, tickMs: 500, log: () => {} });
  const nextMin = new Date(Math.ceil((Date.now() + 5000) / 60000) * 60000);
  const hhmm = nextMin.toISOString().slice(11, 16);
  rt.repo.save('e2e-agent', { name: 'E2E', task: 'Test', instructions: 'Synthetischer Test', provider: 'mock', review: true, recipients: [recipient], schedule: { kind: 'daily', time: hhmm, timezone: 'UTC' }, catchupMinutes: 5 });
  rt.start();
  const s1 = await until(() => { const s = state(id); return s.agents.length === 1 && s.runtime ? s : null; }, 20000, 'Registrierung');
  ok(!!s1 && s1.agents[0].local_key === 'e2e-agent' && s1.agents[0].schedule_kind === 'daily' && s1.runtime.has_grant, 'Agent registriert sich; Server zeigt gemeldeten Zeitplan und erteilt eine Ausführungsfreigabe');
  ok(!!s1?.agents[0].next_run_at, 'gemeldeter nächster Lauf vorhanden (' + (s1?.agents[0].next_run_at ?? '–') + ')');

  // Steuerbefehl „jetzt ausführen“ erreicht den lokalen Agenten
  const cmd = php('tests/e2e/connect-tool.php', 'command', id, 'e2e-agent', 'run_now');
  ok(/^[0-9a-f]{26}$/.test(cmd), 'Steuerbefehl in BlogSite hinterlegt');
  const s2 = await until(() => { const s = state(id); return s.jobs.some((j) => j.trigger_kind === 'manual' && j.state === 'succeeded') && s.commands[0]?.status === 'acknowledged' ? s : null; }, 30000, 'manueller Lauf');
  ok(!!s2 && s2.commands[0].result_code === 'ok' && s2.tasks >= 1, 'Befehl wurde ausgeführt, bestätigt; Ergebnis angekommen, Prüfaufgabe angelegt');
  ok(s2?.jobs.every((j) => j.age !== false), 'Ergebnisse liegen als age-Chiffrat vor');

  // Geplanter Lauf (lokaler Scheduler, ohne Server-Tick)
  const s3 = await until(() => { const s = state(id); return s.jobs.some((j) => j.trigger_kind === 'schedule' && j.state === 'succeeded') ? s : null; }, 150000, 'geplanter Lauf zur vollen Minute');
  ok(!!s3, 'Geplanter Lauf wurde lokal erzeugt, ausgeführt und ohne GitHub-Runner/STRATO-Cron übertragen');

  // Idempotenz: erneute Übertragung desselben Laufs erzeugt keine zweite Prüfaufgabe
  const before = state(id);
  const dup = spied.length ? await raw('/api/connect/agent/results', spied[0]) : { status: 0, body: {} };
  const after = state(id);
  ok(dup.status === 200 && dup.body.duplicate === true && after.tasks === before.tasks, 'Doppelte Übertragung: gleiche Bestätigung, keine doppelte Prüfaufgabe');
  if (spied.length) {
    const enc = new age.Encrypter(); enc.addRecipient(recipient); const other = Buffer.from(await enc.encrypt(new TextEncoder().encode('anderer Inhalt')));
    const bad = { ...spied[0], ciphertext_b64: other.toString('base64'), cipher_sha256: (await import('node:crypto')).createHash('sha256').update(other).digest('hex') };
    const r = await raw('/api/connect/agent/results', bad);
    ok(r.status === 409 && r.body.error === 'conflict', 'gleicher Lauf mit anderem Inhalt: Konflikt, Original bleibt (HTTP ' + r.status + ')');
  }
  ok(after.newArticles === 0, 'es wurde nichts veröffentlicht oder als Artikel angelegt');
  ok(rt.outbox.stats().pending === 0 || (await until(() => rt.outbox.stats().pending === 0, 10000, 'Outbox leer')), 'Outbox leer: alle Ergebnisse bestätigt übertragen');

  // Zertifikatserneuerung, danach Widerruf
  const oldFp = conn.info().fingerprint;
  await conn.renew();
  ok(conn.info().fingerprint !== oldFp && (await conn.check()).ok, 'Zertifikatserneuerung ohne Unterbrechung');
  php('tests/e2e/connect-tool.php', 'revoke', id);
  const blocked = await until(() => rt.push.blocked, 15000, 'Widerruf erkannt');
  ok(!!blocked, 'Widerruf wirkt: Synchronisation und Übertragung werden abgelehnt, der Agent hält an');
  const frozen = rt.db.all('SELECT * FROM runs').length; await new Promise((r) => setTimeout(r, 3000));
  ok(rt.db.all('SELECT * FROM runs').length === frozen, 'nach Widerruf entstehen keine neuen Läufe');
  const d = await conn.check();
  ok(!d.ok && /Abgelehnt/.test(d.error), 'Agent zeigt eine verständliche Meldung');
} finally {
  try { await rt?.stop(3000); } catch { /* bereits beendet */ }
  php('tests/e2e/connect-tool.php', 'remove', id);
}
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
