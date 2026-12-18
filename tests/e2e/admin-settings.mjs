// Einstellungen im Admin-Bereich gegen den Dev-Server (8765), synthetische Sitzungen. Schreibt nie in config/.env (nur ungültige/abgelehnte Eingaben).
import { execFileSync } from 'node:child_process';
import { readFileSync, existsSync } from 'node:fs';
const envNow = () => (existsSync('../../config/.env') ? readFileSync('../../config/.env', 'utf8') : '<keine .env>');
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
const admin = mk('test-as-admin', 'BlogSite.Admin'), editor = mk('test-as-editor', 'BlogSite.Editor');
const req = (p, s, o = {}) => fetch(WS + p, { redirect: 'manual', ...o, headers: { cookie: 'blogsite_dev=' + s.sid, ...(o.headers ?? {}) } });
const post = (s, body) => req('/admin/einstellungen', s, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(body).toString() });
const envBefore = envNow();
ok((await fetch(WS + '/admin/einstellungen', { redirect: 'manual' })).status === 302, 'ohne Anmeldung → Login');
ok((await req('/admin/einstellungen', editor)).status === 403, 'Redakteur: 403');
const g = await req('/admin/einstellungen', admin); const html = await g.text();
ok(g.status === 200 && /<h1>Einstellungen<\/h1>/.test(html) && /no-store/.test(g.headers.get('cache-control') ?? ''), 'Admin sieht die Einstellungen (no-store)');
ok(/Datenbank/.test(html) && /Aufbewahrung/.test(html) && /name="DB_PASS" type="password"/.test(html) && /name="SMTP_PASS" type="password"/.test(html), 'Gruppen vorhanden, Passwortfeld ist ein Passwortfeld');
const pass = (envBefore.match(/^DB_PASS=(.+)$/m) ?? [])[1];
ok(!pass || !html.includes(pass), 'Datenbankpasswort wird nie ausgegeben');
ok((await post(admin, { DB_PORT: '1' })).status === 403, 'POST ohne CSRF → 403');
const r = await post(admin, { csrf: admin.csrf, APP_URL: 'http://evil.example.org', DB_NAME: 'x;drop' });
ok(r.status === 302, 'Ungültige Eingabe → Weiterleitung mit Meldung');
const after = await (await req('/admin/einstellungen', admin)).text();
ok(/role="alert"/.test(after), 'Fehlermeldung wird angezeigt');
ok(envNow() === envBefore, 'config/.env blieb unverändert');
const r2 = await post(admin, { csrf: admin.csrf, APP_URL: 'https://example.org' });
await r2.text(); const after2 = await (await req('/admin/einstellungen', admin)).text();
ok(/Bestätigung|bestätige/.test(after2) && envNow() === envBefore, 'Riskante Änderung ohne Bestätigung wird abgelehnt');
for (const p of ['/admin', '/admin/pool', '/admin/agenten', '/admin/agenten/mcp-quellen', '/admin/benutzer']) { const x = await (await req(p, admin)).text(); ok(/aria-label="Administration"/.test(x) && /href="\/admin\/einstellungen"/.test(x), `Navigation auf ${p}`); }
const tm = await req('/admin/einstellungen/testmail', admin, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'x=1' });
ok(tm.status === 403, 'Testmail ohne CSRF → 403');
ok((await req('/admin/einstellungen/testmail', editor, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'csrf=' + editor.csrf })).status === 403, 'Testmail für Redakteur → 403');
ok(/Testmail senden/.test(html), 'Testmail-Schaltfläche vorhanden');
ok((await req('/admin/zertifikate/mail.cer', editor)).status === 403, 'Zertifikatsdownload für Redakteur → 403');
ok((await fetch(WS + '/admin/zertifikate/mail.cer', { redirect: 'manual' })).status === 302, 'Zertifikatsdownload ohne Anmeldung → Login');
ok([200, 404].includes((await req('/admin/zertifikate/mail.cer', admin)).status), 'Admin: Download oder 404 (nichts konfiguriert)');
ok(/Zertifikate erzeugst und erneuerst/.test(html), 'Zertifikatsbereich vorhanden');
for (const a of ['erzeugen', 'aktivieren', 'verwerfen', 'bereinigen']) {
  ok((await req(`/admin/zertifikate/mail/${a}`, admin, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'x=1' })).status === 403, `Zertifikat ${a} ohne CSRF → 403`);
  ok((await req(`/admin/zertifikate/mail/${a}`, editor, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'csrf=' + editor.csrf })).status === 403, `Zertifikat ${a} für Redakteur → 403`);
}
ok(/Erneuern|Zertifikat erzeugen/.test(html) && /name="confirm"|Zertifikat erzeugen|Erneuern/.test(html), 'Zertifikat-Aktionen sichtbar');
php('cleanup.php');
console.log(failed ? `${failed} Prüfungen fehlgeschlagen` : 'Alle Prüfungen bestanden'); process.exit(failed ? 1 : 0);
