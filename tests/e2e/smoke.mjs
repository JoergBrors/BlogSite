// E2E-Smoke gegen den lokalen Dev-Server. Nutzt das installierte Edge; synthetische Daten.
// Aufruf: node smoke.mjs [baseUrl]
import { chromium, firefox, webkit } from 'playwright-core';
import { mkdirSync } from 'node:fs';
import { spawn, execFileSync } from 'node:child_process';

const BASE = process.argv[2] || 'http://127.0.0.1:8765';
mkdirSync('out', { recursive: true });
let failed = 0;
const ok = (cond, msg) => { console.log((cond ? 'PASS ' : 'FAIL ') + msg); if (!cond) failed++; };

const BROWSER = process.env.BROWSER || 'edge';
const browser = await ({ edge: () => chromium.launch({ channel: 'msedge' }), chromium: () => chromium.launch(), firefox: () => firefox.launch(), webkit: () => webkit.launch() })[BROWSER]();
const MOBILE = BROWSER === 'firefox' ? { hasTouch: true } : { hasTouch: true, isMobile: true }; // Firefox kennt isMobile nicht
const errors = [];
const watch = (page) => {
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
};
const visible = (page, sel) => page.locator(sel).first().isVisible();
const box = (page, sel) => page.locator(sel).first().boundingBox();

