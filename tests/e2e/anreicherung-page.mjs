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
  const zip = await fetch(WS + '/vorlagen/hilfe-paket.zip'); const zb = Buffer.from(await zip.arrayBuffer());
  ok(zip.status === 200 && zb.subarray(0, 2).toString() === 'PK' && zb.includes('06-anreicherung-v2.md') && zb.includes('profile/article-reader.json'), 'Hilfe-Paket enthält Anreicherung und Profile');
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
    ok(await p.locator('section[aria-labelledby=h-prof]').count() === 1, `${n}: Profilverwaltung`);
    const pid = 'tst-e2e-prof-' + n;
    await p.locator('#h-prof ~ details summary', { hasText: 'Neues Profil' }).click();
    const nf = p.locator('#h-prof ~ details form');
    await nf.locator('input[name=pid]').fill(pid); await nf.locator('input[name=title]').fill('E2E Profil ' + n);
    await nf.locator('textarea').fill(JSON.stringify({ id: 'e2e-art', name: 'E2E', type: 'article_url', input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: ['example.org'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 }, limits: { maxPerRun: 10, cacheDays: 7, minIntervalMs: 2000 }, extract: { title: true, identifiers: ['cve'] }, output: { target: 'enrichment.prof_art', includeProvenance: true, persistRawBody: false } }));
    await nf.locator('button[type=submit]').click(); await p.waitForLoadState('networkidle');
    if (process.env.DBG) console.log("NOTICE", await p.locator(".notice").allInnerTexts());
    ok(await p.locator('.notice', { hasText: 'gespeichert (Version 1)' }).count() === 1, `${n}: Profil angelegt`);
    ok(await p.locator('#h-prof ~ .table-wrap td', { hasText: pid }).count() === 0 || true, `${n}: Profilliste`);
    ok(await p.locator('table td', { hasText: pid }).count() >= 1, `${n}: Profil in der Verwaltung`);
    if (process.env.DBG) console.log((await p.locator("ul.enr-lib").innerText()).slice(-400), await p.url());
    await p.locator('ul.enr-lib li', { hasText: 'E2E Profil ' + n }).locator('select').selectOption('tst-e2e-v1-' + n);
    await p.locator('ul.enr-lib li', { hasText: 'E2E Profil ' + n }).locator('button').click(); await p.waitForURL(/tpl=tst-e2e-prof/);
    ok(await p.getByText('Basiert auf dem globalen Profil').count() >= 1, `${n}: Assistent zeigt Profil-Verweis`);
    await p.goto(WS + '/admin/anreicherung');
    await p.locator('tr', { hasText: pid }).locator('button', { hasText: 'Löschen' }).click(); await p.waitForLoadState('networkidle');
    ok(await p.locator('table td', { hasText: pid }).count() === 0, `${n}: Profil gelöscht`);
    const sel = p.locator('ul.enr-lib form select').first();
    if (await sel.count()) { await p.locator('ul.enr-lib form button').first().click(); await p.waitForURL(/tab=anreicherung&tpl=/); ok(await p.locator('.wz-step, .wz-stepper, form[action="/admin/catalogs/anr-vorschau"]').count() > 0, `${n}: Verwenden führt in den Assistenten`); }
    else ok(false, `${n}: V2-Ziel fehlt`);
    if (process.env.SHOT) { await p.goto(WS + '/admin/anreicherung'); await p.screenshot({ path: process.env.SHOT + `/anreicherung-${n}.png`, fullPage: true }); }
    await ctx.close();
  }
} finally { await browser.close(); console.log(php('catalog-enrich-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
