// E2E (AP16): Admin-Cockpit „Freigaben“ gegen einen EIGENEN PHP-Server (Port 8769; Dev-Server 8765 bleibt unberührt), synthetische Daten (Besitzer tst-e2e-fg).
// Prüft Desktop und Mobil, Tastatur, Rechte (Editor/anonym), Herkunft/„simuliert“, Hash-Bindung und Entscheidung „Nachbearbeitung“. Aktiviert nie einen Catalog.
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import { writeFileSync, mkdirSync } from 'node:fs';
import { chromium } from 'playwright-core';
const PORT = 8769, WS = `http://127.0.0.1:${PORT}`; const ROOT = new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
let failed = 0; const results = []; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); results.push({ name: m, status: c ? 'PASS' : 'FAIL' }); if (!c) failed++; };
const env = { ...process.env, APP_URL: WS }; // http-Basis ⇒ Sitzungs-Cookie blogsite_dev (nicht __Host-)
const HERE = new URL('.', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
const php = (...a) => execFileSync('powershell', ['-NoProfile', '-File', ROOT + 'tools/php.ps1', ...a], { encoding: 'utf8', env, cwd: HERE }).trim(); // unabhängig vom Arbeitsverzeichnis
const get = (path, cookie) => new Promise((res, rej) => { http.get({ host: '127.0.0.1', port: PORT, path, headers: { connection: 'close', ...(cookie ? { cookie } : {}) } }, (r) => { let d = ''; r.on('data', (c) => (d += c)); r.on('end', () => res({ status: r.statusCode, headers: r.headers, text: d })); }).on('error', rej); });
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
let browser; let blocked = false;
try {
  for (let i = 0; i < 40; i++) { try { await get('/'); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  const draft = php('engineering-seed.php', 'seed'); const t = Date.now();
  const [sid] = php('make-session.php', 'test-fg-admin-' + t, 'BlogSite.Admin').split(' '); const [sidE] = php('make-session.php', 'test-fg-editor-' + t, 'BlogSite.Editor').split(' ');
  const anon = await get('/admin/freigaben'); ok(anon.status === 302, 'anonym: Weiterleitung zur Anmeldung');
  const ed = await get('/admin/freigaben', 'blogsite_dev=' + sidE); ok(ed.status === 403, 'Editor ohne control.view: 403 (war ' + ed.status + ')');
  try { browser = await chromium.launch({ channel: 'msedge' }); } catch (e) { console.log('BLOCKED Voraussetzung fehlt: Microsoft Edge für Playwright nicht startbar (' + String(e.message).slice(0, 80) + ')'); blocked = true; throw e; }
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobil']]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: 'blogsite_dev', value: sid, domain: '127.0.0.1', path: '/', secure: false }]); const p = await ctx.newPage();
    await p.goto(`${WS}/admin/freigaben`);
    ok(await p.locator('h1', { hasText: 'Freigaben' }).count() === 1, `${n}: Überschrift`);
    ok(await p.locator('section[aria-labelledby=h-j] tr', { hasText: 'E2E Apple Security Releases' }).count() === 1, `${n}: Auftrag mit Zustand und Fortschritt gelistet`);
    ok((await p.locator('section[aria-labelledby=h-j]').innerText()).includes('Fixtures/Replay'), `${n}: Modus „Fixtures/Replay“ sichtbar (keine echten Abrufe)`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf (Liste)`);
    await p.goto(`${WS}/admin/freigaben?draft=${draft}`);
    const body = await p.locator('main').innerText();
    ok(/Auftrag und Fortschritt/.test(body) && /Quellenprüfung/.test(body), `${n}: Auftrag, Fortschritt und Quellenprüfung`);
    ok(/vom Agent/.test(body) && /enthält simulierte Stufen/.test(body), `${n}: Herkunft „vom Agent“ und „simuliert“ ausgewiesen`);
    ok(/Offene Befunde/.test(body) && /stage:mcp/.test(body), `${n}: offene Befunde`);
    ok(await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth) <= 1, `${n}: kein Seitenüberlauf (Detail)`);
    ok(await p.locator('button:has-text("Freigeben und aktivieren")').isEnabled(), `${n}: Freigabeaktion vorhanden (nicht blockiert)`);
    // Tastatur: Tab erreicht die Aktionen in sinnvoller Reihenfolge, Fokus sichtbar
    await p.locator('button:has-text("Freigeben und aktivieren")').focus(); await p.keyboard.press('Tab'); const next = await p.evaluate(() => document.activeElement?.tagName + ':' + (document.activeElement?.textContent ?? document.activeElement?.name ?? '').trim().slice(0, 30));
    ok(/INPUT|BUTTON/.test(next), `${n}: Tastatur erreicht die nächste Aktion (${next})`);
    await ctx.close();
  }
  // Entscheidung „Nachbearbeitung“ (hash-gebunden, mit CSRF); aktiviert nichts
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } }); await ctx.addCookies([{ name: 'blogsite_dev', value: sid, domain: '127.0.0.1', path: '/', secure: false }]); const p = await ctx.newPage();
  await p.goto(`${WS}/admin/freigaben?draft=${draft}`); await p.locator('input[name=note]').first().fill('Bitte Live-Test ergänzen'); await p.locator('form[action="/admin/freigaben/nachbessern"] button').click(); await p.waitForLoadState('networkidle');
  ok(php('engineering-seed.php', 'status') === 'rework', 'Nachbearbeitung gesetzt (Status rework); keine Aktivierung');
  { const tt = p.locator('.toast-region .toast'); await tt.first().waitFor({ timeout: 4000 }).catch(() => {}); const txt = await tt.count() ? await tt.first().innerText() : ''; ok(await tt.count() >= 1 && txt.trim().length > 3 && await p.locator('p.notice[data-toast]').first().isHidden(), `Freigabe-Cockpit: Statusmeldung als Toast statt Textblock („${txt.trim().slice(0, 50)}“)`); }
  await ctx.close();
  mkdirSync(`${ROOT}artifacts/capability-coverage`, { recursive: true }); writeFileSync(`${ROOT}artifacts/capability-coverage/freigaben-e2e.json`, JSON.stringify({ generated: new Date().toISOString(), synthetic: true, live: false, port: PORT, browser: 'msedge (Playwright)', checks: results }, null, 2));
} catch (e) { if (!blocked) { console.log('FAIL Ausnahme: ' + e.message); failed++; } }
finally { await browser?.close(); try { php('engineering-seed.php', 'cleanup'); } catch { /* */ } spawnSync('taskkill', ['/PID', String(server.pid), '/T', '/F']); }
console.log(`freigaben-page: ${results.filter((r) => r.status === 'PASS').length} PASS, ${failed} FAIL`); process.exit(blocked ? 2 : failed ? 1 : 0);
