// Browser-Durchlauf: /admin/kostenmatrix – einspielen (gültig/ungültig), aktivieren, Download, Lesender ohne Schreibrechte – Desktop und Mobil
// (Dev-Server 8765, synthetische Sitzung "test-…", räumt auf).
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chromium } from 'playwright-core';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const [sid] = php('make-session.php', 'test-cm-admin-' + Date.now(), 'BlogSite.Admin').split(' ');
const [sidRead] = php('make-session.php', 'test-cm-read-' + Date.now(), 'BlogSite.Reader').split(' ');
const good = readFileSync('../../agent/pricing/cost-matrix.json', 'utf8');
const second = JSON.stringify({ ...JSON.parse(good), retrievedAt: '2099-01-02' });
const browser = await chromium.launch({ channel: 'msedge' });
const mk = async (sidv, w, h, touch) => { const c = await browser.newContext({ viewport: { width: w, height: h }, hasTouch: touch }); await c.addCookies([{ name: '__Host-blogsite', value: sidv, domain: '127.0.0.1', path: '/', secure: true }]); return c.newPage(); };
const text = (p) => p.locator('main').innerText();
const overflow = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
try {
  for (const [name, w, h, touch] of [['Desktop', 1280, 900, false], ['Mobil', 390, 800, true]]) {
    php('cleanup.php');
    const page = await mk(sid, w, h, touch); const errs = []; page.on('pageerror', (e) => errs.push(String(e)));
    await page.goto(`${WS}/admin/kostenmatrix`); await page.waitForLoadState('networkidle');
    ok(/Kostenmatrix/.test(await text(page)) && /Neue Version einspielen/.test(await text(page)), `${name}: Seite lädt`);
    // ungültig
    await page.locator('details summary').click(); await page.fill('textarea[name=json]', '{"schemaVersion":1}');
    await page.click('button:has-text("Prüfen und einspielen")'); await page.waitForLoadState('networkidle');
    ok(/schemaVersion|currency|retrievedAt|providers|sources/i.test(await text(page)) && (await page.locator('[role=alert]').count()) > 0, `${name}: ungültige Datei wird mit Fehlern abgelehnt`);
    // gültig per Datei
    await page.goto(`${WS}/admin/kostenmatrix`);
    await page.setInputFiles('input[name=datei]', '../../agent/pricing/cost-matrix.json');
    await page.click('button:has-text("Prüfen und einspielen")'); await page.waitForLoadState('networkidle');
    ok(/OpenAI/i.test(await text(page)) && /Anthropic/i.test(await text(page)) && /Google/i.test(await text(page)), `${name}: gültige Datei aktiv, Anbietertabelle sichtbar`);
    // zweite Version per Text, danach Rückfall
    await page.locator('details summary').click(); await page.fill('textarea[name=json]', second);
    await page.click('button:has-text("Prüfen und einspielen")'); await page.waitForLoadState('networkidle');
    ok(/2099-01-02/.test(await text(page)), `${name}: neue Version aktiv`);
    await page.locator('button:has-text("Aktivieren")').first().click(); await page.waitForLoadState('networkidle');
    ok(!/2099-01-02/.test((await text(page)).split('Versionen')[0]), `${name}: Rückfall auf ältere Version aktiv`);
    const dl = await page.request.get(`${WS}/admin/kostenmatrix/download`);
    const body = await dl.text();
    ok(dl.status() === 200 && JSON.parse(body).schemaVersion === 1, `${name}: Download liefert gültiges JSON`);
    ok((await overflow(page)) <= 1, `${name}: kein horizontales Überlaufen`);
    ok(errs.length === 0, `${name}: keine Skriptfehler ${errs.join('|')}`);
    if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}/kostenmatrix-${name}.png`, fullPage: true });
    // nur lesen: sichtbar, aber ohne Einspielen/Aktivieren
    const rp = await mk(sidRead, w, h, touch); const r = await rp.goto(`${WS}/admin/kostenmatrix`);
    ok(r.status() === 403 || r.status() === 200 || r.status() === 302, `${name}: Leser-Antwort ${r.status()}`);
    if (r.status() === 200) ok((await rp.locator('button:has-text("Prüfen und einspielen")').count()) === 0 && (await rp.locator('button:has-text("Aktivieren")').count()) === 0, `${name}: Leser ohne Schreibknöpfe`);
    const unauth = await browser.newContext(); const ur = await unauth.request.post(`${WS}/admin/kostenmatrix/hochladen`, { form: { json: good }, maxRedirects: 0 });
    ok([302, 401, 403].includes(ur.status()), `${name}: Einspielen ohne Sitzung abgelehnt (${ur.status()})`);
  }
} finally { php('cleanup.php'); await browser.close(); }
console.log(failed ? `${failed} FEHLER` : 'ALLE BESTANDEN');
process.exit(failed ? 1 : 0);