/* ---------- Desktop 1440 ---------- */
{
  const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const page = await ctx.newPage(); watch(page);
  await page.goto(BASE + '/');
  await page.screenshot({ path: 'out/home-desktop.png' });
  ok(await visible(page, '.launch'), 'Home: Suchprompt sichtbar');

  await page.keyboard.press('Control+k');
  ok(await page.locator('#search').evaluate((d) => d.open), 'Strg+K öffnet Suchfenster');
  ok(await page.evaluate(() => document.activeElement.id) === 'q', 'Fokus im Suchfeld');
  await page.keyboard.type('backup');
  await page.waitForFunction(() => document.querySelectorAll('#search-hits a.hit').length === 2 && location.search.includes('q=backup'));
  ok(await page.locator('#search-hits a.hit').count() === 2, 'Suche "backup": 2 Treffer');
  ok(page.url().includes('/suche?') && page.url().includes('q=backup'), 'URL spiegelt Suchbegriff');
  await page.screenshot({ path: 'out/search-desktop.png' });
  await page.keyboard.press('ArrowDown');
  ok(await page.evaluate(() => document.activeElement.classList.contains('hit')), 'Pfeil runter fokussiert Treffer');
  await page.keyboard.press('Enter');
  await page.waitForSelector('#shell.has-article');
  ok(/\/(blog|recherche)\//.test(page.url()) && page.url().includes('q=backup') && page.url().includes('in=suche'), 'Treffer öffnet Artikel mit Suchkontext');
  ok(!(await page.locator('#search').evaluate((d) => d.open)), 'Suchfenster geschlossen');
  const nav = await box(page, '#nav'), list = await box(page, '#list'), reader = await box(page, '#reader');
  ok(nav && list && reader && nav.x < list.x && list.x < reader.x, 'Drei Spalten nebeneinander');
  ok(nav.width >= 200 && nav.width <= 240, `Navigation 200–240 px (${Math.round(nav.width)})`);
  ok(list.width >= 260 && list.width <= 340, `Liste 260–340 px (${Math.round(list.width)})`);
  ok(await page.locator('#list-hits a.hit').count() === 2, 'Liste behält Suchtreffer');
  ok(await page.evaluate(() => document.activeElement.id) === 'doc-title', 'Fokus auf Artikelüberschrift');
  await page.screenshot({ path: 'out/article-desktop.png' });

  // Zurück → Suchfenster mit erhaltenem Begriff (ADR-009/010)
  await page.goBack();
  await page.waitForFunction(() => document.querySelector('#search').open);
  ok(await page.inputValue('#q') === 'backup', 'Zurück: Suchbegriff erhalten');
  ok(await page.locator('#search-hits a.hit').count() === 2, 'Zurück: Treffer erhalten');
  await page.keyboard.press('Escape');
  await page.waitForFunction(() => !document.querySelector('#search').open);
  ok(true, 'Escape schließt Suchfenster');

  // Artikelwechsel ohne Neuaufbau der Liste, mit 1 Klick (ADR-004)
  await page.goto(BASE + '/blog');
  await page.locator('#list-hits a.hit').first().click();
  await page.waitForSelector('#shell.has-article');
  const histBefore = await page.evaluate(() => history.length);
  await page.evaluate(() => { document.querySelector('.list').dataset.mark = 'keep'; document.querySelector('.reader').scrollTop = 400; });
  await page.locator('#list-hits a.hit').nth(1).click();
  await page.waitForFunction(() => document.querySelector('#doc-title')?.textContent.includes('Markdown'));
  ok(await page.evaluate(() => document.querySelector('.list').dataset.mark) === 'keep', 'Liste bleibt beim Artikelwechsel bestehen');
  ok(await page.evaluate(() => document.querySelector('.reader').scrollTop) === 0, 'Neuer Artikel beginnt oben');
  ok(await page.evaluate(() => history.length) === histBefore, 'Artikelwechsel ersetzt Verlaufseintrag');

  // Esc verlässt Lesemodus
  await page.locator('#doc-title').focus();
  await page.keyboard.press('Escape');
  await page.waitForSelector('#shell:not(.has-article)');
  ok(page.url().endsWith('/blog'), 'Escape verlässt Lesemodus zur Liste');

  // Home ≠ Zurück
  await page.locator('#list-hits a.hit').first().click();
  await page.waitForSelector('#shell.has-article');
  await page.locator('.toolbar a[href="/"]').click();
  await page.waitForSelector('.launch');
  ok(new URL(page.url()).pathname === '/', 'Home führt direkt zur Startseite');

  // Liste einklappen, Artikel wechseln per Sheet (≤2 Klicks)
  await page.goto(BASE + '/blog/restore-test-in-der-praxis');
  await page.locator('[data-list-toggle]').first().click();
  ok(!(await visible(page, '#list')), 'Liste einklappbar');
  ok(await visible(page, '.switch-btn'), 'Artikel wechseln sichtbar bei eingeklappter Liste');
  await page.locator('.switch-btn').click();
  ok(await page.locator('#sheet').evaluate((d) => d.open), 'Sheet öffnet');
  await page.fill('#sheet-filter', 'azure');
  ok(await page.locator('#sheet-hits li:visible').count() === 1, 'Sheet filtert');
  await page.locator('#sheet-hits li:visible a').click();
  await page.waitForFunction(() => document.querySelector('#doc-title')?.textContent.includes('Azure'));
  ok(!(await page.locator('#sheet').evaluate((d) => d.open)), 'Sheet schließt nach Auswahl');
  await page.locator('[data-list-toggle]').first().click().catch(() => {});

  // Theme
  await page.goto(BASE + '/');
  await page.locator('[data-theme-toggle]').first().click();
  await page.locator('[data-theme-toggle]').first().click();
  ok(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'Theme: Dunkel gesetzt');
  await page.reload();
  ok(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'Theme: bleibt nach Reload');
  await page.screenshot({ path: 'out/home-dark.png' });
  await ctx.close();
}

/* ---------- Breakpoints ---------- */
for (const w of [700, 800, 1000, 1100, 1300, 1950]) {
  const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: w, height: 800 }, serviceWorkers: 'block' });
  const page = await ctx.newPage(); watch(page);
  await page.goto(BASE + '/blog/restore-test-in-der-praxis');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth);
  const cols = { nav: await visible(page, '#nav'), list: await visible(page, '#list'), reader: await visible(page, '#reader'), tab: await visible(page, '.tabbar'), sw: await visible(page, '.switch-btn') };
  console.log(`  ${w}px`, JSON.stringify(cols));
  ok(!overflow, `${w}px: kein horizontaler Überlauf`);
  ok(cols.reader, `${w}px: Reader sichtbar`);
  if (w < 768) ok(cols.tab, `${w}px: Tab-Bar sichtbar im Lesemodus`);
  if (w >= 768) ok(!cols.tab, `${w}px: keine Tab-Bar`);
  if (w >= 1024) ok(cols.list && cols.reader, `${w}px: Liste und Reader`);
  if (w >= 1280) ok(cols.nav, `${w}px: Navigation sichtbar`);
  if (w >= 768 && w < 1024) ok(cols.sw, `${w}px: Artikel wechseln sichtbar`);
  await page.screenshot({ path: `out/article-${w}.png` });
  await ctx.close();
}

