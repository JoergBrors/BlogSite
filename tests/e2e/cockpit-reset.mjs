// Cockpit zurücksetzen: Runtime mit fehlgeschlagenen Übertragungen zeigt „Fehler“, nach dem Zurücksetzen „Online“, neue Fehler erscheinen wieder; Rechte und CSRF.
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765'; const t = Date.now();
const [sid, csrf] = php('make-session.php', 'test-cr-admin-' + t, 'BlogSite.Admin').split(' ');
const [sidE, csrfE] = php('make-session.php', 'test-cr-editor-' + t, 'BlogSite.Editor').split(' ');
const post = (s, c) => fetch(WS + '/admin/cockpit/zuruecksetzen', { method: 'POST', redirect: 'manual', headers: { cookie: '__Host-blogsite=' + s, 'content-type': 'application/x-www-form-urlencoded' }, body: 'csrf=' + encodeURIComponent(c) });
const browser = await chromium.launch({ channel: 'msedge' });
try {
  php('cockpit-reset-seed.php', 'seed');
  const row = (p) => p.locator('tr', { hasText: 'test-cr-runtime' });
  ok((await post(sidE, csrfE)).status === 403, 'Editor ohne Rolle: 403');
  ok((await post(sid, 'falsch')).status === 403, 'falsches CSRF-Token: 403');
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobile']]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: '__Host-blogsite', value: sid, domain: '127.0.0.1', path: '/', secure: true }]); const p = await ctx.newPage();
    await p.goto(WS + '/admin');
    ok(/Fehler/.test(await row(p).innerText()) && await p.getByText('Übertragung(en) fehlgeschlagen').count() >= 1, `${n}: vor dem Zurücksetzen Fehler und Hinweis`);
    await p.getByRole('button', { name: 'Cockpit zurücksetzen' }).click(); await p.waitForLoadState('networkidle');
    ok(await p.locator('.notice', { hasText: 'Cockpit zurückgesetzt' }).count() === 1, `${n}: Rückmeldung`);
    ok(/Online/.test(await row(p).innerText()) && await p.getByText('Übertragung(en) fehlgeschlagen').count() === 0, `${n}: danach Online ohne Hinweis`);
    ok(await p.getByText('Zuletzt zurückgesetzt').count() === 1, `${n}: Hinweis auf Zurücksetzen bleibt sichtbar`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf`);
    php('cockpit-reset-seed.php', 'more'); await p.goto(WS + '/admin');
    ok(/Fehler/.test(await row(p).innerText()) && await p.getByText('3 Übertragung(en) fehlgeschlagen').count() === 1, `${n}: neue Fehler (5 statt 2) erscheinen wieder, nur die 3 neuen`);
    php('cockpit-reset-seed.php', 'clean'); php('cockpit-reset-seed.php', 'seed');
    await ctx.close();
  }
} finally { await browser.close(); console.log(php('cockpit-reset-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
