// Sicherheitsprüfung der Anreicherungs-Oberfläche (M12): Anmeldung, Rolle, CSRF, Escaping gespeicherter Inhalte, Löschbestätigung. Räumt auf.
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765'; const T = Date.now();
const mk = (n, roles) => { const [sid, csrf] = php('make-session.php', `test-cs-${n}-${T}`, roles).split(' '); return { sid, csrf }; };
const admin = mk('admin', 'BlogSite.Admin'), editor = mk('editor', 'BlogSite.Editor'), auditor = mk('auditor', 'BlogSite.Auditor');
const req = (p, s, o = {}) => fetch(WS + p, { redirect: 'manual', ...o, headers: { ...(s ? { cookie: '__Host-blogsite=' + s.sid } : {}), 'content-type': 'application/x-www-form-urlencoded', ...(o.headers ?? {}) } });
const post = (p, s, body) => req(p, s, { method: 'POST', body: new URLSearchParams(body).toString() });
const VERBS = ['v2-kopie', 'loeschen', 'anr-vorschau', 'anr-speichern', 'anr-schalter', 'anr-umschalten', 'anr-loeschen', 'anr-duplizieren', 'anr-hoch', 'anr-runter', 'anr-test'];
const KEY = 'tst-e2e-v1';
try {
  php('catalog-enrich-seed.php', 'seed');
  const def = async () => (await (await req(`/admin/catalogs/${KEY}/export`, admin)).text());
  const before = await def();
  for (const v of VERBS) {
    const body = { key: KEY, rule: 'x', confirm: KEY, new_id: 'tst-e2e-evil', on: '1' };
    ok((await post(`/admin/catalogs/${v}`, null, body)).status === 302, `${v}: ohne Anmeldung → Login`);
    ok((await post(`/admin/catalogs/${v}`, admin, body)).status === 403, `${v}: ohne CSRF-Token → 403`);
    ok((await post(`/admin/catalogs/${v}`, editor, { ...body, csrf: editor.csrf })).status === 403, `${v}: Redakteur → 403`);
    ok((await post(`/admin/catalogs/${v}`, auditor, { ...body, csrf: auditor.csrf })).status === 403, `${v}: Auditor (nur lesend) → 403`);
  }
  ok((await def()) === before && (await req('/admin/catalogs/tst-e2e-evil', admin)).status === 404, 'nichts wurde verändert oder angelegt');
  ok((await req(`/admin/catalogs/${KEY}?tab=anreicherung`, editor)).status === 403, 'Reiter Anreicherung: Redakteur → 403');
  ok((await req(`/admin/catalogs/${KEY}?tab=anreicherung`, null)).status === 302, 'Reiter Anreicherung: ohne Anmeldung → Login');
  // Löschen: nur mit exakter Bestätigung, auch mit Admin
  await post('/admin/catalogs/loeschen', admin, { csrf: admin.csrf, key: KEY, confirm: 'TST-E2E-V1' });
  ok((await req(`/admin/catalogs/${KEY}`, admin)).status === 200, 'Löschen ohne exakte Bestätigung wirkt nicht');
  // gespeicherte Inhalte werden maskiert (kein Skript im Browser)
  await post('/admin/catalogs/v2-kopie', admin, { csrf: admin.csrf, key: KEY, new_id: 'tst-e2e-xss' });
  const mkRule = async (id, name) => { await post('/admin/catalogs/anr-vorschau', admin, { csrf: admin.csrf, key: 'tst-e2e-xss', type: 'article_url', rule_id: id, name, target: 'article', hosts: 'www.heise.de', 'extract[]': 'title' }); return post('/admin/catalogs/anr-speichern', admin, { csrf: admin.csrf, key: 'tst-e2e-xss' }); };
  await mkRule('xss-1', '<img src=x onerror="window.__xss=1"><script>window.__xss=2</script>');
  let html = await (await req('/admin/catalogs/tst-e2e-xss?tab=anreicherung', admin)).text();
  ok(/Name 1–80 Zeichen ohne Steuerzeichen und spitze Klammern/.test(html) && !/class="enr-rule"/.test(html), 'Regelname mit spitzen Klammern wird bereits vom Schema abgelehnt');
  await mkRule('xss-2', 'a" autofocus onfocus="window.__xss=3" x="&amp;');
  html = await (await req('/admin/catalogs/tst-e2e-xss?tab=anreicherung&edit=xss-2', admin)).text();
  ok(/xss-2/.test(html) && !/onfocus="window\.__xss/.test(html) && /&quot; autofocus onfocus=&quot;window\.__xss=3&quot;/.test(html), 'Anführungszeichen im Namen brechen nicht aus dem Attribut aus (Bearbeiten und Liste)');
  const browser = await chromium.launch({ channel: 'msedge' }); const ctx = await browser.newContext();
  await ctx.addCookies([{ name: '__Host-blogsite', value: admin.sid, domain: '127.0.0.1', path: '/', secure: true }]); const page = await ctx.newPage();
  const dialogs = []; page.on('dialog', (d) => { dialogs.push(d.message()); d.dismiss(); });
  for (const u of [`/admin/catalogs/tst-e2e-xss?tab=anreicherung`, `/admin/catalogs/tst-e2e-xss?tab=anreicherung&edit=xss-2`, `/admin/catalogs/tst-e2e-xss?tab=anreicherung&test=xss-2`, `/admin/catalogs/tst-e2e-xss?tab=versionen`, `/admin/catalogs/tst-e2e-xss`]) { await page.goto(WS + u); await page.waitForLoadState('networkidle'); }
  ok(dialogs.length === 0 && (await page.evaluate(() => window.__xss)) === undefined, 'im Browser wird kein eingeschleustes Skript ausgeführt');
  ok(/script-src 'self'/.test((await req('/admin/catalogs/tst-e2e-xss?tab=anreicherung', admin)).headers.get('content-security-policy') ?? ''), 'CSP verbietet Inline-Skripte');
  ok(!/<script(?![^>]*\bsrc=)[^>]*>/i.test((await (await req('/admin/catalogs/tst-e2e-xss?tab=anreicherung', admin)).text()).replace(/<script type="application\/ld\+json"[\s\S]*?<\/script>/g, '')), 'Reiter enthält keine Inline-Skripte');
  await browser.close();
} finally { console.log(php('catalog-enrich-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