/* ---------- Mobil 390 ---------- */
{
  const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: 390, height: 844 }, ...MOBILE, serviceWorkers: 'block' });
  const page = await ctx.newPage(); watch(page);
  await page.goto(BASE + '/');
  ok(await visible(page, '.tabbar'), 'Mobil: Tab-Bar auf Home');
  await page.screenshot({ path: 'out/home-mobile.png' });
  await page.goto(BASE + '/blog/restore-test-in-der-praxis');
  const tab = await box(page, '.tabbar'), sw = await box(page, '.switch-btn');
  ok(sw && tab && sw.y + sw.height <= tab.y + 1, 'Mobil: Artikel wechseln liegt über der Tab-Bar');
  ok(sw.height >= 44 && sw.width >= 44, `Mobil: Touchziel ≥44 px (${Math.round(sw.width)}×${Math.round(sw.height)})`);
  for (const t of await page.locator('.tabbar a').all()) { const b = await t.boundingBox(); ok(b.width >= 44 && b.height >= 44, 'Mobil: Tab-Ziel ≥44 px'); }
  await page.screenshot({ path: 'out/article-mobile.png' });
  await page.locator('.switch-btn').tap();
  ok(await page.locator('#sheet').evaluate((d) => d.open), 'Mobil: Sheet öffnet');
  const sb = await box(page, '#sheet');
  ok(sb.y + sb.height >= 843, 'Mobil: Sheet am unteren Rand');
  await page.screenshot({ path: 'out/sheet-mobile.png' });
  await page.locator('[data-sheet-close]').tap();
  ok(!(await page.locator('#sheet').evaluate((d) => d.open)), 'Mobil: Sheet per Schließen-Button zu');
  ok(await page.evaluate(() => document.activeElement.classList.contains('switch-btn')), 'Mobil: Fokus wiederhergestellt');
  // Tabelle scrollt horizontal, Seite nicht
  ok(!(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)), 'Mobil: kein horizontaler Seitenüberlauf mit Tabelle und Code');
  await ctx.close();
}

/* ---------- Service Worker / Offline (ADR-016) ---------- */
// Offline wird in Chromium und WebKit per setOffline simuliert. Playwright-Firefox wendet setOffline nicht auf Service-Worker-Anfragen an;
// dort wird stattdessen ein eigener Testserver (Port 8773, nur für diesen Test) wirklich beendet. Der Dev-Server auf 8765 bleibt unberührt.
const OFFLINE_PORT = 8773;
const stopOwnServer = () => { try { execFileSync('powershell', ['-NoProfile', '-Command', `Get-NetTCPConnection -LocalPort ${OFFLINE_PORT} -State Listen -ErrorAction SilentlyContinue | ForEach-Object { Stop-Process -Id $_.OwningProcess -Force }`]); } catch { /* nichts zu beenden */ } };
{
  let base = BASE; let child = null;
  if (BROWSER === 'firefox') {
    child = spawn('powershell', ['-File', 'tools/php.ps1', '-S', `127.0.0.1:${OFFLINE_PORT}`, '-t', 'public', 'public/router.php'], { cwd: '../..', stdio: 'ignore' });
    base = `http://127.0.0.1:${OFFLINE_PORT}`;
    await new Promise((r) => setTimeout(r, 3000));
  }
  try {
    const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: 1280, height: 800 } });
    const page = await ctx.newPage(); watch(page);
    await page.goto(base + '/');
    await page.evaluate(() => navigator.serviceWorker.ready);
    await page.goto(base + '/blog/restore-test-in-der-praxis');
    await page.goto(base + '/suche?q=backup&in=suche');
    await page.evaluate(() => fetch('/api/public/search?q=backup&in=suche'));
    await page.goto(base + '/admin');
    const keys = await page.evaluate(async () => {
      const out = [];
      for (const n of await caches.keys()) for (const r of await (await caches.open(n)).keys()) out.push(new URL(r.url).pathname + new URL(r.url).search);
      return out;
    });
    console.log('  Cache:', keys.join(' '));
    ok(keys.includes('/blog/restore-test-in-der-praxis'), 'SW: öffentlicher Artikel gecacht');
    ok(!keys.some((k) => /^\/(admin|auth|workspace|audit|suche|api\/public\/search)/.test(k) || k.includes('?')), 'SW: keine privaten/Such-Routen im Cache');
    if (BROWSER === 'firefox') { stopOwnServer(); await new Promise((r) => setTimeout(r, 1000)); } else await ctx.setOffline(true);
    await page.goto(base + '/blog/restore-test-in-der-praxis');
    ok((await page.locator('#doc-title').textContent()).includes('Restore-Test'), 'Offline: gespeicherter Artikel lesbar');
    ok(await page.locator('#offline').waitFor({ state: 'visible', timeout: 5000 }).then(() => true, () => false), 'Offline: Hinweis sichtbar');
    await page.goto(base + '/blog/markdown-sicher-ausliefern').catch(() => {});
    ok((await page.locator('h1').first().textContent()).includes('offline'), 'Offline: nicht gespeicherte Seite zeigt Offline-Seite');
    const priv = await page.goto(base + '/workspace/entwuerfe').then(() => page.content(), () => '');
    ok(!/Entwürfe|Chiffrat laden/.test(priv), 'Offline: private Seite wird nicht aus dem Cache geliefert');
    await ctx.close();
  } finally {
    if (child) { stopOwnServer(); child.kill(); }
  }
}

const realErrors = BROWSER === 'firefox' ? errors.filter((e) => !/ServiceWorker intercepted/.test(e)) : errors;
console.log('\nKonsolenfehler:', realErrors.length ? realErrors : 'keine');
await browser.close();
console.log(failed ? `\n${failed} FEHLER` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
