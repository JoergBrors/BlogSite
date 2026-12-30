// UI-R01…R08 (ADR-UX-012/UI-Befunde): Dokument-Scroll, H1, Navigation, Ergebniszeile, Suchdialog, Reflow. Nur öffentliche Seiten, Dev-Server (8765), keine Daten werden geändert.
import { chromium } from 'playwright-core';
const WS = process.env.WS || 'http://127.0.0.1:8765';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const items = (await (await fetch(WS + '/api/public/posts?limit=50')).json()).items;
const articles = items.map((i) => i.url.replace(/^https?:\/\/[^/]+/, ''));
const longest = articles[0];
const b = await chromium.launch({ channel: 'msedge' });
const page = async (w, h) => (await b.newContext({ viewport: { width: w, height: h } })).newPage();

// R01/R02: im Shell-Modus (>= 768 px) gibt es keinen äußeren Dokument-Scroll, Mausrad am Rand scrollt nur den Lesebereich
for (const [w, h] of [[800, 900], [1024, 768], [1280, 720], [1440, 900], [1920, 1080]]) {
  const p = await page(w, h); const bad = [];
  for (const path of ['/blog', '/recherche', '/outside', ...articles.slice(0, 6)]) {
    await p.goto(WS + path); await p.waitForTimeout(150);
    const m = await p.evaluate(() => [document.documentElement.scrollHeight, document.documentElement.clientHeight]);
    if (m[0] > m[1]) bad.push(path + ' ' + m.join('>'));
  }
  ok(bad.length === 0, `R01 kein äußerer Scroll bei ${w}×${h}${bad.length ? ': ' + bad.join(', ') : ''}`);
}
{
  const p = await page(1440, 900); await p.goto(WS + longest); await p.waitForTimeout(200);
  await p.mouse.move(900, 500); await p.mouse.wheel(0, 20000); await p.waitForTimeout(300);
  const y = await p.evaluate(() => window.scrollY);
  ok(y === 0, 'R02 Mausrad am Ende des Lesebereichs verschiebt das Dokument nicht (scrollY=' + y + ')');
}
// R03/R04: genau eine H1 je Seite; führende doppelte H1 im Text entfällt
{
  const p = await page(1440, 900); const bad = [];
  for (const path of ['/', '/blog', '/recherche', '/outside', '/entdecken', ...articles]) {
    await p.goto(WS + path); await p.waitForTimeout(100);
    const n = await p.evaluate(() => document.querySelectorAll('h1').length);
    if (n !== 1) bad.push(path + '=' + n);
  }
  ok(bad.length === 0, 'R03 genau eine H1 je Seite' + (bad.length ? ': ' + bad.join(', ') : ''));
  await p.goto(WS + longest);
  ok(await p.evaluate(() => { const f = document.querySelector('.prose')?.firstElementChild; return !f || f.tagName !== 'H1'; }), 'R04 kein H1 am Anfang des Artikeltextes');
}
// R05: Navigation ohne horizontalen Überlauf
for (const w of [768, 1024, 1280, 1440, 1920]) {
  const p = await page(w, 900); await p.goto(WS + '/blog'); await p.waitForTimeout(150);
  const o = await p.evaluate(() => { const ul = document.querySelector('.nav-topics'); const n = document.querySelector('#nav'); if (ul && ul.firstElementChild) for (let i = 0; i < 30; i++) { const li = ul.firstElementChild.cloneNode(true); li.querySelector('.nav-label').textContent = 'Sehrlangesthemaohneleerzeichenundohnebindestrich' + i; ul.appendChild(li); } return n ? n.scrollWidth - n.clientWidth : 0; }); // synthetisch: viele lange Themen (Produktion hat mehr als der Dev-Bestand)
  ok(o <= 1, `R05 Navigation ohne Überlauf bei ${w} px (Δ=${o})`);
}
// R06: Ergebniszeile: Singular/Plural, Filter 12→1→0→12; Kopfzeile bleibt stabil
{
  const p = await page(1440, 900); await p.goto(WS + '/blog'); await p.waitForTimeout(300);
  const count = () => p.locator('#list-count').innerText();
  const head = () => p.evaluate(() => Math.round(document.querySelector('.list-head').getBoundingClientRect().height));
  const h0 = await head(), all = await count();
  const first = items.find((i) => i.area === 'blog')?.title.slice(0, 12) ?? 'a';
  await p.fill('#list-q', first); await p.waitForTimeout(700);
  const one = await count();
  await p.fill('#list-q', 'qqqqzzzz-nichts'); await p.waitForTimeout(700);
  const zero = await count(), h1 = await head();
  await p.fill('#list-q', ''); await p.waitForTimeout(700);
  const back = await count();
  ok(/^\d+ /.test(all) && back === all, `R06 Zähler: alle="${all}", Treffer="${one}", keine="${zero}", zurück="${back}"`);
  ok(one !== '' && !/^1 Artikel(e|n)/.test(one) && /^\d+ Artikel/.test(one), 'R06 Treffer-Zähler plausibel: "' + one + '"');
  ok(h1 === h0, `R06 Kopfzeile bleibt stabil (${h0}px → ${h1}px)`);
  ok(await p.evaluate(() => document.getElementById('list-count').getAttribute('role') === 'status'), 'R06 Ergebniszeile bleibt role=status');
}
// R07: Suchdialog bleibt im Fenster
for (const [w, h] of [[1440, 700], [390, 700]]) {
  const p = await page(w, h); await p.goto(WS + '/blog'); await p.waitForTimeout(200);
  await p.locator('[data-search-open]:visible').first().click().catch(() => {}); await p.waitForTimeout(300);
  const inp = p.locator('dialog[open] input[type=search], .overlay-dialog input[type=search]').first();
  if (await inp.count()) { await inp.fill('a'); await p.waitForTimeout(800); }
  const r = await p.evaluate(() => { const d = document.querySelector('dialog[open], .overlay-dialog[open]'); if (!d) return null; const hits = d.querySelector('.hits'); if (hits && hits.firstElementChild) for (let i = 0; i < 40; i++) hits.appendChild(hits.firstElementChild.cloneNode(true)); /* synthetisch: viele Treffer */ const r = d.getBoundingClientRect(); return [Math.round(r.top), Math.round(r.bottom), innerHeight]; });
  ok(r !== null && r[0] >= 0 && r[1] <= r[2], `R07 Suchdialog im Fenster bei ${w}×${h}: ${JSON.stringify(r)}`);
}
// R08: 320/390/430 px ohne horizontalen Überlauf (Reflow)
for (const w of [320, 390, 430]) {
  const p = await page(w, 800); const bad = [];
  for (const path of ['/', '/blog', longest]) { await p.goto(WS + path); await p.waitForTimeout(150); if (await p.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1)) bad.push(path); }
  ok(bad.length === 0, `R08 kein horizontaler Überlauf bei ${w} px${bad.length ? ': ' + bad.join(', ') : ''}`);
}
await b.close();
console.log(failed ? failed + ' Prüfungen fehlgeschlagen' : 'alle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
