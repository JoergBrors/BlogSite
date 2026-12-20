// Visuelle Abnahme: Screenshots der Administration (ADR-UX-001). Nur Dev-Server, synthetische Sitzung. Aufruf: node shots.mjs <Ausgabeordner> <Pfad…>
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const [out, ...paths] = process.argv.slice(2);
const WS = process.env.WS || 'http://127.0.0.1:8765';
const [sid] = php('make-session.php', 'test-shots-admin', 'BlogSite.Admin').split(' ');
const b = await chromium.launch({ channel: 'msedge' });
for (const [name, w, h, scheme] of [['1920', 1920, 1080, 'light'], ['1440d', 1440, 900, 'dark'], ['1280', 1280, 720, 'light'], ['tablet', 820, 1100, 'light'], ['mobil', 390, 844, 'dark']]) {
  const c = await b.newContext({ viewport: { width: w, height: h }, colorScheme: scheme });
  await c.addCookies([{ name: 'blogsite_dev', value: sid, url: WS }]);
  const p = await c.newPage(); const errs = []; p.on('console', (m) => m.type() === 'error' && errs.push(m.text()));
  for (const path of paths) {
    await p.goto(WS + path); await p.waitForLoadState('networkidle');
    const over = await p.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
    await p.screenshot({ path: `${out}/${name}-${path.replace(/\W+/g, '_')}.png`, fullPage: false });
    console.log(name, path, over ? 'ÜBERLAUF' : 'ok');
  }
  if (errs.length) console.log('Konsole:', errs.slice(0, 3));
  await c.close();
}
await b.close();
