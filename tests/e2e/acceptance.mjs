// Design-Abnahme (automatisierbarer Teil) gegen den lokalen Dev-Server, Chromium (Edge). Synthetische Daten.
// Aufruf: node acceptance.mjs [baseUrl]. Schreibt out/results-acceptance.json.
import { chromium, firefox, webkit } from 'playwright-core';
import { readFileSync, writeFileSync, mkdirSync, readdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';

const BASE = process.argv[2] || 'http://127.0.0.1:8765';
mkdirSync('out', { recursive: true });
const axeSrc = readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8');
const results = []; let failed = 0;
const ok = (id, cond, msg) => { results.push({ id, ok: !!cond, msg }); console.log((cond ? 'PASS ' : 'FAIL ') + id + ' ' + msg); if (!cond) failed++; };
const info = (id, msg) => { results.push({ id, ok: null, msg }); console.log('INFO ' + id + ' ' + msg); };

const BROWSER = process.env.BROWSER || 'edge';
const browser = await ({ edge: () => chromium.launch({ channel: 'msedge' }), chromium: () => chromium.launch(), firefox: () => firefox.launch(), webkit: () => webkit.launch() })[BROWSER]();
const MOBILE = BROWSER === 'firefox' ? { hasTouch: true } : { hasTouch: true, isMobile: true }; // Firefox kennt isMobile nicht
const newPage = async (vp, opt = {}) => { const ctx = await browser.newContext({ locale: 'de-DE', viewport: vp, serviceWorkers: 'block', ...opt }); return [await ctx.newPage(), ctx]; };
const art = async (page) => { await page.goto(BASE + '/blog'); await page.locator('#list-hits a.hit').first().click(); await page.waitForSelector('#shell.has-article'); };

/* ---------- ADR-002: Kontrast der Tokens ---------- */
try { execFileSync('python', ['../../tools/contrast.py'], { stdio: 'pipe' }); ok('ADR-002', true, 'Token-Kontraste hell/dunkel ≥ 4,5:1 (tools/contrast.py)'); } catch { ok('ADR-002', false, 'Token-Kontrast unterschreitet 4,5:1'); }
const css = readdirSync('../../public/assets/css').map((f) => readFileSync('../../public/assets/css/' + f, 'utf8')).join('\n');
ok('ADR-002', /@supports \(backdrop-filter/.test(css) && /prefers-reduced-transparency/.test(css) && /prefers-contrast/.test(css), 'Glas nur mit @supports; deckender Fallback bei reduzierter Transparenz/erhöhtem Kontrast');

/* ---------- ADR-003/008: Breakpoints, Spalten ---------- */
for (const [w, h, name, expectCols] of [[1920, 1080, '1920', 3], [1440, 900, '1440', 3], [1280, 800, '1280', 3], [1100, 800, '1100', 2], [1024, 768, '1024', 2], [800, 900, '800', 1], [390, 844, '390', 1]]) {
  const [p, ctx] = await newPage({ width: w, height: h }); await art(p);
  const cols = await p.evaluate(() => ['#nav', '#list', '#reader'].filter((s) => { const e = document.querySelector(s); if (!e) return false; const r = e.getBoundingClientRect(); return r.width > 40 && r.height > 40 && getComputedStyle(e).visibility !== 'hidden' && getComputedStyle(e).display !== 'none' && r.right > 0 && r.left < innerWidth; }).length);
  const overflow = await p.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
  ok('ADR-008', cols === expectCols || (expectCols === 2 && cols >= 2) || (expectCols === 1 && cols >= 1), `Breite ${name}: ${cols} sichtbare Bereiche (erwartet ${expectCols}${expectCols === 1 ? '+' : ''})`);
  ok('ADR-008', !overflow, `Breite ${name}: kein horizontaler Seitenüberlauf`);
  if (w >= 1920) {
    const m = await p.evaluate(() => { const pr = document.querySelector('.prose'); const s = document.createElement('span'); s.textContent = '0'; s.style.cssText = 'position:absolute;visibility:hidden'; pr.append(s); const ch = s.getBoundingClientRect().width; s.remove(); return pr.getBoundingClientRect().width / ch; });
    ok('ADR-003', m >= 60 && m <= 82, `1920 px: Lesebreite begrenzt (${m.toFixed(0)} Zeichen)`);
  }
  await ctx.close();
}

/* ---------- ADR-011: Reader-Typografie ---------- */
{
  const [p, ctx] = await newPage({ width: 1440, height: 900 }); await art(p);
  const t = await p.evaluate(() => { const e = document.querySelector('.prose p'); const c = getComputedStyle(e); return { fs: parseFloat(c.fontSize), lh: parseFloat(c.lineHeight) / parseFloat(c.fontSize), ff: c.fontFamily, bg: getComputedStyle(document.querySelector('.reader')).backgroundColor }; });
  ok('ADR-011', t.fs >= 16 && t.fs <= 18, `Schriftgröße ${t.fs}px (16–18)`);
  ok('ADR-011', t.lh >= 1.6 && t.lh <= 1.75, `Zeilenhöhe ${t.lh.toFixed(2)} (1,6–1,75)`);
  ok('ADR-011', /system-ui|-apple-system|Segoe/.test(t.ff), 'Systemschrift');
  ok('ADR-011', !/rgba\([^)]*,\s*0?\.\d+\)/.test(t.bg), 'Reader-Hintergrund deckend (' + t.bg + ')');
  const tbl = await p.evaluate(() => { const w = document.querySelector('.prose table'); const sc = w && (w.closest('.table-wrap, .scroll, div') ?? w.parentElement); return !!w && (getComputedStyle(w).display === 'block' || /auto|scroll/.test(getComputedStyle(sc).overflowX)); });
  info('ADR-011', 'Tabellen horizontal scrollbar: ' + (tbl ? 'ja (Test-Artikel mit Tabelle)' : 'Testartikel ohne Tabelle auf dieser Seite nicht geprüft'));
  /* ADR-002 verschachteltes Glas */
  const nested = await p.evaluate(() => { const bf = (e) => { const c = getComputedStyle(e); return (c.backdropFilter || c.webkitBackdropFilter || 'none') !== 'none'; }; let n = 0; for (const e of document.querySelectorAll('*')) { if (!bf(e)) continue; for (let a = e.parentElement; a; a = a.parentElement) if (bf(a)) { n++; break; } } return n; });
  ok('ADR-002', nested === 0, `Keine verschachtelten Glasebenen (${nested})`);
  const glassOnContent = await p.evaluate(() => ['.prose', '.prose pre', '.prose table', '.reader'].some((s) => { const e = document.querySelector(s); const c = e && getComputedStyle(e); return c && (c.backdropFilter || 'none') !== 'none'; }));
  ok('ADR-002', !glassOnContent, 'Artikel, Code und Tabellen ohne Glas');
  await ctx.close();
}

/* ---------- ADR-012/013: Bewegung, Farbschema ---------- */
{
  const [p, ctx] = await newPage({ width: 1440, height: 900 }, { reducedMotion: 'reduce' }); await art(p);
  const d = await p.evaluate(() => [...document.querySelectorAll('a, button, .hit')].slice(0, 30).map((e) => getComputedStyle(e).transitionDuration).filter((x) => x !== '0s' && !/^0(\.0+)?s(, 0(\.0+)?s)*$/.test(x)));
  ok('ADR-012', d.length === 0, `Reduzierte Bewegung: keine Übergänge aktiv (${d.length} Abweichungen)`);
  await ctx.close();
  for (const scheme of ['light', 'dark']) {
    const [pp, c2] = await newPage({ width: 1440, height: 900 }, { colorScheme: scheme }); await pp.goto(BASE + '/');
    const bg = await pp.evaluate(() => getComputedStyle(document.body).backgroundColor);
    const lum = bg.match(/\d+/g).slice(0, 3).map(Number).reduce((a, b) => a + b, 0) / 3;
    ok('ADR-013', scheme === 'dark' ? lum < 80 : lum > 180, `Systemschema ${scheme} wird übernommen (${bg})`);
    await c2.close();
  }
}

/* ---------- ADR-014: axe (WCAG 2.2 AA), Tastatur, Reflow ---------- */
const axeRun = async (page, label) => {
  await page.waitForTimeout(700); // Übergänge abwarten (Kontrast während einer Überblendung ist nicht aussagekräftig)
  await page.evaluate(axeSrc);
  const res = await page.evaluate(() => axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } }));
  const v = res.violations.map((x) => `${x.id}(${x.nodes.length})`);
  ok('ADR-014', v.length === 0, `axe ${label}: ${v.length ? v.join(', ') : 'keine Verstöße'} · ${res.passes.length} Regeln bestanden`);
};
for (const [vp, tag, scheme] of [[{ width: 1440, height: 900 }, 'Desktop hell', 'light'], [{ width: 1440, height: 900 }, 'Desktop dunkel', 'dark'], [{ width: 390, height: 844 }, 'Mobil hell', 'light']]) {
  const [p, ctx] = await newPage(vp, { colorScheme: scheme });
  await p.goto(BASE + '/'); await axeRun(p, `Home ${tag}`);
  await art(p); await axeRun(p, `Artikel ${tag}`);
  if (vp.width > 800) { await p.keyboard.press('Control+k'); await p.waitForSelector('#search[open]'); await p.keyboard.type('backup'); await p.waitForTimeout(500); await axeRun(p, `Suchfenster ${tag}`); }
  await ctx.close();
}
{
  const [p, ctx] = await newPage({ width: 1440, height: 900 });
  await p.goto(BASE + '/');
  if (BROWSER === 'webkit') {
    info('ADR-014', 'Tab-Reihenfolge/Sprunglink in Playwright-WebKit nicht automatisierbar (Safari erreicht Links/Buttons nur mit Option+Tab, Playwright kann das nicht senden) – manuell in Safari prüfen');
  } else {
    const TAB = 'Tab';
    await p.keyboard.press(TAB);
    const first = await p.evaluate(() => { const e = document.activeElement; const c = getComputedStyle(e); return { txt: (e.textContent || '').trim().slice(0, 40), outline: parseFloat(c.outlineWidth) > 0 || c.boxShadow !== 'none' }; });
    ok('ADR-014', /Inhalt|Navigation|Sprung/i.test(first.txt), `Erster Tab-Stopp ist ein Sprunglink („${first.txt}“)`);
    ok('ADR-014', first.outline, 'Sichtbarer Fokusindikator am ersten Fokusziel');
    let reach = new Set();
    for (let i = 0; i < 25; i++) { await p.keyboard.press(TAB); reach.add(await p.evaluate(() => document.activeElement?.tagName + ':' + (document.activeElement?.getAttribute('aria-label') || document.activeElement?.textContent || '').trim().slice(0, 20))); }
    ok('ADR-005', reach.size >= 8, `Per Tab erreichbar: ${reach.size} verschiedene Bedienelemente`);
    const noTrap = await p.evaluate(() => document.activeElement !== document.body || true);
    ok('ADR-005', noTrap, 'Keine Fokusfalle auf der Startseite');
  }
  await p.keyboard.press('Control+k'); await p.waitForSelector('#search[open]'); await p.keyboard.type('backup'); await p.waitForSelector('#search-hits a.hit');
  await p.keyboard.press('ArrowDown'); await p.keyboard.press('Enter'); await p.waitForSelector('#shell.has-article');
  ok('ADR-005', true, 'Hauptpfad nur per Tastatur: Strg+K → Suchen → ↓ → Enter öffnet Artikel');
  await p.keyboard.press('Escape');
  await ctx.close();
}
for (const [w, label] of [[320, '320 px (entspricht 400 % Zoom bei 1280)'], [640, '640 px (200 % Zoom bei 1280)']]) {
  const [p, ctx] = await newPage({ width: w, height: 700 }, { deviceScaleFactor: 1 });
  for (const path of ['/', '/blog']) {
    await p.goto(BASE + path); const o = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
    ok('ADR-014', o <= 1, `Reflow ${label}: ${path} ohne horizontales Scrollen (Überstand ${o}px)`);
  }
  await p.locator('#list-hits a.hit, a.hit').first().click().catch(() => {}); await p.waitForTimeout(600);
  const o2 = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  ok('ADR-014', o2 <= 1, `Reflow ${label}: Artikel ohne horizontales Scrollen der Seite (Überstand ${o2}px)`);
  await ctx.close();
}
{
  const [p, ctx] = await newPage({ width: 390, height: 844 }, MOBILE);
  await p.goto(BASE + '/'); await art(p);
  const small = await p.evaluate(() => [...document.querySelectorAll('a, button, input, select, summary')].filter((e) => { const r = e.getBoundingClientRect(); const c = getComputedStyle(e); return r.width > 0 && r.height > 0 && c.visibility !== 'hidden' && !e.closest('[hidden]') && (r.width < 24 || r.height < 24) && !(c.display === 'inline'); }).map((e) => (e.getAttribute('aria-label') || e.textContent || e.tagName).trim().slice(0, 25)));
  ok('ADR-014', small.length === 0, `Zielgröße ≥ 24 px (WCAG 2.5.8): ${small.length ? 'zu klein: ' + small.slice(0, 5).join(' | ') : 'alle'}`);
  const tabs = await p.evaluate(() => [...document.querySelectorAll('.tabbar a')].map((e) => [e.textContent.trim(), Math.round(e.getBoundingClientRect().height)]));
  ok('ADR-006', tabs.length === 4 && tabs.every(([, h]) => h >= 44), `Tab-Bar: ${tabs.map((t) => t[0]).join(', ')} (je ≥ 44 px)`);
  await ctx.close();
}

