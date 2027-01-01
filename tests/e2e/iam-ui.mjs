// E2E (Identity und Access, ADR-IAM-016): Seite, Tabs, Simulator, Zugriffsschutz und abgelehnte Selbstprivilegierung im Browser (Desktop/Mobil/Tastatur).
// Eigener PHP-Server auf Port 8774 (Dev-Server 8765 bleibt unberührt); nur synthetische Sitzungen (tst-e2e-iam-*). Es wird keine Konfiguration gespeichert (nur Ansicht, Simulation und eine abgelehnte Änderung).
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import { chromium } from 'playwright-core';
const PORT = 8774, WS = `http://127.0.0.1:${PORT}`; const ROOT = new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
const HERE = new URL('.', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
let failed = 0; const results = []; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); results.push({ name: m, status: c ? 'PASS' : 'FAIL' }); if (!c) failed++; };
const env = { ...process.env, APP_URL: WS };
const php = (...a) => execFileSync('powershell', ['-NoProfile', '-File', ROOT + 'tools/php.ps1', ...a], { encoding: 'utf8', env, cwd: HERE }).trim();
const send = (path) => new Promise((res, rej) => { const q = http.request({ host: '127.0.0.1', port: PORT, path, method: 'GET', headers: { connection: 'close' } }, (r) => { r.resume(); r.on('end', () => res(r.statusCode)); }); q.on('error', rej); q.end(); });
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
let browser; let blocked = false;
try {
  for (let i = 0; i < 40; i++) { try { await send('/'); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  const [sidA] = php('make-session.php', 'tst-e2e-iam-admin', 'BlogSite.Admin').split(' '); const [sidM] = php('make-session.php', 'tst-e2e-iam-mcp', 'BlogSite.McpAdmin').split(' ');
  try { browser = await chromium.launch({ channel: 'msedge' }); } catch (e) { console.log('BLOCKED Voraussetzung fehlt: Microsoft Edge nicht startbar (' + String(e.message).split('\n')[0] + ')'); blocked = true; throw e; }
  const mk = async (sid, w = 1280, h = 900) => { const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: 'blogsite_dev', value: sid, domain: '127.0.0.1', path: '/', secure: false, httpOnly: true }]); return [ctx, await ctx.newPage()]; };
  const noOverflow = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth <= 1);
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobil']]) {
    const [ctx, p] = await mk(sidA, w, h);
    for (const tab of ['uebersicht', 'mapping', 'matrix', 'benutzer', 'clients', 'simulator', 'historie']) {
      const r = await p.goto(`${WS}/admin/identity-access?tab=${tab}`);
      ok(r.status() === 200 && await p.locator('h1', { hasText: 'Identity und Access' }).count() === 1, `${n}: Tab ${tab} lädt`);
      ok(await noOverflow(p), `${n}: Tab ${tab} ohne Seitenüberlauf`);
    }
    await p.goto(`${WS}/admin/identity-access?tab=matrix`);
    ok(await p.locator('input[name="grant[mcp.manage][]"]').count() > 0 && await p.locator('tr:has(code:text-is("publish"))').locator('input[type=checkbox]').count() === 0, `${n}: Matrix editierbar nur für konfigurierbare Berechtigungen, Veröffentlichen gesperrt`);
    await p.goto(`${WS}/admin/identity-access?tab=simulator&sim=1&roles[]=BlogSite.McpAdmin&perm=workload.manage&client=`);
    ok(/Verweigert/.test(await p.locator('main').innerText()) && /Workload/i.test(await p.locator('main').innerText()), `${n}: Simulator erklärt Ausschlussgrund`);
    await p.goto(`${WS}/admin/identity-access?tab=simulator&sim=1&roles[]=BlogSite.Admin&perm=mcp.manage`);
    ok(/Erlaubt/.test(await p.locator('main').innerText()), `${n}: Simulator zeigt Erlaubnis`);
    await p.goto(`${WS}/admin/identity-access?tab=simulator&sim=1&perm=workload.manage&client=`);
    ok(/Verweigert/.test(await p.locator('main').innerText()) && /Angenommene Rollen: keine/.test(await p.locator('main').innerText()), `${n}: Simulator rechnet auch ohne Rollen (alles verweigert)`);
    await p.goto(`${WS}/admin/identity-access?tab=simulator`);
    ok(await p.locator('select[name=user] option').count() >= 2, `${n}: Simulator bietet bekannte Personen zur Auswahl`);
    await p.selectOption('select[name=user]', { index: 1 }); await p.selectOption('select[name=perm]', 'workload.manage'); await p.locator('button', { hasText: 'Simulieren' }).click();
    ok(/Erlaubt|Verweigert/.test(await p.locator('main').innerText()) && /Angenommene Rollen/.test(await p.locator('main').innerText()), `${n}: Simulation mit ausgewählter Person liefert Ergebnis`);
    await p.goto(`${WS}/admin/identity-access?tab=mapping`);
    ok(await p.locator('input[type=text], input:not([type])').count() === 0 || await p.locator('input[name="claim[]"]:not([type=hidden])').count() === 0, `${n}: Mapping ohne freie Texteingabe`);
    if (n === 'desktop') {
      await p.goto(`${WS}/admin/identity-access?tab=matrix`);
      const cb = p.locator('input[name="grant[audit.read][]"][value="BlogSite.Admin"]');
      ok(await cb.count() === 1, 'Matrix: Administrator-Zelle bei audit.read ist bearbeitbar (Standard: nein)');
      await cb.focus(); await p.keyboard.press('Space');
      await p.fill('input[name=note]', 'E2E Selbstprivilegierung prüfen'); await p.locator('button', { hasText: 'Matrix speichern' }).click();
      ok(/Selbstprivilegierung/.test(await p.locator('body').innerText()), 'Selbstprivilegierung wird im Browser abgelehnt (nichts gespeichert)');
      await p.goto(`${WS}/admin/identity-access?tab=historie`);
      ok(/Noch keine eigene Konfiguration|aktiv/.test(await p.locator('main').innerText()), 'Historie bleibt unverändert');
    }
    await ctx.close();
  }
  const [c2, p2] = await mk(sidM);
  const r2 = await p2.goto(`${WS}/admin/identity-access`); ok(r2.status() === 403, 'MCP-Administrator ohne Rolle Admin: Seite verweigert (403)');
  await c2.close();
  const [c3, p3] = await mk('ungueltig'); const r3 = await p3.goto(`${WS}/admin/identity-access`); ok(/auth\/login|anmeld/i.test(p3.url()) || r3.status() === 200 && /Anmelden|login/i.test(await p3.locator('body').innerText()), 'Ohne Sitzung: Anmeldung erforderlich'); await c3.close();
} catch (e) { if (!blocked) { console.log('FAIL Ausnahme: ' + e.message); failed++; } }
finally { await browser?.close(); spawnSync('taskkill', ['/PID', String(server.pid), '/T', '/F']); }
console.log(`iam-ui: ${results.filter((r) => r.status === 'PASS').length} PASS, ${failed} FAIL`); process.exit(blocked ? 2 : failed ? 1 : 0);
