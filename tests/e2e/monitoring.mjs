// Monitoring und Monitormodus (ADR-UX-006) gegen den Dev-Server, synthetische Sitzungen.
import { execFileSync } from 'node:child_process';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
const admin = mk('test-mon-admin', 'BlogSite.Admin'), editor = mk('test-mon-editor', 'BlogSite.Editor');
const req = (p, s) => fetch(WS + p, { redirect: 'manual', headers: s ? { cookie: 'blogsite_dev=' + s.sid } : {} });

ok((await req('/admin/monitoring')).status === 302, 'ohne Anmeldung → Login');
ok((await req('/admin/monitoring', editor)).status === 403, 'Redakteur 403');
const r = await req('/admin/monitoring', admin), h = await r.text();
ok(r.status === 200 && /<h1>Monitoring<\/h1>/.test(h) && /no-store/.test(r.headers.get('cache-control') ?? '') && /Vollbild-Monitormodus/.test(h), 'Monitoring-Seite mit Sidebar und Filtern');
ok(/mc-side|mc-shell/.test(h), 'Seite im Management-Center-Rahmen');
for (const z of ['1h', '24h', '7d', '30d']) ok((await req('/admin/monitoring?zeitraum=' + z, admin)).status === 200, 'Zeitraum ' + z);
ok((await req('/admin/monitoring?zeitraum=<script>&runtime=x', admin)).status === 200, 'ungültige Filter werden ignoriert');
ok(!/(Warning|Notice|Deprecated|Fatal error)<\/b>:|<b>(Warning|Notice)|(Warning|Notice): (Undefined|Trying)/.test(h) && /Aufträge und Azure-Queue/.test(h) && /Offene Aufträge/.test(h), 'keine PHP-Meldungen; Abschnitt Aufträge und Azure-Queue gerendert')
const m = await req('/admin/monitoring?modus=monitor&refresh=10', admin), mh = await m.text();
ok(m.status === 200 && /mc-monitor/.test(mh) && !/mc-side/.test(mh) && /monitor\.js/.test(mh) && /value="10" selected/.test(mh), 'Monitormodus ohne Sidebar, Aktualisierung 10 s');
ok(!/<form[^>]*method="post"/i.test(mh) && !/name="csrf"/.test(mh), 'Monitormodus ist nur lesend (kein Formular, kein CSRF-Token)');
ok(/no-store/.test(m.headers.get('cache-control') ?? ''), 'Monitormodus nicht cachebar');
php('cleanup.php');
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
