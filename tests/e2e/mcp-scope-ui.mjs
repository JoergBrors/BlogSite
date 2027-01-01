// E2E (MCP Scope Management): MCP-Plattform (Token-Dialog, Profile, Client-Übersicht, Gruppenschalter, Einrichtungsassistent) im Browser (Desktop/Mobil/Tastatur)
// und der OAuth-Ablauf mit/ohne engineering:propose bis zum MCP-Transport. Eigener PHP-Server auf Port 8770 (Dev-Server 8765 bleibt unberührt); nur synthetische Daten
// (Besitzer tst-e2e-scope-*, Client „Tst E2E Client“). Werkzeugfreigaben/Einstellungen werden gesichert und am Ende wiederhergestellt. Keine Live-Abrufe, keine Aktivierung.
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import crypto from 'node:crypto';
import { writeFileSync, mkdirSync } from 'node:fs';
import { chromium } from 'playwright-core';
const PORT = 8770, WS = `http://127.0.0.1:${PORT}`; const ROOT = new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
const HERE = new URL('.', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
let failed = 0; const results = []; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); results.push({ name: m, status: c ? 'PASS' : 'FAIL' }); if (!c) failed++; };
const env = { ...process.env, APP_URL: WS };
const php = (...a) => execFileSync('powershell', ['-NoProfile', '-File', ROOT + 'tools/php.ps1', ...a], { encoding: 'utf8', env, cwd: HERE }).trim();
const send = (path, method, headers, body) => new Promise((res, rej) => { const q = http.request({ host: '127.0.0.1', port: PORT, path, method, headers: { connection: 'close', ...headers, ...(body ? { 'content-length': Buffer.byteLength(body) } : {}) } }, (r) => { let d = ''; r.setEncoding('utf8'); r.on('data', (c) => (d += c)); r.on('end', () => res({ status: r.statusCode, headers: r.headers, text: d })); }); q.on('error', rej); if (body) q.write(body); q.end(); });
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
let browser; let blocked = false; let cid = '';
const b64 = (b) => b.toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const rpc = async (token, method, params) => { const r = await send('/mcp', 'POST', { 'content-type': 'application/json', ...(token ? { authorization: `Bearer ${token}` } : {}) }, JSON.stringify({ jsonrpc: '2.0', id: 1, method, ...(params ? { params } : {}) })); let body = null; try { body = JSON.parse(r.text); } catch { /* */ } return { status: r.status, body, headers: r.headers }; };
try {
  for (let i = 0; i < 40; i++) { try { await send('/', 'GET', {}); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  cid = php('mcp-scope-seed.php', 'seed', WS); const t = Date.now();
  const [sidA] = php('make-session.php', 'tst-e2e-scope-admin', 'BlogSite.Admin').split(' '); const [sidU] = php('make-session.php', 'tst-e2e-scope-author', 'BlogSite.Author').split(' ');
  try { browser = await chromium.launch({ channel: 'msedge' }); } catch (e) { console.log('BLOCKED Voraussetzung fehlt: Microsoft Edge für Playwright nicht startbar (' + String(e.message).split('\n')[0] + ')'); blocked = true; throw e; }
  const mk = async (sid, w = 1280, h = 900) => { const ctx = await browser.newContext({ viewport: { width: w, height: h } }); await ctx.addCookies([{ name: 'blogsite_dev', value: sid, domain: '127.0.0.1', path: '/', secure: false, httpOnly: true }]); return [ctx, await ctx.newPage()]; };
  const noOverflow = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth <= 1);
  for (const [w, h, n] of [[1280, 900, 'desktop'], [390, 844, 'mobil']]) {
    const [ctx, p] = await mk(sidA, w, h);
    await p.goto(`${WS}/admin/mcp-plattform?tab=clients`);
    ok(await p.locator('h1', { hasText: 'MCP-Plattform' }).count() === 1, `${n}: Seite lädt`);
    ok(await p.locator('a', { hasText: /^Einrichtung/ }).count() >= 1, `${n}: Einrichtung aus dem Cockpit erreichbar`);
    const tr = p.locator('article.mc-client', { hasText: 'Tst E2E Client' });
    ok(await tr.count() === 1 && /Nicht erteilt/.test(await tr.innerText()) && /nicht verbunden/.test(await tr.innerText()), `${n}: Client mit Status, Engineering „nicht freigegeben“`);
    ok(await noOverflow(p), `${n}: kein Seitenüberlauf (Plattform)`);
    await p.goto(`${WS}/admin/mcp-plattform#dlg-token`);
    const opts = await p.locator('#dlg-token-profile option').allInnerTexts();
    ok(opts.some((o) => /Autonomous Catalog Engineer/.test(o)) && opts.some((o) => /Catalog Administrator/.test(o)) && opts.some((o) => /Research Reader/.test(o)), `${n}: Token-Dialog bietet Profile (Administrator sieht alle)`);
    await p.goto(`${WS}/admin/mcp-plattform/einrichtung?profile=catalog_engineer`);
    const body = await p.locator('main').innerText();
    ok(/Zusammenfassung: Autonomous Catalog Engineering/.test(body) && /Aufgaben außerhalb von BlogSite/.test(body) && /Entra Admin Center/.test(body), `${n}: Einrichtung zeigt Zusammenfassung und externe Aufgaben`);
    ok(/Gesamt: (?!bereit\.)/.test(body) || /Gesamt: bereit/.test(body), `${n}: Gesamturteil ausgewiesen`);
    ok(!/Gesamt: bereit/.test(body) || !/Runtime nicht erreichbar|Konfiguration nötig/.test(body), `${n}: „bereit“ nie neben offenen Voraussetzungen`);
    ok(await noOverflow(p), `${n}: kein Seitenüberlauf (Einrichtung)`);
    const confirm = p.locator('input[name=confirm]'); ok(await confirm.count() === 1 && await confirm.getAttribute('required') !== null, `${n}: erhöhte Rechte brauchen ausdrückliche Bestätigung (Pflichtfeld)`);
    await confirm.focus(); await p.keyboard.press('Space'); ok(await confirm.isChecked(), `${n}: Bestätigung per Tastatur bedienbar`);
    await ctx.close();
  }
  { const [ctx, p] = await mk(sidU);
    const r = await p.goto(`${WS}/admin/mcp-plattform/einrichtung`); ok(r.status() === 403, 'Autor ohne mcp.manage: Einrichtung 403');
    await p.goto(`${WS}/admin/mcp-plattform#dlg-token`);
    const o2 = await p.locator('#dlg-token-profile option').allInnerTexts(); const sc = await p.locator('#dlg-token input[name="scope[]"]').evaluateAll((l) => l.map((x) => x.value));
    ok(!o2.some((o) => /Engineer|Administrator/.test(o)) && o2.some((o) => /Research Author/.test(o)), 'Autor: nur zulässige Profile (kein Engineering/Admin)');
    ok(sc.includes('drafts:write') && !sc.includes('engineering:propose') && !sc.includes('catalog:admin'), 'Autor: Scopes rollenabhängig (kein engineering/catalog:admin)');
    ok(/nicht verfügbar/.test(await p.locator('#dlg-token').innerText()), 'Autor: fehlende Rechte mit Erklärung'); await ctx.close(); }
  // OAuth: ohne Freigabe → invalid_scope; Freigabe im Cockpit; Zustimmung mit Bestätigung; Token; MCP; Entzug
  const verifier = b64(crypto.randomBytes(40)), challenge = b64(crypto.createHash('sha256').update(verifier).digest());
  const q = (scope) => new URLSearchParams({ response_type: 'code', client_id: cid, redirect_uri: 'https://claude.ai/cb', scope, state: 's1', code_challenge: challenge, code_challenge_method: 'S256', resource: WS + '/mcp' }).toString();
  const [ctx, p] = await mk(sidA);
  let r = await p.goto(`${WS}/oauth/authorize?${q('articles:read engineering:propose')}`); ok(r.status() === 400 && /ungültig/.test(await p.locator('body').innerText()), 'OAuth: Engineering ohne Clientfreigabe wird abgelehnt (400)');
  r = await p.goto(`${WS}/oauth/authorize?${q('articles:read catalog:admin')}`); ok(r.status() === 400, 'OAuth: catalog:admin wird nie vergeben (400)');
  await p.goto(`${WS}/admin/mcp-plattform?tab=clients`); await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).locator('form[action="/admin/mcp-plattform/client-engineering"] button[type=submit]').first().click();
  ok(php('mcp-scope-seed.php', 'approved') === '1', 'Cockpit: Engineering-Freigabe für den Client gesetzt');
  ok(/Erteilt/.test(await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).innerText()) && /tab=clients/.test(p.url()), 'Client-Karte zeigt „Erteilt“; Bereich bleibt nach der Aktion erhalten');
  // Zentrale Statusmeldung (Toast): fixiert, auch bei gescrollter Seite sichtbar, mit Aktion, schließbar; ohne JavaScript im Seitenfluss
  { const tt = p.locator('.toast-region .toast-ok'); await tt.first().waitFor({ timeout: 4000 }).catch(() => {});
    ok(await tt.count() === 1 && /Engineering für den Client freigegeben/.test(await tt.innerText()), 'Toast: Erfolgsmeldung als Overlay');
    await p.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    const bb = await tt.boundingBox(); const vp = p.viewportSize();
    ok(!!bb && bb.y >= 0 && bb.y + bb.height <= vp.height && bb.x >= 0 && bb.x + bb.width <= vp.width, 'Toast: bei gescrollter Seite vollständig im sichtbaren Bereich');
    ok(await p.locator('p.notice[data-toast]').first().isHidden(), 'Toast: Seitenfluss-Meldung nicht doppelt sichtbar');
    ok(await tt.locator('a.toast-action').getAttribute('href') === '/admin/mcp-plattform/einrichtung', 'Toast: direkte Aktion „Einrichtung öffnen“');
    await p.screenshot({ path: 'out/toast-desktop.png' });
    await p.evaluate(() => window.BlogSiteToast.show('Engineering-Scope fehlt weiterhin.', { type: 'error' })); await p.evaluate(() => window.BlogSiteToast.show('Engineering-Scope fehlt weiterhin.', { type: 'error' }));
    ok(await p.locator('.toast-error').count() === 1, 'Toast: keine Doppelmeldung');
    await p.evaluate(() => window.BlogSiteToast.show('Profil gespeichert.', { type: 'info' }));
    ok(await p.locator('.toast-region .toast').count() === 3 && await p.locator('.toast-error[role=alert]').count() === 1, 'Toast: mehrere Meldungen geordnet, Fehler als role=alert');
    await p.waitForTimeout(6600);
    ok(await p.locator('.toast-ok, .toast-info').count() === 0 && await p.locator('.toast-error').count() === 1, 'Toast: Erfolg/Info blenden aus, Fehler bleibt bis zur Bestätigung');
    await p.locator('.toast-error').focus(); await p.keyboard.press('Escape'); await p.waitForTimeout(400);
    ok(await p.locator('.toast-error').count() === 0, 'Toast: Fehler per Tastatur (Escape) bestätigt');
    const nj = await browser.newContext({ javaScriptEnabled: false }); await nj.addCookies(await p.context().cookies()); const pn = await nj.newPage();
    await pn.goto(`${WS}/admin/mcp-plattform`); ok(await pn.locator('.toast-region').count() === 0 && await pn.locator('p.notice[data-toast]').count() === 0, 'Ohne JavaScript: keine leere Overlay-Hülle (Meldung erscheint nach Aktion im Seitenfluss)'); await nj.close(); }
  // MCP-Cockpit: Bereiche, Kennzahlen, Token-Bereich getrennt, Pagination und Filter, Screenshots (Desktop/Tablet/Smartphone)
  { const tabs = ['uebersicht', 'clients', 'berechtigungen', 'diagnose', 'sicherheit', 'tokens'];
    await p.goto(`${WS}/admin/mcp-plattform`);
    ok(await p.locator('nav.mc-tabs a').count() === 6 && /Übersicht/.test(await p.locator('nav.mc-tabs a[aria-current=page]').innerText()), 'Cockpit: sechs Bereiche, Übersicht aktiv');
    ok(await p.locator('.mc-kpi').count() === 5 && await p.locator('table').count() === 0, 'Übersicht: fünf Kennzahlen, keine Tabellen und keine Token-Liste');
    await p.locator('.mc-kpi', { hasText: 'Verbundene Clients' }).click(); ok(/tab=clients/.test(p.url()), 'Kennzahl führt zu den Details (Clients)');
    for (const t of tabs) { const r = await p.goto(`${WS}/admin/mcp-plattform?tab=${t}`); ok(r.status() === 200 && await noOverflow(p), `Bereich ${t}: lädt ohne Seitenüberlauf`); }
    ok(await p.locator('.mc-tech[open]').count() === 0, 'Clients: technische Details standardmäßig eingeklappt');
    await p.goto(`${WS}/admin/mcp-plattform?tab=berechtigungen`); await p.locator('[data-tool-filter]').fill('engineering_start'); ok(await p.locator('[data-tool-row]:visible').count() === 1, 'Werkzeugsuche filtert Gruppen und Werkzeuge');
    ok(/^\d+$/.test(php('mcp-scope-seed.php', 'bulk', '60')), 'Seed: 60 synthetische Zugänge');
    await p.goto(`${WS}/admin/mcp-plattform?tab=tokens`);
    ok(await p.locator('tbody tr').count() === 25 && /Seite 1 von/.test(await p.locator('main').innerText()), 'Tokens: serverseitige Pagination (25 je Seite)');
    await p.locator('.mc-pager a', { hasText: 'Weiter' }).click(); ok(/page=2/.test(p.url()) && /Seite 2 von/.test(await p.locator('main').innerText()), 'Tokens: Seite 2');
    ok(!/[0-9a-f]{64}/.test(await p.locator('main').innerText()), 'Tokens: keine Token-Hashes oder -Werte in der Liste');
    await p.goto(`${WS}/admin/mcp-plattform?tab=tokens&kind=access&status=active`); const kinds = await p.locator('tbody tr td:first-child').allInnerTexts(); ok(kinds.length > 0 && kinds.every((k) => /OAuth Access/.test(k)), 'Tokens: Filter nach Art und Status');
    await p.locator('tbody form[action$="token-widerruf"] button').first().click(); ok(/tab=tokens/.test(p.url()) && /kind=access/.test(p.url()), 'Widerruf: Bereich und Filter bleiben erhalten');
    await p.goto(`${WS}/admin/mcp-plattform?tab=clients`);
    for (const [w, h, n] of [[1280, 900, 'desktop'], [820, 1100, 'tablet'], [390, 844, 'mobil']]) { const [c2, q2] = await mk(sidA, w, h);
      for (const t of ['uebersicht', 'clients', 'tokens']) { await q2.goto(`${WS}/admin/mcp-plattform?tab=${t}`); ok(await noOverflow(q2), `${n}/${t}: kein horizontaler Überlauf`); await q2.screenshot({ path: `out/cockpit-${n}-${t}.png`, fullPage: false }); }
      await q2.goto(`${WS}/admin/mcp-plattform?tab=clients`); await q2.keyboard.press('Tab'); ok(await q2.evaluate(() => !!document.activeElement && document.activeElement !== document.body), `${n}: Tastaturfokus erreichbar`); await c2.close(); } }
  // Sammelwiderruf und Bereinigung je Client (ohne Token-Werte; ausdrückliche Bestätigung)
  { const ccid = php('mcp-scope-seed.php', 'clienttokens'); const cnt = () => JSON.parse(php('mcp-scope-seed.php', 'ctcounts'));
    const c0 = cnt(); ok(c0.active === 2 && c0.revoked === 2 && c0.expired === 1, `Seed: Client hat ${c0.active} aktive, ${c0.expired} abgelaufene, ${c0.revoked} widerrufene Zugänge`);
    await p.goto(`${WS}/admin/mcp-plattform?tab=clients`); await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).getByRole('link', { name: 'Zugänge verwalten' }).click();
    ok(/tab=tokens/.test(p.url()) && p.url().includes('client=') && /Sammelaktionen für Tst E2E Client/.test(await p.locator('main').innerText()), 'Client-Karte verlinkt auf den Token-Bereich mit Sammelaktionen dieses Clients');
    const pt = await p.locator('main').innerText(); ok(/2\s+aktiv/.test(pt) && /1\s+abgelaufen/.test(pt) && /2\s+widerrufen/.test(pt) && !/[0-9a-f]{64}/.test(pt), 'Sammelaktionen zeigen nur Zähler, keine Token-Werte');
    ok(await p.locator('form[action$="token-client-bereinigen"] input[name=confirm][required]').count() === 1 && await p.locator('form[action$="token-client-widerruf"] input[name=confirm][required]').count() === 1, 'Beide Sammelaktionen verlangen eine ausdrückliche Bestätigung');
    ok(await noOverflow(p), 'Sammelaktionen: kein horizontaler Überlauf'); await p.screenshot({ path: 'out/cockpit-client-tokens.png', fullPage: true });
    // Bereinigung: nur alte abgelaufene/widerrufene (60 Tage) bei Frist 30; aktive bleiben
    await p.locator('form[action$="token-client-bereinigen"] input[name=confirm]').check(); await p.locator('form[action$="token-client-bereinigen"] select[name=days]').selectOption('30'); await p.locator('form[action$="token-client-bereinigen"] button').click();
    const c1 = cnt(); ok(c1.total === 2 && c1.active === 2 && /client=/.test(p.url()) && /tab=tokens/.test(p.url()), `Bereinigung löscht 3 alte Einträge, aktive bleiben (${JSON.stringify(c1)}); Bereich und Client-Filter bleiben`);
    const fl = await p.locator('body').innerText(); ok(/3 abgelaufene oder widerrufene Zugänge gelöscht/.test(fl), 'Rückmeldung nennt die Anzahl der gelöschten Einträge');
    // Sammelwiderruf
    await p.locator('form[action$="token-client-widerruf"] input[name=confirm]').check(); await p.locator('form[action$="token-client-widerruf"] button').click();
    const c2 = cnt(); ok(c2.active === 0 && c2.revoked === 2 && /2 Zugänge des Clients widerrufen/.test(await p.locator('body').innerText()), `Sammelwiderruf: alle aktiven Zugänge widerrufen (${JSON.stringify(c2)}); Client bleibt aktiv`);
    ok(php('mcp-scope-seed.php', 'clientenabled') === '1', 'Client bleibt nach dem Sammelwiderruf aktiviert (nur Neuautorisierung nötig)'); }
  // OAuth: nur Basis-Scopes angefordert, Client freigegeben → Engineering wird nur per ausdrücklichem Opt-in erteilt
  { await p.goto(`${WS}/oauth/authorize?${q('articles:read drafts:write')}`);
    ok(await p.locator('input[name=extra_engineering]').count() === 1 && /nicht angefordert/.test(await p.locator('main').innerText()), 'Zustimmung: freigegebener, nicht angeforderter Scope wird ausdrücklich angeboten');
    await p.locator('button[value=allow]').click();
    const c0 = new URL(await p.locator('a.btn-primary').getAttribute('href')).searchParams.get('code');
    const r0 = await send('/oauth/token', 'POST', { 'content-type': 'application/x-www-form-urlencoded' }, new URLSearchParams({ grant_type: 'authorization_code', client_id: cid, code: c0, code_verifier: verifier, redirect_uri: 'https://claude.ai/cb', resource: WS + '/mcp' }).toString());
    ok(r0.status === 200 && !/engineering:propose/.test(JSON.parse(r0.text).scope), 'Ohne Opt-in: keine stille Scope-Erweiterung');
    await p.goto(`${WS}/oauth/authorize?${q('articles:read drafts:write')}`); await p.locator('input[name=extra_engineering]').check(); await p.locator('button[value=allow]').click();
    const c1 = new URL(await p.locator('a.btn-primary').getAttribute('href')).searchParams.get('code');
    const r1 = await send('/oauth/token', 'POST', { 'content-type': 'application/x-www-form-urlencoded' }, new URLSearchParams({ grant_type: 'authorization_code', client_id: cid, code: c1, code_verifier: verifier, redirect_uri: 'https://claude.ai/cb', resource: WS + '/mcp' }).toString());
    ok(r1.status === 200 && /engineering:propose/.test(JSON.parse(r1.text).scope), 'Mit Opt-in: Engineering-Scope im Token (gewährt statt angefordert)');
    const t403 = await rpc(JSON.parse(r0.text).access_token, 'tools/call', { name: 'engineering_start', arguments: {} });
    ok(t403.status === 403 && /insufficient_scope/.test(String(t403.headers?.['www-authenticate'] ?? '')), 'Werkzeug ohne Scope: 403 insufficient_scope mit Hinweis'); }
  await p.goto(`${WS}/oauth/authorize?${q('articles:read engineering:propose')}`);
  ok(/Erhöhte Rechte/.test(await p.locator('main').innerText()) && await p.locator('input[name=confirm_privileged][required]').count() === 1, 'Zustimmung: erhöhte Rechte mit Pflichtbestätigung');
  ok(await noOverflow(p), 'Zustimmung: kein Seitenüberlauf');
  { const tx = await p.locator('main').innerText();
    ok(/Angefordert und erteilt/.test(tx) && /Laufzeit und Widerruf/.test(tx) && /wird erteilt/.test(tx) && await p.locator('table.cs-rights tbody tr').count() >= 2, 'Zustimmung: Rechtetabelle mit angefordert/erteilt sowie Laufzeit und Widerruf');
    for (const [w, h, n] of [[1280, 900, 'desktop'], [820, 1100, 'tablet'], [390, 844, 'mobil']]) { const [c3, q3] = await mk(sidA, w, h);
      await q3.goto(`${WS}/oauth/authorize?${q('articles:read engineering:propose')}`); ok(await noOverflow(q3), `Zustimmung ${n}: kein horizontaler Überlauf`); await q3.screenshot({ path: `out/consent-${n}.png`, fullPage: true }); await c3.close(); }
    // Geführter Client-Assistent: vier Schritte ohne JavaScript, ohne Überlauf
    await p.goto(`${WS}/admin/mcp-plattform/client-einrichten`); ok(/Welchen Client/.test(await p.locator('main').innerText()), 'Assistent: Schritt 1 Client wählen');
    await p.locator('input[name=client][value=claude]').check(); await p.getByRole('button', { name: 'Weiter' }).click();
    ok(/Was soll Claude dürfen/.test(await p.locator('main').innerText()), 'Assistent: Schritt 2 Rechte wählen');
    await p.locator('input[name=profile][value=research_author]').check(); await p.getByRole('button', { name: 'Weiter' }).click();
    const t3 = await p.locator('main').innerText(); ok(/\/mcp/.test(t3) && /Connectors/.test(t3) && /drafts:write/.test(t3), 'Assistent: Schritt 3 zeigt MCP-Adresse, Vorgehen und Rechte');
    ok(!/mcpt_|Bearer [A-Za-z0-9]/.test(t3), 'Assistent: zeigt keine Zugangsdaten');
    await p.getByRole('link', { name: 'Verbindung prüfen' }).click(); ok(/Gesamt:/.test(await p.locator('main').innerText()) && await p.locator('table.checks tbody tr').count() > 0, 'Assistent: Schritt 4 zeigt die Prüfung');
    ok(await noOverflow(p), 'Assistent: kein Seitenüberlauf'); await p.screenshot({ path: 'out/wizard-desktop.png', fullPage: true });
    await p.goto(`${WS}/admin/mcp-plattform/client-einrichten?schritt=9&client=evil&profile=catalog_admin`); ok(/Prüfung für Authentifizierte Recherche/.test(await p.locator('main').innerText()), 'Assistent: ungültige Eingaben fallen auf sichere Standardwerte'); }
  await p.goto(`${WS}/oauth/authorize?${q('articles:read engineering:propose')}`);
  await p.locator('input[name=confirm_privileged]').check(); await p.locator('button[value=allow]').click();
  const link = await p.locator('a.btn-primary').getAttribute('href'); const code = new URL(link).searchParams.get('code'); ok(!!code && new URL(link).searchParams.get('state') === 's1', 'Zustimmung erteilt: Code und state');
  const tokRes = await send('/oauth/token', 'POST', { 'content-type': 'application/x-www-form-urlencoded' }, new URLSearchParams({ grant_type: 'authorization_code', client_id: cid, code, code_verifier: verifier, redirect_uri: 'https://claude.ai/cb', resource: WS + '/mcp' }).toString());
  const tok = JSON.parse(tokRes.text); ok(tokRes.status === 200 && tok.expires_in === 900 && /engineering:propose/.test(tok.scope), 'Token: engineering:propose mit 15 Minuten Zugriffsdauer');
  let list = await rpc(tok.access_token, 'tools/list'); const names = (l) => (l.body?.result?.tools ?? []).map((x) => x.name);
  ok(list.status === 200 && names(list).includes('mcp_diagnose') && !names(list).includes('engineering_start'), 'MCP: Diagnosewerkzeug sichtbar, Engineering-Werkzeuge ohne Freigabe nicht');
  let d = await rpc(tok.access_token, 'tools/call', { name: 'mcp_diagnose', arguments: { profile: 'catalog_engineer' } }); const dg = d.body?.result?.structuredContent?.diagnosis;
  ok(dg && dg.state === 'TOOL_DISABLED' && dg.effectiveScopes.includes('engineering:propose') && !JSON.stringify(d.body).includes(tok.access_token), 'Diagnose: TOOL_DISABLED, wirksame Scopes, keine Token-Werte');
  await p.goto(`${WS}/admin/mcp-plattform?tab=berechtigungen`); await p.locator('details.mc-group').filter({ has: p.locator('input[name=group][value=Engineering]') }).locator('summary').first().click(); await p.locator('form[action="/admin/mcp-plattform/werkzeuggruppe"]').filter({ has: p.locator('input[name=group][value=Engineering]') }).locator('input[name=confirm]').check();
  await p.locator('form[action="/admin/mcp-plattform/werkzeuggruppe"]').filter({ has: p.locator('input[name=group][value=Engineering]') }).locator('button[value="1"]').click();
  ok(php('mcp-scope-seed.php', 'grant', 'engineering_start') === '1' && php('mcp-scope-seed.php', 'grant', 'draft_submit') === '1', 'Gruppenschalter: alle Engineering-Werkzeuge gesammelt eingeschaltet');
  list = await rpc(tok.access_token, 'tools/list'); const eng = ['engineering_start', 'engineering_status', 'engineering_resume', 'engineering_cancel', 'engineering_list', 'engineering_adopt', 'engineering_dispatch', 'engineering_overview', 'source_probe', 'source_probe_result', 'draft_save', 'draft_get', 'draft_list', 'draft_validate', 'draft_diff', 'draft_submit', 'quality_report_get'];
  ok(eng.every((n) => names(list).includes(n)), `MCP tools/list: alle ${eng.length} Engineering-Werkzeuge sichtbar`);
  const call = (name, args = {}) => rpc(tok.access_token, 'tools/call', { name, arguments: args });
  const st = await call('engineering_start', { goal: 'E2E Apple Security Releases prüfen', idempotencyKey: 'e2e-scope-1' }); ok(st.body?.result?.isError === false, 'MCP tools/call: engineering_start über OAuth-Zugang' + (st.body?.result?.isError !== false ? ' [' + JSON.stringify(st.body).slice(0, 220) + ']' : ''));
  d = await call('mcp_diagnose', { profile: 'catalog_engineer' }); ok(d.body?.result?.structuredContent?.diagnosis?.state !== 'TOOL_DISABLED', 'Diagnose nach Freigabe: Werkzeuge nicht mehr TOOL_DISABLED');
  ok(/Neu autorisieren lassen|Engineering entziehen/.test(await (async () => { await p.goto(`${WS}/admin/mcp-plattform?tab=clients`); return p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).innerText(); })()), 'Client-Karte bietet Entziehen/Neuautorisieren');
  await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).locator('details.mc-menu summary').click(); await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).locator('form[action="/admin/mcp-plattform/client-engineering"] input[name=confirm]').check(); await p.locator('article.mc-client', { hasText: 'Tst E2E Client' }).locator('form[action="/admin/mcp-plattform/client-engineering"] button').click();
  ok(php('mcp-scope-seed.php', 'approved') === '0', 'Entzug der Freigabe gespeichert');
  list = await rpc(tok.access_token, 'tools/list'); ok(list.status === 401, 'Nach Entzug: Zugriffstoken sofort wirkungslos (401)');
  const rf = await send('/oauth/token', 'POST', { 'content-type': 'application/x-www-form-urlencoded' }, new URLSearchParams({ grant_type: 'refresh_token', client_id: cid, refresh_token: tok.refresh_token }).toString()); ok(rf.status === 400, 'Nach Entzug: Refresh-Token liefert keinen neuen Zugriff');
  // Einrichtung anwenden (mit Bestätigung), idempotent, zurücknehmen
  await p.goto(`${WS}/admin/mcp-plattform/einrichtung?profile=research_reader`); await p.locator('button[value=apply]').click();
  ok(/Profil angewendet/.test(await p.locator('body').innerText()), 'Einrichtung: unprivilegiertes Profil ohne Bestätigung anwendbar');
  await p.locator('button[value=rollback]').click(); ok(/zurückgesetzt|nichts zurückzusetzen/.test(await p.locator('body').innerText()), 'Einrichtung: Rücknahme möglich');
  await ctx.close();
  mkdirSync(`${ROOT}artifacts/capability-coverage`, { recursive: true }); writeFileSync(`${ROOT}artifacts/capability-coverage/mcp-scope-e2e.json`, JSON.stringify({ generated: new Date().toISOString(), synthetic: true, live: false, checks: results }, null, 1));
} catch (e) { if (!blocked) { console.log('FAIL Ausnahme: ' + e.message); failed++; } }
finally { await browser?.close(); try { php('mcp-scope-seed.php', 'cleanup'); } catch { /* */ } spawnSync('taskkill', ['/PID', String(server.pid), '/T', '/F']); }
console.log(`mcp-scope-ui: ${results.filter((r) => r.status === 'PASS').length} PASS, ${failed} FAIL`); process.exit(blocked ? 2 : failed ? 1 : 0);
