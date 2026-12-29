// Cockpit: Abschnitt „Enrichment Operations“ mit synthetischen Messwerten (Desktop und Mobil), räumt auf.
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765'; const [sid] = php('make-session.php', 'test-ce-cockpit-' + Date.now(), 'BlogSite.Admin').split(' ');
const browser = await chromium.launch({ channel: 'msedge' });
try {
  php('catalog-enrich-seed.php', 'seed'); php('catalog-enrich-seed.php', 'runs');
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobile']]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: '__Host-blogsite', value: sid, domain: '127.0.0.1', path: '/', secure: true }]); const p = await ctx.newPage();
    await p.goto(WS + '/admin'); const sec = p.locator('section[aria-labelledby=h-enr]');
    ok(await sec.count() === 1, `${n}: Abschnitt vorhanden`);
    const txt = await sec.innerText();
    ok(/Verarbeitete Einträge/.test(txt) && /Cache-Trefferquote/.test(txt) && /KI-Kosten Anreicherung/.test(txt) && !/Demodaten/.test(txt), `${n}: Kennzahlen ohne Demodaten-Kennzeichnung`);
    ok(await sec.locator('svg.enr-chart polyline').count() === 2, `${n}: Diagramm mit zwei Reihen`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf`);
    if (process.env.SHOT) await sec.screenshot({ path: process.env.SHOT + `/cockpit-${n}.png` });
    await ctx.close();
  }
} finally { await browser.close(); console.log(php('catalog-enrich-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
