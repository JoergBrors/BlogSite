// Zentrale Seite „Anreicherung“: Übersicht, Monitoring, Bibliothek, V2-Kopie; Rechte; Desktop und Mobil.
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765'; const t = Date.now();
const [sid] = php('make-session.php', 'test-ap-admin-' + t, 'BlogSite.Admin').split(' ');
const [sidE] = php('make-session.php', 'test-ap-editor-' + t, 'BlogSite.Editor').split(' ');
const browser = await chromium.launch({ channel: 'msedge' });
try {
  php('catalog-enrich-seed.php', 'seed'); php('catalog-enrich-seed.php', 'runs');
  const anon = await fetch(WS + '/admin/anreicherung', { redirect: 'manual' });
  ok(anon.status === 302, 'ohne Anmeldung: Weiterleitung');
  const ed = await fetch(WS + '/admin/anreicherung', { redirect: 'manual', headers: { cookie: '__Host-blogsite=' + sidE } });
  ok(ed.status === 403, 'Editor ohne control.view: 403 (war ' + ed.status + ')');
  const bad = await fetch(WS + '/admin/anreicherung/verwenden?tpl=x&catalog=../../etc', { redirect: 'manual', headers: { cookie: '__Host-blogsite=' + sid } });
  ok(bad.status === 302 && bad.headers.get('location') === '/admin/anreicherung', 'verwenden mit ungültigem Ziel landet auf der Seite');
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobile']]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: '__Host-blogsite', value: sid, domain: '127.0.0.1', path: '/', secure: true }]); const p = await ctx.newPage();
    await p.goto(WS + '/admin/anreicherung');
    ok(await p.locator('h1', { hasText: 'Anreicherung' }).count() === 1, `${n}: Überschrift`);
    ok(await p.locator('section[aria-labelledby=h-ov]').count() === 1 && await p.locator('section[aria-labelledby=h-enr-central]').count() === 1, `${n}: Übersicht und Monitoring`);
    ok(await p.locator('ul.enr-lib li').count() >= 8, `${n}: Bibliothek`);
    const f = p.locator('section[aria-labelledby=h-v1] tr', { hasText: 'tst-e2e-v1' }).first();
    ok(await f.count() === 1, `${n}: V1-Catalog gelistet`);
    await f.locator('input[name=new_id]').fill('tst-e2e-v1-' + n); await f.locator('button').click(); await p.waitForURL(/\/admin\/catalogs\/tst-e2e-v1-/);
    ok(true, `${n}: V2-Kopie aus der Seite angelegt`);
    await p.goto(WS + '/admin/anreicherung');
    ok(await p.locator('#h-ov ~ .table-wrap td', { hasText: 'tst-e2e-v1-' + n }).count() === 1, `${n}: Kopie in der V2-Übersicht`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf`);
    const sel = p.locator('ul.enr-lib form select').first();
    if (await sel.count()) { await p.locator('ul.enr-lib form button').first().click(); await p.waitForURL(/tab=anreicherung&tpl=/); ok(await p.locator('.wz-step, .wz-stepper, form[action="/admin/catalogs/anr-vorschau"]').count() > 0, `${n}: Verwenden führt in den Assistenten`); }
    else ok(false, `${n}: V2-Ziel fehlt`);
    if (process.env.SHOT) { await p.goto(WS + '/admin/anreicherung'); await p.screenshot({ path: process.env.SHOT + `/anreicherung-${n}.png`, fullPage: true }); }
    await ctx.close();
  }
} finally { await browser.close(); console.log(php('catalog-enrich-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