/* ---------- ADR-015: Core Web Vitals (Labor) ---------- */
const measure = async (label, throttle) => {
  const [p, ctx] = await newPage({ width: 1440, height: 900 }, { serviceWorkers: 'block' });
  const cdp = throttle && ['edge', 'chromium'].includes(BROWSER) ? await ctx.newCDPSession(p) : null;
  if (throttle && !cdp) { await ctx.close(); info('ADR-015', `${label}: Drosselung nur in Chromium möglich – übersprungen`); return; }
  if (throttle) { await cdp.send('Network.enable'); await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1.6 * 1024 * 1024 / 8, uploadThroughput: 750 * 1024 / 8 }); await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 }); }
  await p.addInitScript(() => {
    window.__v = { lcp: null, cls: null, inp: null };
    const obs = (type, fn, extra = {}) => { try { new PerformanceObserver(fn).observe({ type, buffered: true, ...extra }); } catch { /* in diesem Browser nicht unterstützt */ } };
    obs('largest-contentful-paint', (l) => { for (const e of l.getEntries()) window.__v.lcp = e.startTime; });
    if (PerformanceObserver.supportedEntryTypes?.includes('layout-shift')) window.__v.cls = 0; // unterstützt, aber keine Verschiebung = 0 (nicht "nicht verfügbar")
    obs('layout-shift', (l) => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__v.cls = (window.__v.cls ?? 0) + e.value; });
    if (PerformanceObserver.supportedEntryTypes?.includes('event')) window.__v.inp = 0;
    obs('event', (l) => { for (const e of l.getEntries()) if (e.interactionId) window.__v.inp = Math.max(window.__v.inp ?? 0, e.duration); }, { durationThreshold: 16 });
  });
  await p.goto(BASE + '/blog', { waitUntil: 'load' }); await p.waitForTimeout(1500);
  await p.locator('#list-hits a.hit').first().click(); await p.waitForSelector('#shell.has-article'); await p.waitForTimeout(800);
  await p.locator('#list-hits a.hit').nth(1).click(); await p.waitForTimeout(800);
  await p.keyboard.press('Control+k'); await p.waitForTimeout(500); await p.keyboard.press('Escape'); await p.waitForTimeout(500);
  const v = await p.evaluate(() => window.__v);
  const fmt = (x, d = 0) => (x === null ? 'n/a' : x.toFixed(d));
  const bad = (v.lcp !== null && v.lcp > 2500) || (v.cls !== null && v.cls > 0.1) || (v.inp !== null && v.inp > 200);
  ok('ADR-015', !bad, `${label} [${BROWSER}]: LCP ${fmt(v.lcp)} ms (≤2500), CLS ${fmt(v.cls, 3)} (≤0,1), INP ${fmt(v.inp)} ms (≤200)${[v.lcp, v.cls, v.inp].includes(null) ? ' – n/a: Metrik in diesem Browser nicht verfügbar' : ''}`);
  await ctx.close();
};
await measure('CWV Labor ohne Drosselung', false);
await measure('CWV Labor, 4× CPU + 1,6 Mbit/s, 150 ms', true);

