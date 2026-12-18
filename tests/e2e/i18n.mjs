// E2E Mehrsprachigkeit (ADR-I18N-001) gegen den Dev-Server mit Testdaten aus tools/seed.php.
// Aufruf: node tests/e2e/i18n.mjs [baseUrl]
import { chromium } from 'playwright-core';

const BASE = process.argv[2] || 'http://127.0.0.1:8765';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const browser = await chromium.launch({ channel: 'msedge' });
const errors = [];
const ctxFor = async (locale) => {
  const ctx = await browser.newContext({ locale, viewport: { width: 1440, height: 900 }, serviceWorkers: 'block' });
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(e.message));
  return { ctx, page };
};

{ // Automatisch: Browsersprache
  const { ctx, page } = await ctxFor('en-US');
  await page.goto(BASE + '/');
  ok(await page.locator('html').getAttribute('lang') === 'en', 'en-Browser: <html lang="en">');
  ok((await page.locator('h1').first().innerText()).includes('What would you like to know?'), 'en: Startseite englisch');
  ok(await page.locator('.lang-switch a[aria-current="true"]').innerText() === 'EN', 'Umschalter zeigt EN');
  // Persönliche Wahl: DE, bleibt per Cookie erhalten
  await page.click('.lang-switch a[hreflang="de"]');
  ok(await page.locator('html').getAttribute('lang') === 'de', 'Umschalten auf de');
  await page.goto(BASE + '/blog');
  ok(await page.locator('html').getAttribute('lang') === 'de', 'Wahl bleibt per Cookie erhalten (Browser englisch)');
  const cookie = (await ctx.cookies()).find((c) => c.name === 'bs_lang');
  ok(cookie?.value === 'de' && cookie.sameSite === 'Lax', 'Cookie bs_lang=de, SameSite=Lax');
  ok(!(await ctx.cookies()).some((c) => c.name !== 'bs_lang' && /lang/i.test(c.name)), 'nur ein Sprach-Cookie');
  await ctx.close();
}
{ // Artikel mit Übersetzung: Umschalter springt zur anderen Fassung
  const { ctx, page } = await ctxFor('de-DE');
  await page.goto(BASE + '/blog/azure-betrieb-im-alltag');
  ok((await page.locator('#doc-title').innerText()) === 'Azure-Betrieb im Alltag', 'de: deutsche Fassung');
  ok(await page.locator('link[rel="alternate"][hreflang="en"]').count() === 1, 'hreflang-Verweis auf en');
  await page.click('.lang-switch a[hreflang="en"]');
  ok(page.url().includes('/blog/azure-operations-day-to-day'), 'Umschalter führt zur englischen Fassung');
  ok((await page.locator('#doc-title').innerText()) === 'Azure operations, day to day', 'en: englischer Titel');
  ok(await page.locator('article.doc').getAttribute('lang') === 'en', 'article trägt lang=en');
  ok(await page.locator('.doc .notice').count() === 0, 'kein Rückgriffshinweis bei passender Sprache');
  // Rückgriff: nur deutsch vorhandener Artikel in en
  await page.goto(BASE + '/blog/restore-test-in-der-praxis');
  ok(await page.locator('article.doc').getAttribute('lang') === 'de', 'Rückgriff: Artikel bleibt deutsch (lang=de)');
  ok(await page.locator('.doc .notice').count() === 1, 'Rückgriff: Hinweis sichtbar');
  // Liste/Themen/Zähler englisch, keine doppelte Fassung
  await page.goto(BASE + '/blog');
  const list = await page.locator('#list-hits').innerText();
  ok(/Two versions|Azure operations/.test(list) && !list.includes('Azure-Betrieb im Alltag'), 'Liste: Übersetzung ersetzt deutsche Fassung');
  ok(/\d+ articles/.test(await page.locator('#list-count').innerText()), 'Zähler englisch');
  await ctx.close();
}
{ // Suche per JS-Overlay: englische Texte
  const { ctx, page } = await ctxFor('en-GB');
  await page.goto(BASE + '/');
  await page.keyboard.press('Control+k');
  ok(await page.locator('#search-title').innerText() === 'Search BlogSite', 'Suchfenster englisch');
  await page.fill('#q', 'zzzznichts');
  await page.waitForTimeout(600);
  ok((await page.locator('#search-hits').innerText()).includes('No results'), 'leere Suche englisch');
  await ctx.close();
}
{ // Ungültiger ?lang= wird ignoriert, keine Cookie-Injektion
  const { ctx, page } = await ctxFor('de-DE');
  await page.goto(BASE + '/?lang=xx%22%3E');
  ok(await page.locator('html').getAttribute('lang') === 'de', 'ungültiges lang ignoriert');
  ok(!(await ctx.cookies()).some((c) => c.name === 'bs_lang'), 'kein Cookie bei ungültigem lang');
  await ctx.close();
}
ok(errors.length === 0, 'keine JS-Fehler' + (errors.length ? ': ' + errors[0] : ''));
await browser.close();
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
