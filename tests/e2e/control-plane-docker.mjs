// Integrationstest Control Plane mit zwei echten Docker-Containern (ADR-PLATFORM-001..010). Lokal, synthetische Daten, kein Provider-Zugang.
// Voraussetzung: Docker, MariaDB-Dev-Datenbank. Eigener PHP-Server auf Port 8766 (der Dev-Server 8765 und fremde Container bleiben unberührt).
// Da der Agent http nur für localhost zulässt, leitet je Container ein Hilfscontainer im selben Netzwerk 127.0.0.1:8766 an den Host weiter.
import { execFileSync, spawn } from 'node:child_process';
import { readFileSync, rmSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { generateIdentity, identityToRecipient } from '../../runner/node_modules/age-encryption/dist/index.js';
const RECIPIENT = await identityToRecipient(await generateIdentity()); // nur der öffentliche Teil; der private Schlüssel wird verworfen
const ROOT = new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const run = (cmd, args, o = {}) => execFileSync(cmd, args, { encoding: 'utf8', cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'], ...o }).trim();
const php = (...a) => run('powershell', ['-NoProfile', '-File', 'tools/php.ps1', ...a], { env: { ...process.env, APP_URL: `http://127.0.0.1:8766`, MAIL_CAPTURE_FILE: join(tmpdir(), `cp-int-mail-${process.pid}.jsonl`), SECURITY_MAIL_FROM: 'security@brors.net' } });
const tool = (...a) => php('tests/e2e/cp-tool.php', ...a);
const state = (c) => JSON.parse(tool('state', String(c)));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const until = async (f, ms, what) => { const end = Date.now() + ms; for (;;) { let v; try { v = await f(); } catch { v = null; } if (v) return v; if (Date.now() > end) { ok(false, 'Zeitüberschreitung: ' + what); return null; } await sleep(2500); } };
const MAIL = join(tmpdir(), `cp-int-mail-${process.pid}.jsonl`);
const mails = () => (existsSync(MAIL) ? readFileSync(MAIL, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const IMAGE = 'blogsite-agent:cp-test', PORT = 8766, APP_URL = `http://127.0.0.1:${PORT}`, SECRET = 'geheim-wert-nur-lokal-4711';
const created = { containers: [], volumes: [] };
let server = null;

const def = (o = {}) => Buffer.from(JSON.stringify({ name: 'Integration', task: 'Prüfen', instructions: 'Kurz zusammenfassen.', provider: 'mock', review: true, recipients: [RECIPIENT], schedule: { kind: 'manual' }, ...o })).toString('base64');

function startAgent(name, uiPort, env = {}) {
  const args = ['run', '-d', '--name', name, '--read-only', '--tmpfs', '/tmp', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '-v', `${name}-data:/data`,
    '-e', 'AGENT_PROFILE=worker', '-e', 'AGENT_UI_BIND=0.0.0.0', '-e', `AGENT_UI_PORT=${uiPort}`, '-e', `AGENT_PUBLIC_PORT=${uiPort}`, '-e', 'AGENT_DATA_DIR=/data', '-p', `127.0.0.1:${uiPort}:${uiPort}`,
    ...Object.entries(env).flatMap(([k, v]) => ['-e', `${k}=${v}`]), IMAGE];
  run('docker', args); if (!created.volumes.includes(`${name}-data`)) created.volumes.push(`${name}-data`); created.containers.push(name, `${name}-fwd`);
  run('docker', ['run', '-d', '--name', `${name}-fwd`, '--network', `container:${name}`, 'alpine', 'sh', '-c', `apk add --no-cache socat >/dev/null 2>&1 && exec socat TCP-LISTEN:${PORT},bind=127.0.0.1,reuseaddr,fork TCP:host.docker.internal:${PORT}`]);
}
const dropAgent = (name) => { for (const n of [`${name}-fwd`, name]) { try { run('docker', ['rm', '-f', n]); } catch { /* nicht vorhanden */ } } };
/** Oberfläche des Agenten bedienen (Start-Token, Cookie, CSRF). */
async function ui(name, uiPort) {
  const token = await until(() => run('docker', ['logs', name]).match(/\?t=([0-9a-f]+)/)?.[1], 60_000, `Start-Token von ${name}`);
  const base = `http://127.0.0.1:${uiPort}`;
  const r = await fetch(`${base}/?t=${token}`, { redirect: 'manual' }); const cookie = r.headers.get('set-cookie').split(';')[0];
  const get = async (path) => (await fetch(base + path, { headers: { cookie } })).text();
  const post = async (path, fields) => { const csrf = (await get('/?b=uebersicht')).match(/name="csrf" value="([0-9a-f]+)"/)[1]; return fetch(base + path, { method: 'POST', redirect: 'manual', headers: { cookie, 'content-type': 'application/x-www-form-urlencoded', origin: base }, body: new URLSearchParams({ csrf, ...fields }) }); };
  return { get, post };
}
async function pairAgent(name, uiPort, connName) {
  const a = await ui(name, uiPort); const [id, code] = tool('begin', connName).split(' ');
  const r = await a.post('/pair', { url: APP_URL, name: connName, code }); if (r.status !== 303) throw new Error('Kopplung fehlgeschlagen ' + r.status);
  tool('confirm', id); return { ui: a, id: Number(id) };
}

try {
  console.log('Image bauen …'); run('docker', ['build', '-q', '-f', 'agent/Dockerfile', '-t', IMAGE, '.'], { timeout: 600_000 });
  server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `0.0.0.0:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env: { ...process.env, APP_URL, MAIL_CAPTURE_FILE: MAIL, SECURITY_MAIL_FROM: 'security@brors.net' }, stdio: 'ignore' });
  await until(async () => (await fetch(APP_URL + '/healthz').catch(() => null)) !== null, 30_000, 'PHP-Server'); await sleep(1500);
  tool('cleanup');

  // 1. Zwei Runtimes koppeln
  startAgent('cp-int-a', 18787); startAgent('cp-int-b', 18788);
  await sleep(6000);
  const A = await pairAgent('cp-int-a', 18787, 'test-cp-int-a'), B = await pairAgent('cp-int-b', 18788, 'test-cp-int-b');
  ok(A.id > 0 && B.id > 0 && A.id !== B.id, '1. zwei Runtimes gekoppelt und bestätigt');

  // 2. Zwei Workloads mit unterschiedlichen Profilen; Secret fehlt zunächst
  tool('profile', 'tst-int-prof', 'mock', 'mockkey');
  tool('workload', 'tst-int-w1', def({ provider_profile: 'tst-int-prof' })); tool('workload', 'tst-int-w2', def({ name: 'Zweite', schedule: { kind: 'interval', minutes: 30 } }));
  tool('assign', 'tst-int-w1', String(A.id)); tool('assign', 'tst-int-w2', String(A.id));
  const a1 = A.ui; // Empfängerschlüssel sind lokal zu bestätigen (ADR-UX-005)
  await until(() => { const x = state(A.id); return x.runtime?.config_state === 'pending_approval' && x; }, 90_000, 'wartet auf Empfängerfreigabe');
  await a1.post('/central/approve', { kind: 'recipient', value: RECIPIENT });
  let s = await until(() => { const x = state(A.id); return x.runtime?.applied_version === x.desired && x.runtime?.config_state === 'synced' && x.mirror.filter((m) => m.enabled === 1).length === 2 && x; }, 120_000, 'A übernimmt beide Workloads');
  ok(!!s, '2. beide Workloads zentral angelegt und von Runtime A mit bestätigter Version übernommen');
  ok(/mockkey":false/.test(s?.runtime?.capabilities ?? ''), '2. gemeldete Fähigkeit: Secret „mockkey“ fehlt (nur boolesch)');
  tool('command', String(A.id), 'tst-int-w1', 'run_now');
  s = await until(() => { const x = state(A.id); return x.jobs.some((j) => j.local_key === 'tst-int-w1' && j.state === 'failed') && x; }, 90_000, 'Lauf ohne Secret scheitert');
  ok(s?.jobs.find((j) => j.local_key === 'tst-int-w1')?.error_code === 'secret_missing', '2. Lauf ohne lokales Secret endet kontrolliert mit „secret_missing“ (kein Klartext, kein Provider-Aufruf)');

  // 3. Secret lokal hinterlegen (Neustart mit Volume), beide Workloads liefern Ergebnisse
  dropAgent('cp-int-a'); startAgent('cp-int-a', 18787, { BLOGSITE_SECRET_MOCKKEY: SECRET }); await sleep(5000);
  const a2 = await ui('cp-int-a', 18787);
  ok((await a2.get('/?b=agenten')).split('zentral verwaltet').length - 1 === 2, '3. nach Neustart mit Volume: beide Workloads erhalten und als „zentral verwaltet“ gekennzeichnet');
  tool('command', String(A.id), 'tst-int-w1', 'run_now'); tool('command', String(A.id), 'tst-int-w2', 'run_now');
  s = await until(() => { const x = state(A.id); return x.tasks === 2 && x; }, 150_000, 'zwei Ergebnisse');
  ok(s?.tasks === 2 && s.jobs.filter((j) => j.state === 'succeeded').length === 2, '3. beide Workloads liefern je ein Ergebnis zur Prüfung (Chiffrat), keine Dopplung');
  ok(/mockkey":true/.test(s?.runtime?.capabilities ?? ''), '3. Secret-Vorhandensein wird gemeldet');
  ok(tool('leak', SECRET) === '0', '3. der Secret-Wert kommt in keiner Tabelle der Datenbank vor');

  // 3b. Messwerte (ADR-UX-006) und lokales Cockpit (U7)
  s = await until(() => { const x = state(A.id); return x.metrics?.length > 0 && x; }, 90_000, 'Messwerte');
  ok(!!s && s.metrics.every((m) => m.mem_pct === null || (m.mem_pct >= 0 && m.mem_pct <= 100)), '3b. Runtime meldet technische Messwerte (Speicher, Jobs, Laufzeit); keine Inhalte');
  const cockpitHtml = await a2.get('/?b=uebersicht');
  ok(/Agent Cockpit/.test(cockpitHtml) && /tst-int-w1/.test(cockpitHtml) && /zentral verwaltet/.test(cockpitHtml) && /Ressourcen/.test(cockpitHtml), '3b. lokales Agent Cockpit zeigt Kacheln, Ressourcen und Komponenten');

  // 4. Zentrale Zeitplanänderung
  tool('workload', 'tst-int-w2', def({ name: 'Zweite', schedule: { kind: 'daily', time: '06:30', timezone: 'Europe/Berlin' } }));
  s = await until(() => { const x = state(A.id); return x.mirror.find((m) => m.local_key === 'tst-int-w2')?.schedule_kind === 'daily' && x; }, 120_000, 'Zeitplan zentral geändert');
  ok(!!s, '4. zentral geänderter Zeitplan (Intervall → täglich) kommt ohne lokale Eingabe an');

  // 5. Kritischer Wert wartet auf lokale Freigabe
  tool('workload', 'tst-int-w3', def({ name: 'Dritte', sources: ['https://new.example.org/feed'] })); tool('assign', 'tst-int-w3', String(A.id));
  s = await until(() => { const x = state(A.id); return x.runtime?.config_state === 'pending_approval' && x; }, 90_000, 'wartet auf Freigabe');
  ok(!!s && !s.mirror.some((m) => m.local_key === 'tst-int-w3' && m.enabled === 1), '5. neuer Quellen-Host: Runtime meldet „wartet auf Freigabe“, der Workload läuft nicht');
  ok((await a2.get('/?b=verbindungen')).includes('new.example.org'), '5. lokale Oberfläche zeigt die ausstehende Freigabe');
  await a2.post('/central/approve', { kind: 'source', value: 'new.example.org' });
  s = await until(() => { const x = state(A.id); return x.runtime?.config_state === 'synced' && x.mirror.some((m) => m.local_key === 'tst-int-w3' && m.enabled === 1) && x; }, 90_000, 'nach Freigabe angewendet');
  ok(!!s, '5. nach lokaler Freigabe wird die Konfiguration angewendet');

  // 6. Agent-Benutzer: Einladung, Passwort, E-Mail-Code, runtime-gebundene Anmeldung an der lokalen Oberfläche (ADR-IAM-011..014)
  const EMAIL = 'person@agent-int.invalid', PW = 'ein-sehr-langes-passwort-4711';
  const uid = tool('invite', String(A.id), EMAIL, 'operator');
  const jar = {}; // einfacher Cookie-Speicher je Gegenstelle
  const hx = async (url, o = {}) => { const host = new URL(url).host; const r = await fetch(url, { redirect: 'manual', ...o, headers: { ...(o.headers ?? {}), ...(jar[host] ? { cookie: jar[host] } : {}) } }); const c = r.headers.getSetCookie?.() ?? []; if (c.length) jar[host] = c.map((x) => x.split(';')[0]).join('; '); return r; };
  const form = (o) => ({ method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(o).toString() });
  const csrfIn = (h) => h.match(/name="csrf" value="([^"]+)"/)?.[1];
  const inviteMail = mails().find((m) => m.to[0] === EMAIL && /Einladung/.test(m.subject));
  ok(!!inviteMail && !/ein-sehr-langes/.test(inviteMail.body), '6. Einladung per Mail (Fänger), ohne Passwort');
  const link = inviteMail?.body.match(/https?:\/\/\S+\/auth\/agent\/einladung\?t=[A-Za-z0-9_-]+/)?.[0];
  const ip = await (await hx(link)).text();
  const set = await hx(APP_URL + '/auth/agent/einladung', form({ csrf: csrfIn(ip), t: link.split('t=')[1], password: PW, password2: PW }));
  ok(set.status === 200 && /Passwort gespeichert/.test(await set.text()), '6. Benutzer vergibt sein eigenes Passwort');
  const synced = await until(() => { const x = state(A.id); return x.runtime?.applied_version === x.desired && x; }, 60_000, 'Benutzerliste angewendet');
  const base = 'http://127.0.0.1:18787';
  const start = await fetch(base + '/auth/login', { redirect: 'manual' });
  const loginUrl = start.headers.get('location');
  ok(start.status === 303 && loginUrl.startsWith(APP_URL + '/auth/agent?') && !/microsoftonline/.test(loginUrl), '6. lokale Oberfläche leitet an die BlogSite-Anmeldung (kein Entra)');
  const lp = await (await hx(loginUrl)).text();
  const rid = lp.match(/name="rid" value="([0-9a-f]+)"/)?.[1];
  const bad = await (await hx(APP_URL + '/auth/agent', form({ csrf: csrfIn(lp), rid, email: EMAIL, password: 'falsches-passwort-xxx' }))).text();
  ok(/stimmt nicht/.test(bad), '6. falsches Passwort wird abgelehnt');
  const lp2 = await (await hx(loginUrl)).text(); const rid2 = lp2.match(/name="rid" value="([0-9a-f]+)"/)?.[1];
  const cp = await (await hx(APP_URL + '/auth/agent', form({ csrf: csrfIn(lp2), rid: rid2, email: EMAIL, password: PW }))).text();
  ok(/Anmeldung bestätigen/.test(cp), '6. richtiges Passwort führt zur Code-Eingabe');
  const codeMail = mails().filter((m) => m.to[0] === EMAIL && /Sicherheitscode/.test(m.subject)).pop();
  const code = codeMail?.body.match(/Sicherheitscode: (\d{6})/)?.[1];
  const wrong = await hx(APP_URL + '/auth/agent/code', form({ csrf: csrfIn(cp), rid: rid2, code: code === '000000' ? '111111' : '000000' }));
  ok(wrong.status === 200 && /Der Code ist falsch/.test(await wrong.text()), '6. falscher E-Mail-Code wird abgelehnt');
  const good = await hx(APP_URL + '/auth/agent/code', form({ csrf: csrfIn(cp), rid: rid2, code }));
  const goodHtml = await good.text();
  const back = (goodHtml.match(/href="([^"]*\/auth\/callback[^"]*)"/)?.[1] ?? '').replace(/&amp;/g, '&');
  ok(good.status === 200 && back.startsWith('http://localhost:18787/auth/callback?code='), '6. richtiger Code zeigt den Weiter-Link mit Autorisierungscode zur lokalen Oberfläche (kein Formular-Redirect wegen form-action)');
  const cb = await fetch(back.replace('localhost', '127.0.0.1'), { redirect: 'manual' });
  const sid = (cb.headers.get('set-cookie') ?? '').split(';')[0];
  ok(cb.status === 303 && sid.startsWith('sid='), '6. Runtime löst den Code über den Zertifikatskanal ein und erstellt die Sitzung');
  const mine = await (await fetch(base + '/?b=benutzer', { headers: { cookie: sid } })).text();
  ok(/Integration Person/.test(mine) && /Operator/.test(mine), '6. Name und Rolle der Person erscheinen lokal (Operator)');
  const cs = (await (await fetch(base + '/?b=agenten', { headers: { cookie: sid } })).text()).match(/name="csrf" value="([0-9a-f]+)"/)?.[1];
  const denied = await fetch(base + '/agents/save', { method: 'POST', redirect: 'manual', headers: { cookie: sid, 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf: cs, id: 'x1' }) });
  ok(denied.status === 403, '6. Operator darf lokal nicht konfigurieren (403)');
  const reuse = await fetch(back.replace('localhost', '127.0.0.1'), { redirect: 'manual' });
  ok(reuse.status === 403, '6. derselbe Autorisierungscode ist nicht erneut einlösbar');
  ok(run('docker', ['exec', 'cp-int-a', 'sh', '-c', `grep -rlF '${PW}' /data || true`]) === '', '6. Passwort kommt in den Agentendaten nicht vor');
  tool('revoke', uid);
  const revoked = await until(async () => (await fetch(base + '/?b=agenten', { headers: { cookie: sid }, redirect: 'manual' })).status === 401, 60_000, 'Sitzung widerrufen');
  ok(!!revoked, '6. Sitzungswiderruf wirkt mit der nächsten Synchronisation');
  void synced;

  // 7. Übergabe A → B ohne Doppelausführung
  const b1 = B.ui; await b1.post('/central/approve', { kind: 'recipient', value: RECIPIENT }); // B kennt den Empfänger noch nicht
  ok(tool('assign', 'tst-int-w2', String(B.id)) === 'pending', '7. Zuweisung an B startet eine Übergabe (wartet auf Freigabe durch A)');
  s = await until(() => { const x = state(B.id); return x.assign.some((a) => a.k === 'tst-int-w2' && a.state === 'active') && x.mirror.some((m) => m.local_key === 'tst-int-w2' && m.enabled === 1) && x; }, 180_000, 'B wird aktiv und übernimmt');
  const sa = state(A.id);
  ok(!!s && s.mirror.some((m) => m.local_key === 'tst-int-w2' && m.enabled === 1), '7. B hat den Workload aktiv übernommen');
  ok(!sa.mirror.some((m) => m.local_key === 'tst-int-w2' && m.enabled === 1) && !(await a2.get('/?b=agenten')).includes('tst-int-w2'), '7. A hat ihn nach Abschluss abgegeben (nirgends zweimal aktiv)');
  tool('command', String(B.id), 'tst-int-w2', 'run_now');
  s = await until(() => { const x = state(B.id); return x.jobs.some((j) => j.local_key === 'tst-int-w2' && j.state === 'succeeded') && x; }, 120_000, 'B liefert');
  ok(!!s, '7. B führt den Workload aus und liefert ein Ergebnis');
  tool('command', String(A.id), 'tst-int-w2', 'run_now');
  await sleep(30_000);
  ok(state(A.id).jobs.filter((j) => j.local_key === 'tst-int-w2').length === 1, '7. A kann den abgegebenen Workload nicht mehr ausführen (unbekannter Agent, kein zweiter Lauf)');
} catch (e) {
  console.log('FAIL Abbruch: ' + String(e.stack ?? e).slice(0, 600)); failed++;
} finally {
  for (const n of ['cp-int-a', 'cp-int-b']) dropAgent(n);
  for (const v of created.volumes) { try { run('docker', ['volume', 'rm', v]); } catch { /* weg */ } }
  try { tool('cleanup'); php('tests/e2e/cleanup.php'); } catch { /* best effort */ }
  try { rmSync(MAIL, { force: true }); } catch { /* weg */ }
  if (server?.pid) { try { run('taskkill', ['/PID', String(server.pid), '/T', '/F']); } catch { /* weg */ } }
}
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