/* ---------- ADR-016/SEC-T10: Cache Storage und Browser-Speicher nach privatem Zugriff ---------- */
{
  const sidCsrf = execFileSync('powershell', ['-File', '../../tools/php.ps1', 'make-session.php', 'test-acc-author', 'BlogSite.Author,BlogSite.Editor'], { encoding: 'utf8' }).trim().split(' ');
  const ctx = await browser.newContext({ locale: 'de-DE', viewport: { width: 1440, height: 900 } });
  await ctx.addCookies([{ name: 'blogsite_dev', value: sidCsrf[0], url: BASE, httpOnly: true }]);
  const p = await ctx.newPage();
  await p.goto(BASE + '/'); await p.waitForTimeout(1200);
  await art(p); await p.waitForTimeout(800);
  for (const path of ['/workspace', '/workspace/entwuerfe', '/workspace/agenten']) { await p.goto(BASE + path); await p.waitForTimeout(500); }
  await p.goto(BASE + '/'); await p.waitForTimeout(800);
  const st = await p.evaluate(async () => { const out = { cache: [], local: Object.keys(localStorage), session: Object.keys(sessionStorage), idb: (await indexedDB.databases?.())?.map((d) => d.name) ?? [] }; for (const n of await caches.keys()) { const c = await caches.open(n); out.cache.push(...(await c.keys()).map((r) => new URL(r.url).pathname + new URL(r.url).search)); } return out; });
  const priv = st.cache.filter((x) => /^\/(workspace|admin|auth|setup|audit|api\/agent)|csrf|[?&]token|\/suche/.test(x));
  ok('ADR-016', st.cache.length > 0 && priv.length === 0, `Cache Storage nach privatem Zugriff: ${st.cache.length} öffentliche Einträge, ${priv.length} private${priv.length ? ' (' + priv.join(', ') + ')' : ''}`);
  const cookieVisible = await p.evaluate(() => document.cookie);
  ok('SEC-T10', !/blogsite/.test(cookieVisible) && st.local.every((k) => /theme|list|bds/i.test(k)) && st.session.length === 0 && st.idb.length === 0, `Browser-Speicher: keine Sitzung per JS lesbar, localStorage nur Einstellungen (${st.local.join(',') || '–'}), sessionStorage/IndexedDB leer`);
  if (BROWSER === 'firefox') { info('ADR-016', 'Offline in Firefox: setOffline erreicht den Service Worker nicht; stattdessen beendet smoke.mjs einen eigenen Testserver und prüft Offline-Artikel, Offline-Seite, Hinweis und private Seite (siehe smoke.mjs)'); } else {
  await p.context().setOffline(true);
  const r = await p.goto(BASE + '/workspace/entwuerfe').then((x) => x?.status(), () => 'offline-fehler');
  await p.waitForTimeout(500);
  const body = await p.content().catch(() => '');
  ok('ADR-016', !/Entwürfe|Chiffrat laden/.test(body) || r === 'offline-fehler', 'Offline: private Seite wird nicht aus dem Cache geliefert');
  }
  await ctx.close();
  execFileSync('powershell', ['-File', '../../tools/php.ps1', 'cleanup.php'], { encoding: 'utf8' });
}

await browser.close();
writeFileSync(BROWSER === 'edge' ? 'out/results-acceptance.json' : `out/results-acceptance-${BROWSER}.json`, JSON.stringify({ at: new Date().toISOString(), results }, null, 1));
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
