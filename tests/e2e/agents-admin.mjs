// Administration „Zeitpläne und Jobs“ für autonome Agenten (ADR-CONNECT-009, ADR-AGENT-007) gegen den Dev-Server: nur gemeldete Daten, Steuerbefehle, Rechte, CSRF.
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Connection } from '../../agent/src/connect.mjs';
import { Store } from '../../agent/src/store.mjs';
import { createApi } from '../../runner/src/runner.mjs';

let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
const admin = mk('test-aa-admin', 'BlogSite.Admin'), editor = mk('test-aa-editor', 'BlogSite.Editor');
const req = (p, s, o = {}) => fetch(WS + p, { redirect: 'manual', ...o, headers: { cookie: 'blogsite_dev=' + s.sid, ...(o.headers ?? {}) } });
const post = (p, s, body) => req(p, s, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(body).toString() });

const [id, code] = php('connect-tool.php', 'begin').split(' ');
const conn = new Connection({ store: new Store(mkdtempSync(join(tmpdir(), 'aa-'))) });
try {
  await conn.pair({ baseUrl: WS, name: 'aa', code });
  php('connect-tool.php', 'confirm', id);
  const api = createApi({ baseUrl: WS, sign: conn.signer() });
  ok((await fetch(WS + '/admin/agenten', { redirect: 'manual' })).status === 302, 'ohne Anmeldung → Login');
  ok((await req('/admin/agenten', editor)).status === 403, 'Redakteur: 403');
  let r = await req('/admin/agenten', admin); let html = await r.text();
  ok(r.status === 200 && /Nicht synchronisiert/.test(html) && /no-store/.test(r.headers.get('cache-control') ?? ''), 'vor der ersten Meldung: „Nicht synchronisiert“, kein erfundener Lauf (no-store)');
  const body = (state, agents) => ({ agent_version: '1.2.3', scheduler: { state, outbox_pending: 2, outbox_failed: 0 }, agents });
  const ag = (o = {}) => ({ key: 'recherche', config_version: 3, provider: 'mock', paused: false, schedule: 'interval', next_run_utc: '2099-01-01T10:15:00.000Z', last_started_utc: '2026-12-20T09:00:00.000Z', last_success_utc: '2026-12-20T09:00:05.000Z', last_error: null, running: 0, pending_transfers: 1, ...o });
  ok((await api('/api/connect/agent/sync', body('running', [ag()]))).status === 200, 'signierte Synchronisation angenommen');
  html = await (await req('/admin/agenten', admin)).text();
  ok(/Online/.test(html) && /recherche/.test(html) && /1\.2\.3/.test(html) && /2 wartend, 0 fehlgeschlagen/.test(html) && /01\.01\.2099|2099/.test(html), 'zeigt Gemeldetes: Online, Agent, Version, Übertragungen, gemeldeten nächsten Lauf');
  await api('/api/connect/agent/sync', body('running', [ag({ paused: true })]));
  html = await (await req('/admin/agenten', admin)).text();
  ok(/pausiert/.test(html) && !/2099/.test(html), 'pausierter Agent: kein nächster Lauf angezeigt');
  await api('/api/connect/agent/sync', body('grant_expired', [ag()]));
  html = await (await req('/admin/agenten', admin)).text();
  ok(/Freigabe abgelaufen/.test(html) && !/2099/.test(html), 'ohne laufenden Scheduler wird kein nächster Lauf angezeigt');
  await api('/api/connect/agent/sync', body('running', [ag()]));

  const cmd = (b, s = admin) => post('/admin/agenten/befehl', s, b);
  ok((await cmd({ connection: id, agent_key: 'recherche', kind: 'run_now' })).status === 403, 'Befehl ohne CSRF → 403');
  ok((await cmd({ csrf: editor.csrf, connection: id, agent_key: 'recherche', kind: 'run_now' }, editor)).status === 403, 'Befehl als Redakteur → 403');
  ok((await cmd({ csrf: admin.csrf, connection: id, agent_key: 'recherche', kind: 'publish' })).status === 302 && /role="alert"/.test(await (await req('/admin/agenten', admin)).text()), 'unbekannter Befehl (z. B. Veröffentlichen) wird abgelehnt');
  ok((await cmd({ csrf: admin.csrf, connection: '999999999', agent_key: '', kind: 'refresh_status' })).status === 302 && /Verbindung unbekannt/.test(await (await req('/admin/agenten', admin)).text()), 'unbekannte Verbindung wird abgelehnt');
  ok((await cmd({ csrf: admin.csrf, connection: id, agent_key: 'recherche', kind: 'run_now' })).status === 302, 'Befehl „Jetzt ausführen“ hinterlegt');
  html = await (await req('/admin/agenten', admin)).text();
  ok(/Ausstehende Steuerbefehle<\/th><td>1</.test(html) && /ausstehend/.test(html), 'Befehl erscheint als ausstehend (nicht bestätigt)');
  const s = await api('/api/connect/agent/sync', body('running', [ag()]));
  ok(s.body.commands.length === 1 && s.body.commands[0].kind === 'run_now' && s.body.commands[0].agent_key === 'recherche', 'Agent erhält den Befehl über seine ausgehende Verbindung');
  await api('/api/connect/agent/commands/ack', { acks: [{ id: s.body.commands[0].id, code: 'ok' }] });
  html = await (await req('/admin/agenten', admin)).text();
  ok(/Ausstehende Steuerbefehle<\/th><td>0</.test(html) && /bestätigt/.test(html), 'nach der Bestätigung nicht mehr ausstehend');
  ok((await post('/admin/agenten', admin, { csrf: admin.csrf, agent_key: 'x' })).status === 404 || (await post('/admin/agenten', admin, { csrf: admin.csrf })).status >= 400, 'zentrales Anlegen von Agenten gibt es nicht mehr');
  ok([404, 405].includes((await post('/admin/agenten/1/ausloesen', admin, { csrf: admin.csrf })).status), 'zentrales Auslösen gibt es nicht mehr');
  php('connect-tool.php', 'revoke', id);
  html = await (await req('/admin/agenten', admin)).text();
  ok(!/<h3[^>]*>[^<]*<a[^>]*>test-interop[^<]*<\/a> · <span[^>]*>Online/.test(html), 'widerrufene Verbindung wird nicht mehr als online angezeigt');
} finally { php('connect-tool.php', 'remove', id); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
