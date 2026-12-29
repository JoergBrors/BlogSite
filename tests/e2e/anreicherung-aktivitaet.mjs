// Anreicherung: Block „Aktivität“ (Zustand je V2-Catalog, letzte Regelläufe) und unveränderte Catalog-Liste; Desktop und Mobil.
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765'; const t = Date.now();
const [sid] = php('make-session.php', 'test-act-admin-' + t, 'BlogSite.Admin').split(' ');
const browser = await chromium.launch({ channel: 'msedge' });
try {
  php('catalog-enrich-seed.php', 'seed');
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobile']]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: '__Host-blogsite', value: sid, domain: '127.0.0.1', path: '/', secure: true }]); const p = await ctx.newPage();
    await p.goto(WS + '/admin/anreicherung');
    const f = p.locator('section[aria-labelledby=h-v1] tr', { hasText: 'tst-e2e-v1' }).first();
    await f.locator('input[name=new_id]').fill('tst-e2e-v1-' + n); await f.locator('button').click(); await p.waitForURL(/\/admin\/catalogs\/tst-e2e-v1-/);
    php('catalog-enrich-seed.php', 'runs', 'tst-e2e-v1-' + n);
    await p.goto(WS + '/admin/anreicherung');
    const sec = p.locator('section[aria-labelledby=h-act]');
    ok(await sec.count() === 1, `${n}: Aktivitätsblock vorhanden`);
    const row = sec.locator('.enr-act:has(a[href*="tst-e2e-v1-' + n + '"])').first();
    ok(await row.count() === 1, `${n}: Seed-Catalog im Aktivitätsblock`);
    ok((await row.locator('.enr-state').innerText()).trim().length > 0, `${n}: Zustand sichtbar (` + (await row.locator('.enr-state').innerText()).trim() + ')');
    if (process.env.DBG) console.log(await row.innerText());
    ok(await row.locator('table tbody tr').count() >= 1, `${n}: letzte Regelläufe gelistet`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf`);
    php('catalog-enrich-seed.php', 'progress', 'tst-e2e-v1-' + n, '7');
    await p.goto(WS + '/admin/anreicherung');
    const lr = p.locator('.enr-act:has(a[href*="tst-e2e-v1-' + n + '"])').first();
    ok((await lr.locator('.enr-state').innerText()).includes('läuft gerade'), `${n}: Live-Status überschreibt Zustand`);
    ok(await lr.locator('progress').getAttribute('value') === '7' && await lr.locator('progress').getAttribute('max') === '20', `${n}: Fortschrittsbalken 7 von 20`);
    ok((await lr.innerText()).includes('Regel art') && (await lr.innerText()).includes('1 von 2'), `${n}: laufende Regel genannt`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Überlauf mit Fortschritt`);
    await p.screenshot({ path: `out/aktivitaet-${n}.png`, fullPage: false });
    await p.goto(WS + '/admin/catalogs');
    ok(await p.locator('h1', { hasText: 'Catalogs' }).count() === 1 && await p.locator('table tbody tr').count() >= 1, `${n}: Catalog-Liste rendert weiter`);
    await ctx.close();
  }
} finally { php('catalog-enrich-seed.php', 'clean'); php('cleanup.php'); await browser.close(); }
console.log(failed ? `${failed} FEHLER` : 'alle bestanden'); process.exit(failed ? 1 : 0);
