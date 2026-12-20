// Admin- und Audit-Oberfläche gegen den Dev-Server (8765) mit simulierten Sitzungen (synthetische Identitäten).
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, rmSync } from 'node:fs';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
const get = (p, s) => fetch(WS + p, { headers: { cookie: 'blogsite_dev=' + s.sid }, redirect: 'manual' });
const auditor = mk('test-aa-auditor', 'BlogSite.Auditor'), admin = mk('test-aa-admin', 'BlogSite.Admin'), editor = mk('test-aa-editor', 'BlogSite.Editor');
php('seed-user.php', 'test-aa-konflikt', 'BlogSite.Author,BlogSite.Publisher');
try {
  ok((await fetch(WS + '/audit', { redirect: 'manual' })).status === 302, 'Audit ohne Anmeldung → Login');
  for (const [who, name] of [[admin, 'Admin'], [editor, 'Redakteur']]) ok((await get('/audit', who)).status === 403, `${name} darf das Audit nicht lesen (403)`);
  for (const [who, name] of [[auditor, 'Auditor'], [editor, 'Redakteur']]) ok((await get('/admin/system', who)).status === 403, `${name} sieht den Systemzustand nicht (403)`);
  const a = await get('/audit', auditor);
  const html = await a.text();
  ok(a.status === 200 && /<h1>Audit<\/h1>/.test(html), 'Auditor sieht das Audit');
  ok(/no-store/.test(a.headers.get('cache-control') ?? ''), 'Audit ist no-store');
  ok(![...html.matchAll(/<form[^>]*method="post"[^>]*>/gi)].some((m) => !/\/auth\/logout/.test(m[0])), 'Audit enthält keine schreibenden Formulare (außer Abmelden)');
  ok(/test-aa-editor|access\.audit/.test(await (await get('/audit?type=access.audit', auditor)).text()), 'Verweigerter Zugriff steht im Audit');
  ok(/audit\.view/.test(await (await get('/audit?type=audit.view', auditor)).text()), 'Lesen des Audits wird selbst protokolliert');
  ok(/Keine Ereignisse/.test(await (await get("/audit?type=x'%20OR%20'1'%3D'1", auditor)).text()), 'Ungültiger Filter liefert nichts');
  ok((await get('/audit?before=abc&from=nope', auditor)).status === 200, 'Fehlerhafte Parameter führen nicht zu Fehlern');
  const csv = await get('/audit/export.csv?type=audit.view&outcome=success', auditor);
  const body = await csv.text();
  ok(csv.status === 200 && /text\/csv/.test(csv.headers.get('content-type')) && /attachment/.test(csv.headers.get('content-disposition')) && /no-store/.test(csv.headers.get('cache-control') ?? ''), 'CSV-Export: Anhang, no-store');
  ok(/^\uFEFF?id;at_utc;type;outcome;actor_oid;object_id;ip_hash;detail/.test(body) && /audit\.view/.test(body), 'CSV-Export enthält Kopfzeile und gefilterte Ereignisse');
  ok(!/^\d+;[^;]*;(?!audit\.view)/m.test(body.split('\n').slice(1).join('\n')), 'CSV-Export folgt dem Filter');
  ok((await get('/audit/export.csv', admin)).status === 403 && (await get('/audit/export.csv', editor)).status === 403, 'Export nur für Auditor (403 sonst)');
  ok(/audit\.export/.test(await (await get('/audit?type=audit.export', auditor)).text()), 'Export wird selbst protokolliert');
  for (const [who, name] of [[auditor, 'Auditor'], [editor, 'Redakteur']]) ok((await get('/admin/benutzer', who)).status === 403, `${name} sieht die Benutzerübersicht nicht (403)`);
  const ub = await get('/admin/benutzer', admin);
  const uh = await ub.text();
  ok(ub.status === 200 && /test-aa-konflikt/.test(uh) && /Vier-Augen-Prinzip prüfen/.test(uh), 'Admin sieht Benutzer mit Rollenkonflikt-Hinweis');
  ok(!/<form[^>]*method="post"[^>]*>/i.test(uh.replace(/<form[^>]*\/auth\/logout[^>]*>/i, '')), 'Benutzerübersicht ist schreibgeschützt');
  ok(!/test-aa-konflikt/.test(await (await get('/admin/benutzer?rolle=BlogSite.Reviewer', admin)).text()), 'Rollenfilter wirkt');
  const adm = await get('/admin/system', admin);
  const ah = await adm.text();
  ok(adm.status === 200 && /Systemzustand/.test(ah) && /keine ausstehend/.test(ah), 'Admin sieht Systemzustand ohne ausstehende Migrationen');
  ok(/<h2>Geheimnisse<\/h2>/.test(ah) && /APP_SECRET/.test(ah) && !/PRIVATE KEY|DB_PASS=|<b>(Warning|Notice|Fatal)/.test(ah), 'Administration zeigt den Zustand der Geheimnisse, nie Werte');
  ok(!/audit_events|ciphertext/.test(ah), 'Administration zeigt keine Audit- oder Chiffrat-Inhalte');
  const wsEd = await (await get('/workspace', admin)).text();
  ok(/href="\/admin"/.test(wsEd) && !/href="\/audit"/.test(wsEd), 'Arbeitsbereich verlinkt nur erlaubte Bereiche');
} finally {
  php('cleanup.php');
  for (const f of readdirSync('../../config/sessions')) { try { if (readFileSync('../../config/sessions/' + f, 'utf8').includes('test-aa-')) rmSync('../../config/sessions/' + f); } catch { /* */ } }
}
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
