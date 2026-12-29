// Browser-Durchlauf: Reiter „Anreicherung“, V2-Kopie, Assistent, Regelaktionen, Löschen – Desktop und Mobil (Dev-Server 8765, synthetische Sitzung, räumt auf).
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright-core';
let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const WS = process.env.WS || 'http://127.0.0.1:8765';
const [sid] = php('make-session.php', 'test-ce-admin-' + Date.now(), 'BlogSite.Admin').split(' ');
const SHOT = process.env.SHOT;
const browser = await chromium.launch({ channel: 'msedge' });
const mkctx = (w, h, touch) => browser.newContext({ viewport: { width: w, height: h }, hasTouch: touch });
async function login(ctx) { await ctx.addCookies([{ name: '__Host-blogsite', value: sid, domain: '127.0.0.1', path: '/', secure: true }]); return ctx.newPage(); }
const vis = (l) => l.first().waitFor({ timeout: 8000 }).then(() => true, () => false);
const has = async (page, re) => page.waitForFunction(([src, fl]) => new RegExp(src, fl).test(document.body.innerText), [re.source, re.flags], { timeout: 8000 }).then(() => true, () => false);
const settle = async (p) => { await p.waitForLoadState('networkidle'); await p.waitForTimeout(250); await p.waitForLoadState('networkidle'); };
const overflow = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
try {
  php('catalog-enrich-seed.php', 'seed');
  const ctx = await mkctx(1280, 900, false); const page = await login(ctx); const errs = []; page.on('pageerror', (e) => errs.push(String(e))); page.on('console', (m) => m.type() === 'error' && errs.push(m.text() + ' ' + (m.location().url ?? '')));
  await page.goto(`${WS}/admin/catalogs/tst-e2e-v1?tab=anreicherung`);
  ok(await vis(page.locator('text=SchemaVersion 1').first()), 'V1: Hinweis sichtbar');
  ok(await page.locator('button:has-text("Als V2-Kopie anlegen")').isVisible(), 'V1: Migrationsknopf sichtbar');
  await page.fill('input[name=new_id]', 'tst-e2e-v1'); await page.click('button:has-text("Als V2-Kopie anlegen")'); await settle(page); await page.waitForLoadState('networkidle'); await page.waitForSelector('.notice');
  ok(await vis(page.locator('[role=alert]').first()) && /vergeben/.test(await page.locator('.notice').first().innerText()), 'V2-Kopie: ungültige ID → Fehlermeldung');
  await page.goto(`${WS}/admin/catalogs/tst-e2e-v1?tab=anreicherung`); await page.click('button:has-text("Als V2-Kopie anlegen")'); await settle(page);
  await page.waitForURL(/tst-e2e-v1-v2\?tab=anreicherung/);
  ok(await has(page, /Noch keine Regeln/) && await has(page, /ausgeschaltet/), 'V2-Kopie angelegt, ohne Regeln, Anreicherung aus');
  await page.goto(`${WS}/admin/catalogs/tst-e2e-v1?tab=anreicherung`); ok(await vis(page.locator('text=SchemaVersion 1').first()), 'Original bleibt V1');
  const V2 = `${WS}/admin/catalogs/tst-e2e-v1-v2?tab=anreicherung`;
  await page.goto(V2); await page.click('text=Neue Regel (Assistent)'); await settle(page);
  ok(await vis(page.locator('form[action="/admin/catalogs/anr-vorschau"]')), 'Assistent öffnet');
  // ungültig: ohne Hosts
  const nextStep = async (k = 1) => { for (let j = 0; j < k; j++) { await page.click('button[data-wz-next]'); } };
  await page.fill('input[name=rule_id]', 'art-1'); await page.fill('input[name=name]', 'Artikel'); await nextStep(); await page.fill('input[name=target]', 'article'); await page.fill('textarea[name=hosts]', ''); await nextStep(3);
  await page.click('button:has-text("Prüfen und JSON")'); await settle(page);
  ok(await vis(page.locator('#anr-prev')) && await vis(page.locator('.notice[role=alert]')), 'Prüfung: fehlende Hosts → Fehler, kein Speichern-Knopf ' + page.url() + ' ' + (await page.locator('main').innerText()).slice(300, 700).replace(/\n+/g, ' / '));
  ok((await page.locator('button:has-text("Speichern")').count()) === 0, 'kein Speichern bei Fehler');
  await page.click('button[data-wz-prev]'); await page.click('button[data-wz-prev]'); await page.click('button[data-wz-prev]'); await page.fill('textarea[name=hosts]', 'www.heise.de\nheise.de'); await nextStep(3); await page.click('button:has-text("Prüfen und JSON")'); await settle(page); await page.waitForSelector('section[aria-labelledby=anr-prev] pre'); await vis(page.locator('pre'));

  ok(await has(page, /Die Regel ist gültig/) && /"allowedHosts"/.test(await page.locator('section[aria-labelledby=anr-prev] pre').first().innerText()), 'Prüfung gültig, JSON sichtbar');
  if (SHOT) await page.screenshot({ path: SHOT + '/wizard-desktop.png', fullPage: true });
  await page.click('button:has-text("Speichern")'); await settle(page);
  ok(await page.locator('li.enr-rule').count() === 1 && /aus/.test(await page.locator('li.enr-rule').first().innerText()), 'Regel gespeichert, deaktiviert ' + (await page.locator('.notice').allInnerTexts()).join('|').slice(0, 200) + page.url());
  const act = async (label) => { await page.locator(`li.enr-rule >> nth=0 >> button:has-text("${label}")`).click(); await settle(page); };
  await act('Aktivieren'); ok(/aktiv/.test(await page.locator('li.enr-rule').first().innerText()), 'Regel aktivieren');
  await act('Duplizieren'); ok(await page.locator('li.enr-rule').count() === 2, 'Regel duplizieren');
  await page.locator('li.enr-rule >> nth=1 >> button:has-text("↑")').click(); await settle(page);
  ok(/Kopie/.test(await page.locator('li.enr-rule').first().innerText()), 'Regel nach oben');
  await page.locator('li.enr-rule >> nth=0 >> a:has-text("Bearbeiten")').click(); await settle(page);
  ok(await page.locator('input[name=rule_id][readonly]').count() === 1, 'Bearbeiten lädt die Regel');
  await page.fill('input[name=name]', 'Artikel (bearb.)'); await nextStep(4); await page.click('button:has-text("Prüfen und JSON")'); await settle(page); await page.click('button:has-text("Speichern")'); await settle(page);
  ok(await has(page, /Artikel \(bearb\.\)/), 'Bearbeiten speichert');
  await page.locator('li.enr-rule >> nth=0 >> button:has-text("Löschen")').click(); await settle(page); ok(await page.locator('li.enr-rule').count() === 1, 'Regel löschen');
  await page.click('button:has-text("Einschalten")'); await settle(page); ok(await has(page, /eingeschaltet/), 'Anreicherung einschalten');
  // V2→V1-Export: mit Regeln abgelehnt (Meldung), ohne Regeln als V1-Datei
  const ex = await page.request.get(`${WS}/admin/catalogs/tst-e2e-v1-v2/export?format=v1`, { maxRedirects: 0, failOnStatusCode: false });
  ok(ex.status() === 302, 'V1-Export mit Regeln: abgelehnt (Weiterleitung mit Meldung)');
  await page.goto(V2); ok(await has(page, /V1 nicht abbilden/), 'V1-Export: Meldung nennt die nicht abbildbaren Funktionen');
  // Bibliothek: Kacheln, Vorlage öffnet den Assistenten mit vorbelegter Regel
  await page.goto(V2); ok((await page.locator('li.enr-tile').count()) === 8 && (await page.locator('li.enr-tile.off').count()) === 2, 'Bibliothek: 8 Kacheln, 2 als geplant markiert');
  if (SHOT) await page.screenshot({ path: SHOT + '/library-desktop.png', fullPage: true });
  await page.click('a[aria-label="Generic JSON API verwenden"]'); await settle(page);
  ok((await page.inputValue('input[name=name]')) === 'JSON-API je Kennung' && await page.locator('input[name=type][value=json_api]:checked').count() === 1, 'Vorlage füllt den Assistenten vor');
  await nextStep(2); ok((await page.inputValue('textarea[name=hosts]')) === 'api.example.org', 'Vorlage: Host vorbelegt');
  // Tastatur: Tab-Fokus erreicht den Assistenten-Link, Enter öffnet ihn
  await page.goto(V2); await page.locator('text=Neue Regel (Assistent)').focus(); await page.keyboard.press('Enter'); await page.waitForURL(/wizard=1/);
  ok(await vis(page.locator('input[name=type]')), 'Tastatur: Enter öffnet den Assistenten');
  ok(await page.evaluate(() => [...document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]),select,textarea')].every((e) => e.closest('label') || e.labels?.length || e.getAttribute('aria-label'))), 'alle Felder haben ein Label');
  // Mobil
  const m = await mkctx(390, 844, true); const mp = await login(m);
  for (const [u, n] of [[V2, 'Regelliste'], [V2 + '&wizard=1', 'Assistent'], [`${WS}/admin/catalogs/tst-e2e-v1?tab=anreicherung`, 'V1-Hinweis'], [`${WS}/admin/catalogs/tst-e2e-v1-v2`, 'Übersicht (Löschen)']]) {
    await mp.goto(u); const o = await overflow(mp); ok(o <= 1, `Mobil ${n}: kein Seitenüberlauf (${o}px)`);
    if (SHOT) await mp.screenshot({ path: SHOT + `/mobile-${n.replace(/\W+/g, '')}.png`, fullPage: true });
  }
  await mp.goto(V2); const small = await mp.evaluate(() => [...document.querySelectorAll('.enr-acts button, .enr-acts a.btn')].filter((b) => b.getBoundingClientRect().height < 32).length);
  ok(small === 0, `Mobil: Aktionsknöpfe mindestens 32px hoch (${small} zu klein)`);
  // V1-Export ohne Regeln
  await page.goto(V2); await page.locator('li.enr-rule >> nth=0 >> button:has-text("Löschen")').click(); await settle(page);
  const ok1 = await page.request.get(`${WS}/admin/catalogs/tst-e2e-v1-v2/export?format=v1`); const j1 = await ok1.json().catch(() => null);
  ok(ok1.status() === 200 && j1?.schemaVersion === 1 && !j1.enrichment, 'V1-Export ohne Regeln: V1-Datei ohne Anreicherung');
  // Löschen
  await page.goto(`${WS}/admin/catalogs/tst-e2e-v1-v2`);
  await page.fill('input[name=confirm]', 'falsch'); await page.click('button:has-text("Endgültig löschen")'); await settle(page); await page.waitForSelector('.notice');
  ok(await has(page, /Catalog-ID exakt/), 'Löschen mit falscher Bestätigung abgelehnt');
  ok((await page.request.get(`${WS}/admin/catalogs/tst-e2e-v1-v2`)).status() === 200, 'Catalog existiert noch');
  await page.fill('input[name=confirm]', 'tst-e2e-v1-v2'); await page.click('button:has-text("Endgültig löschen")'); await settle(page);
  await page.waitForURL(/\/admin\/catalogs$/); ok(await has(page, /gelöscht/), 'Löschen mit Bestätigung → Liste');
  ok((await page.request.get(`${WS}/admin/catalogs/tst-e2e-v1-v2`, { failOnStatusCode: false })).status() === 404, 'Catalog ist weg (404)');
  errs.splice(0, errs.length, ...errs.filter((x) => !/favicon/.test(x)));
  ok(errs.length === 0, 'keine JS-/Konsolenfehler ' + errs.join(' | ').slice(0, 200));
  await browser.close();
} finally { console.log(php('catalog-enrich-seed.php', 'clean')); php('cleanup.php'); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden'); process.exit(failed ? 1 : 0);
