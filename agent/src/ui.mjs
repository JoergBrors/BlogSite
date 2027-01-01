// Lokale Einrichtungsoberfläche (ADR-CONNECT-004). Standard: nur Loopback. Schutz: Host-Prüfung gegen DNS-Rebinding,
// Start-Token (steht nur im lokalen Container-Log), Sitzungs-Cookie (HttpOnly, SameSite=Lax), CSRF-Token, Origin-Prüfung,
// strenge CSP ohne Skripte. Der Kopplungscode wird nur an die Verbindung weitergereicht und nie gespeichert oder geloggt.
import { createServer } from 'node:http';
import { randomBytes, timingSafeEqual } from 'node:crypto';
import { mcpSection } from './gateway/mcp-ui.mjs';
import { agentsSection } from './agents-ui.mjs';
import { fromForm } from './definitions.mjs';
import { crawl } from './crawler.mjs';
import { AREAS, isArea, areaOfPath, renderArea } from './areas.mjs';
import { readFileSync, existsSync } from 'node:fs';
import { mayPost, isAdmin, SESSION_ABSOLUTE_MS, SESSION_IDLE_MS } from './auth.mjs';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const eq = (a, b) => { const x = Buffer.from(String(a)), y = Buffer.from(String(b)); return x.length === y.length && timingSafeEqual(x, y); };
const PROVIDER_KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'GOOGLE_API_KEY', 'AZURE_AI_API_KEY'];

/** Ablaufwarnung (ADR-CONNECT-006): Stufen 60/30/7 Tage; null, wenn nichts zu melden ist. */
export function expiryNotice(notAfterIso, now = Date.now()) {
  if (!notAfterIso) return null;
  const days = Math.floor((Date.parse(notAfterIso) - now) / 86400e3);
  if (Number.isNaN(days) || days > 60) return null;
  if (days < 0) return { level: 'error', text: `Das Zertifikat ist seit ${-days} Tagen abgelaufen. Bitte neu koppeln.` };
  return { level: days <= 7 ? 'error' : 'warn', text: `Das Zertifikat läuft in ${days} Tagen ab. Bitte unter „Zertifikat erneuern“ erneuern.` };
}

const when = (iso) => (iso ? esc(iso.replace('T', ' ').slice(0, 16)) + ' UTC' : '–');
function runtimeRows(rt, row, esc) {
  const h = rt.health(), o = h.outbox, g = rt.sched.grant();
  const sync = h.blocked ? 'abgelehnt (widerrufen oder nicht bestätigt)' : (h.lastSyncOk ? when(h.lastSyncOk) : 'noch nicht synchronisiert');
  return row('Scheduler', esc(h.ok ? 'läuft' + (rt.sched.reason ? ` (${rt.sched.reason})` : '') : 'steht (Schleife hängt)')) + row('Letzte Synchronisation', sync)
    + row('Ausführungsfreigabe', g ? (rt.sched.grantValid() ? 'gültig bis ' + when(new Date(g.validUntil).toISOString()) : '<strong>abgelaufen</strong> – keine neuen kostenpflichtigen Läufe') : 'noch nicht erteilt')
    + row('Ausstehende Übertragungen', `${o.pending} wartend, ${o.failed} fehlgeschlagen`) + healthRows(rt, row, esc);
}
const STATE_DE = { ready: 'bereit', degraded: 'eingeschränkt', unavailable: 'nicht verfügbar', unknown: 'unbekannt', not_applicable: 'nicht zutreffend' };
/** Health-Matrix (ADR-CONNECT-021): dieselben Zustände und Gründe wie im Cockpit der Zentrale; nur Anzeige. */
export function healthRows(rt, row, esc) {
  const v = rt.push?.healthReporter?.view?.(); if (!v) return '';
  const comps = Object.entries(v.components ?? {}).map(([k, s]) => `${esc(k)}: ${esc(STATE_DE[s] ?? s)}`).join(', ');
  const a = v.assessment, srv = v.server;
  return row('Komponenten (Agent)', comps || 'noch nicht ermittelt')
    + row('Server', srv ? esc(srv.status === 'maintenance' ? 'Wartung' : srv.status === 'operational' ? 'in Betrieb' : 'unbekannt') + ` (Protokoll ${esc(String(srv.protocolVersion ?? '?'))})` : 'noch keine Antwort')
    + row('Bewertung durch BlogSite', a ? (a.ready ? 'ausführungsbereit' : 'nicht ausführungsbereit') + (a.reasonCodes.length ? ' – ' + esc(a.reasonCodes.join(', ')) : '') + (a.recommendation ? '<br>' + esc(a.recommendation) : '') : 'noch keine Antwort')
    + (v.failures > 0 ? row('Verbindungsversuche', `${v.failures} fehlgeschlagen, nächster Versuch mit Wartezeit`) : '');
}

export function createUi({ conn, gateway = null, definitions = null, fetchImpl: ui_fetch, resolve: ui_resolve, profile, version, port, bind = '127.0.0.1', env = process.env, log = () => {}, runtime = null, auth = null, now = Date.now }) {
  const startToken = randomBytes(24).toString('hex');
  const sessions = new Map(); // sid -> { csrf, role, actor, born, seen }
  const audit = (sess, action, target, outcome) => { try { auth?.audit?.log(sess?.actor ?? '-', sess?.role ?? null, action, target, outcome); } catch { /* Audit darf die Oberfläche nie blockieren */ } };
  const newSession = (role, actor, who = {}) => { const sid = randomBytes(24).toString('hex'); sessions.set(sid, { csrf: randomBytes(24).toString('hex'), role, actor, oid: who.oid ?? null, sv: who.sv ?? null, born: now(), seen: now() }); return sid; };
  // Lax statt Strict: Die Rückkehr von der BlogSite-Anmeldung ist eine seitenübergreifende Navigation; mit Strict wird das Cookie nach der Weiterleitung auf „/“ nicht gesendet und die Anmeldung wirkt wirkungslos. POSTs bleiben durch Lax, CSRF-Token und Origin-Prüfung geschützt.
  const cookie = (sid) => `sid=${sid}; HttpOnly; SameSite=Lax; Path=/`;
  const allowedHost = (h) => new RegExp(`^(localhost|127\\.0\\.0\\.1|\\[::1\\]):${port}$`).test(h ?? '');
  const THEMES = ['system', 'light', 'dark'];
  const themeOf = (req) => { const t = cookieOf(req).theme; return THEMES.includes(t) ? t : 'system'; };
  const ASSETS = { '/assets/tokens.css': ['tokens.css', '../../public/assets/css/tokens.css'], '/assets/agent.css': ['agent.css', null] };
  const asset = (p) => { const [local, dev] = ASSETS[p]; for (const rel of [`../ui/${local}`, dev]) { if (!rel) continue; const u = new URL(rel, import.meta.url); if (existsSync(u)) return readFileSync(u); } return null; };
  /** Rahmen im BlogSite Design System: eigene Stylesheets (CSP style-src 'self'), keine Skripte, keine Inline-Stile. */
  const html = (body, { theme = 'system', nav = '', head = '' } = {}) => `<!doctype html><html lang="de"${theme === 'system' ? '' : ` data-theme="${theme}"`}><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BlogSite Agent</title>
<link rel="stylesheet" href="/assets/tokens.css"><link rel="stylesheet" href="/assets/agent.css"></head><body><a class="skip" href="#inhalt">Zum Inhalt</a><div class="shell"><header class="head"><h1>BlogSite Agent</h1>${head}</header>${nav}<main class="main" id="inhalt" tabindex="-1">${body}</main></div></body></html>`;

  const diag = () => ({ version, profile, node: process.version, uptimeSeconds: Math.round(process.uptime()), ...conn.info(), providerKeysPresent: Object.fromEntries(PROVIDER_KEYS.map((k) => [k, !!env[k]])) });

  function page(sess, flash, edit = null, area = 'uebersicht', theme = 'system', runSel = null) {
    const i = conn.info();
    const row = (k, v) => `<tr><th scope="row">${esc(k)}</th><td>${v}</td></tr>`;
    const f = (action, label, cls = '', extra = '') => `<form method="post" action="${action}" class="inline"><input type="hidden" name="csrf" value="${esc(sess.csrf)}">${extra}<button class="${cls}" type="submit">${esc(label)}</button></form>`;
    const nav = `<nav class="side" aria-label="Bereiche"><ul>${AREAS.map(([k, l]) => `<li><a href="/?b=${k}"${k === area ? ' aria-current="page"' : ''}>${esc(l)}</a></li>`).join('')}</ul></nav>`;
    const notice = i.paired ? expiryNotice(i.certNotAfter) : null;
    const body = renderArea(area, { auth, esc, row, i, runtime, definitions, gateway, sess, f, env, profile, version, edit, notice, diag, when, runtimeRows, runSel });
    const wrapped = body.replace(/<table>/g, '<div class="scroll"><table>').replace(/<\/table>/g, '</table></div>');
    const themes = `<span class="theme" role="group" aria-label="Darstellung">${THEMES.map((t) => f('/theme', { system: 'System', light: 'Hell', dark: 'Dunkel' }[t], t === theme ? '' : 'sec', `<input type="hidden" name="theme" value="${t}">`)).join('')}</span>`;
    const who = `<div class="who">${sess.role ? `<span>Angemeldet: <code>${esc(sess.actor)}</code> (${esc({ admin: 'Administrator', operator: 'Operator', viewer: 'Viewer' }[sess.role] ?? sess.role)})</span> ${f('/auth/logout', 'Abmelden', 'sec')}` : ''}${themes}</div>`;
    return html(`${flash ? `<p class="n${flash.ok ? '' : ' e'}" role="${flash.ok ? 'status' : 'alert'}">${esc(flash.msg)}</p>` : ''}${notice && area !== 'verbindungen' && area !== 'zertifikate' && area !== 'uebersicht' ? `<p class="n${notice.level === 'error' ? ' e' : ''}" role="status">${esc(notice.text)}</p>` : ''}${wrapped}`, { theme, nav, head: who });
  }

  const send = (res, code, body, type = 'text/html; charset=utf-8', extra = {}) => {
    res.writeHead(code, { 'content-type': type, 'cache-control': 'no-store', 'x-content-type-options': 'nosniff', 'referrer-policy': 'no-referrer', 'x-frame-options': 'DENY',
      'content-security-policy': "default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'", ...extra });
    res.end(body);
  };
  const cookieOf = (req) => Object.fromEntries((req.headers.cookie ?? '').split(/;\s*/).map((c) => c.split('=')).filter((p) => p.length === 2));
  const flashes = new Map();

  const server = createServer(async (req, res) => {
    try {
      if (!allowedHost(req.headers.host)) return send(res, 421, 'Falscher Host', 'text/plain');
      const url = new URL(req.url, `http://${req.headers.host}`);
      if (url.pathname === '/healthz') { const h = runtime ? runtime.health() : { ok: true }; return send(res, h.ok ? 200 : 503, h.ok ? 'ok' : JSON.stringify(h), 'text/plain'); }
      if (req.method === 'GET' && ASSETS[url.pathname]) { const b = asset(url.pathname); return b ? send(res, 200, b, 'text/css; charset=utf-8', { 'cache-control': 'public, max-age=300' }) : send(res, 404, 'Nicht gefunden', 'text/plain'); }
      const theme = themeOf(req);
      let sid = cookieOf(req).sid;
      if (auth?.configured() && req.method === 'GET' && url.pathname === '/auth/login') { try { return send(res, 303, '', 'text/plain', { location: auth.begin() }); } catch (e) { return send(res, 503, html(`<p class="n e">${esc(e.message)}</p>`, { theme })); } }
      if (auth && req.method === 'GET' && url.pathname === '/auth/callback') {
        try { const u = await auth.finish(url.searchParams.get('code'), url.searchParams.get('state')); return send(res, 303, '', 'text/plain', { location: '/', 'set-cookie': cookie(newSession(u.role, u.actor, { oid: u.oid, sv: u.sv })) }); }
        catch (e) { const why = { not_synced: 'Dein Konto ist an dieser Runtime noch nicht bekannt. Die Zuordnung wird mit der nächsten Synchronisation (etwa 20 Sekunden) übernommen – bitte gleich erneut anmelden.', offline_expired: 'Die Benutzerliste ist veraltet (länger als 30 Minuten keine Synchronisation mit BlogSite). Bitte den Recovery-Zugang nutzen.', exchange: 'BlogSite hat die Anmeldung nicht bestätigt (Code abgelaufen, bereits verwendet oder für eine andere Runtime). Bitte neu anmelden.', state: 'Die Anmeldung ist abgelaufen. Bitte neu anmelden.' }[e.code] ?? 'Anmeldung fehlgeschlagen.'; log('anmeldung abgelehnt: ' + (e.code ?? 'fehler')); return send(res, 403, html(`<p class="n e" role="alert">${esc(why)}</p>`, { theme })); }
      }
      if (auth?.hasRecovery() && req.method === 'POST' && url.pathname === '/auth/recovery') {
        const origin = req.headers.origin; if (origin && (new URL(origin).host !== req.headers.host && req.headers['sec-fetch-site'] !== 'same-origin')) return send(res, 403, 'Origin nicht erlaubt', 'text/plain');
        let raw = ''; for await (const chunk of req) { raw += chunk; if (raw.length > 2000) return send(res, 413, 'zu groß', 'text/plain'); }
        const r = auth.verifyRecovery(new URLSearchParams(raw).get('passphrase') ?? '');
        if (r === 'ok') return send(res, 303, '', 'text/plain', { location: '/', 'set-cookie': cookie(newSession('admin', 'recovery')) });
        return send(res, r === 'locked' ? 429 : 403, html('<p class="n e" role="alert">Zugang abgelehnt.</p>', { theme }));
      }
      if (url.pathname === '/' && url.searchParams.has('t') && eq(url.searchParams.get('t'), startToken)) {
        if (auth?.loginActive()) return send(res, 401, html('<p class="n e" role="alert">Der Start-Token ist abgeschaltet, weil die persönliche Anmeldung eingerichtet ist.</p>', { theme }));
        sid = newSession('admin', 'start-token'); audit(sessions.get(sid), 'login', null, 'ok');
        return send(res, 303, '', 'text/plain', { location: isArea(url.searchParams.get('b') ?? '') ? '/?b=' + url.searchParams.get('b') : '/', 'set-cookie': cookie(sid) });
      }
      const live = sid ? sessions.get(sid) : null;
      if (live && (now() - live.born > SESSION_ABSOLUTE_MS || now() - live.seen > SESSION_IDLE_MS)) { sessions.delete(sid); audit(live, 'session', null, 'expired'); }
      if (sid && sessions.has(sid) && auth) { const s0 = sessions.get(sid); const v = auth.revalidate(s0); if (!v) { sessions.delete(sid); audit(s0, 'session', null, 'revoked'); } else s0.role = v.role; }
      if (!sid || !sessions.has(sid)) {
        const login = auth?.configured() ? `<p><a href="/auth/login">Mit BlogSite-Konto anmelden (Passwort und E-Mail-Code)</a></p>` : '';
        const rec = auth?.hasRecovery() ? `<form method="post" action="/auth/recovery" autocomplete="off"><label for="pp">Recovery-Passphrase (nur für den Notfall)</label><input id="pp" name="passphrase" type="password" autocomplete="off"> <button class="sec" type="submit">Anmelden</button></form>` : '';
        return send(res, 401, html(`${login}${auth?.loginActive() ? '' : `<h2>Einrichtung</h2><p>Die Oberfläche öffnest du mit dem <strong>Einrichtungs-Link</strong> (enthält einen Zugriffstoken). Du findest ihn hier:</p><ul><li>Docker: <code>docker logs &lt;Containername&gt;</code>, Zeile „Einrichtung:“</li><li>Windows: Startmenü „BlogSite Agent – Oberfläche öffnen“</li><li>Debian/Ubuntu: <code>sudo blogsite-agent-url</code></li></ul>${auth?.configured() ? '' : '<p>Der <strong>Kopplungscode</strong> steht nicht im Log. Du erzeugst ihn in BlogSite unter <em>Administration → Verbindungen → Verbindung anlegen</em> und gibst ihn nach dem Öffnen des Einrichtungs-Links unter „Verbindung“ ein.</p>'}`}${rec}`, { theme }));
      }
      const sess = sessions.get(sid); sess.seen = now();
      if (req.method === 'GET' && url.pathname === '/') { const fl = flashes.get(sid); flashes.delete(sid); const ed = url.searchParams.get('edit'); const b = url.searchParams.get('b'); const okEd = ed && /^[a-z0-9-]{2,40}$/.test(ed) ? ed : null; return send(res, 200, page(sess, fl, okEd, okEd ? 'agenten' : (isArea(b) ? b : 'uebersicht'), theme, /^\d{1,9}$/.test(url.searchParams.get('run') ?? '') ? url.searchParams.get('run') : null)); }
      if (req.method === 'GET' && url.pathname === '/azure/zertifikat.cer') {
        const pem = isAdmin(sess.role) ? runtime?.azureCertPem?.() : null; // nur das öffentliche Zertifikat, nie der Schlüssel
        if (!pem) return send(res, 404, 'Kein Azure-Zertifikat vorhanden oder keine Berechtigung.', 'text/plain');
        return send(res, 200, Buffer.from(pem.replace(/-----[^-]+-----|\s+/g, ''), 'base64'), 'application/x-x509-ca-cert', { 'content-disposition': 'attachment; filename="blogsite-runtime-azure.cer"' });
      }
      if (req.method === 'GET' && url.pathname === '/diagnose') {
        return send(res, 200, JSON.stringify(diag(), null, 2), 'application/json; charset=utf-8');
      }
      if (req.method === 'POST') {
        const origin = req.headers.origin;
        const originHost = (() => { try { return new URL(origin).host; } catch { return null; } })();
        // Origin „null“ (Formular unter no-referrer): nur zulassen, wenn der Browser same-origin bestätigt.
        if (origin && (originHost ? originHost !== req.headers.host : req.headers['sec-fetch-site'] !== 'same-origin')) return send(res, 403, 'Origin nicht erlaubt', 'text/plain');
        if (!mayPost(sess.role, url.pathname)) { audit(sess, url.pathname, null, 'denied'); return send(res, 403, 'Dafür fehlt dir das Recht in dieser Oberfläche.', 'text/plain'); }
        let raw = ''; let size = 0;
        for await (const chunk of req) { size += chunk.length; if (size > 24000) return send(res, 413, 'zu groß', 'text/plain'); raw += chunk; }
        const form = new URLSearchParams(raw);
        if (!eq(form.get('csrf') ?? '', sess.csrf)) return send(res, 403, 'Ungültige Anfrage', 'text/plain');
        let flash;
        try {
          if (url.pathname === '/theme') { const t = form.get('theme'); if (!THEMES.includes(t)) throw new Error('Darstellung unbekannt'); res.setHeader('set-cookie', `theme=${t}; Path=/; SameSite=Strict; Max-Age=31536000`); flash = { ok: true, msg: 'Darstellung gespeichert.' }; }
          else if (url.pathname === '/auth/logout') { sessions.delete(sid); audit(sess, 'logout', null, 'ok'); return send(res, 303, '', 'text/plain', { location: '/', 'set-cookie': 'sid=; Max-Age=0; Path=/' }); }
          else if (runtime && url.pathname === '/central/approve') { const r = runtime.central.approve(form.get('kind') ?? '', form.get('value') ?? ''); flash = { ok: true, msg: r.state === 'synced' ? 'Freigegeben; die zentrale Konfiguration ist jetzt angewendet.' : 'Freigegeben. Es fehlen noch weitere Freigaben.' }; runtime.push.forceSync = true; }
          else if (runtime && url.pathname === '/central/revoke') { runtime.central.revoke(form.get('kind') ?? '', form.get('value') ?? ''); flash = { ok: true, msg: 'Freigabe entzogen. Sie gilt für neue Läufe sofort.' }; }
          else if (auth && url.pathname === '/auth/recovery-set') { flash = { ok: true, msg: `Recovery-Passphrase (wird nur jetzt angezeigt, bitte sicher aufbewahren): ${auth.setRecovery()}` }; }
          else if (url.pathname === '/pair') { const r = await conn.pair({ baseUrl: form.get('url') ?? '', name: (form.get('name') ?? '').trim(), code: form.get('code') ?? '' }); flash = { ok: true, msg: `Gekoppelt. Bitte die Verbindung in BlogSite bestätigen. Fingerabdruck: ${r.fingerprint.slice(0, 16)}…` }; log('gekoppelt'); }
          else if (runtime && url.pathname === '/azure/zertifikat') { const force = form.get('force') === '1'; const r = await runtime.azureCertCreate(force); audit(sess, '/azure/zertifikat', null, 'ok'); flash = { ok: true, msg: r.created ? `Zertifikat erzeugt (gültig bis ${r.notAfter.toISOString().slice(0, 10)}). Jetzt „.cer herunterladen“ und in der Entra-App der Runtime hochladen.` : 'Es gibt bereits ein Zertifikat; zum Ersetzen „Erneuern“ wählen.' }; }
          else if (url.pathname === '/test') { const r = await conn.check(); flash = r.ok ? { ok: true, msg: `Verbindung in Ordnung (Status: ${r.status}).` } : { ok: false, msg: r.error }; }
          else if (url.pathname === '/renew') { const r = await conn.renew(); flash = { ok: true, msg: `Zertifikat erneuert (gültig bis ${r.notAfter.toISOString().slice(0, 10)}).` }; }
          else if (url.pathname === '/unpair') { conn.store.wipe(); flash = { ok: true, msg: 'Entkoppelt, Schlüssel gelöscht. Die Verbindung in BlogSite bitte widerrufen oder entfernen.' }; }
          else if (gateway && url.pathname === "/mcp/discover") { const r = await gateway.discover(form.get("server") ?? ""); flash = { ok: true, msg: `Erkennung abgeschlossen: ${r.added} neu (gesperrt), ${r.relocked} wegen Änderung wieder gesperrt.` }; }
          else if (gateway && url.pathname === "/mcp/approve") { const n = (k) => form.get(k) || undefined; gateway.registry.approve(form.get("tool") ?? "", { scope: form.get("scope") ?? "", timeoutMs: n("timeoutMs"), maxBytes: n("maxBytes"), budget: n("budget"), confirmUnknown: form.get("confirmUnknown") === "1" }); flash = { ok: true, msg: "Tool freigegeben." }; log("mcp-tool freigegeben"); }
          else if (gateway && url.pathname === "/mcp/revoke") { gateway.registry.revoke(form.get("tool") ?? ""); flash = { ok: true, msg: "Tool gesperrt." }; }
          else if (definitions && url.pathname === '/agents/save') { definitions.save(form.get('id') ?? '', fromForm(form), gateway?.registry ?? null); flash = { ok: true, msg: 'Agent gespeichert. Er liefert Ergebnisse nur zur Prüfung.' }; }
          else if (definitions && url.pathname === '/agents/probe') {
            const d = definitions.getDef(form.get('id') ?? ''); if (!d) throw new Error('Agent unbekannt');
            const r = await crawl(d, { fetchImpl: ui_fetch, resolve: ui_resolve });
            flash = { ok: r.every((x) => x.ok), msg: 'Quellenprüfung (Inhalt wird nicht angezeigt): ' + r.map((x) => `${new URL(x.url).hostname} ${x.ok ? 'OK ' + x.bytes + ' B' : (x.error ?? 'HTTP ' + x.status)}`).join('; ') };
          }
          else if (definitions && url.pathname === '/agents/delete') { definitions.remove(form.get('id') ?? ''); flash = { ok: true, msg: 'Agent gelöscht.' }; }
          else if (runtime && url.pathname === '/agents/run') { const r = runtime.sched.runNow(form.get('id') ?? '', 'ui-' + randomBytes(6).toString('hex')); if (r.ok) runtime.sched.pump(); flash = r.ok ? { ok: true, msg: 'Lauf gestartet.' } : { ok: false, msg: r.code === 'paused' ? 'Agent ist pausiert.' : 'Lauf nicht möglich.' }; }
          else if (runtime && (url.pathname === '/agents/pause' || url.pathname === '/agents/resume')) { const p = url.pathname === '/agents/pause'; flash = runtime.repo.setPaused(form.get('id') ?? '', p) ? { ok: true, msg: p ? 'Agent pausiert.' : 'Agent fortgesetzt.' } : { ok: false, msg: 'Agent unbekannt.' }; runtime.push.forceSync = true; }
          else if (runtime && url.pathname === '/agents/cancel') { const runId = /^\d{1,9}$/.test(form.get('run') ?? '') ? Number(form.get('run')) : null; const n = runtime.sched.cancel(form.get('id') ?? '', runId); flash = { ok: true, msg: n ? `${n} Lauf/Läufe abgebrochen.` : 'Kein laufender Lauf.' }; }
          else if (runtime && url.pathname === '/outbox/retry') { const n = runtime.outbox.list('failed', 100).filter((x) => runtime.outbox.retry(x.id)).length; flash = { ok: true, msg: n ? `${n} Übertragung(en) werden erneut versucht.` : 'Nichts zu wiederholen.' }; }
          else return send(res, 404, 'Nicht gefunden', 'text/plain');
        } catch (e) { flash = { ok: false, msg: String(e.message ?? e).slice(0, 200) }; }
        audit(sess, url.pathname, null, flash.ok ? 'ok' : 'error');
        flashes.set(sid, flash);
        return send(res, 303, '', 'text/plain', { location: '/?b=' + (isArea(form.get('back') ?? '') ? form.get('back') : areaOfPath(url.pathname)) });
      }
      return send(res, 404, 'Nicht gefunden', 'text/plain');
    } catch (e) { log('ui-fehler ' + e.name + ': ' + String(e.message ?? '').slice(0, 120) + ' @ ' + (String(e.stack ?? '').split('\n').find((l) => l.includes('/src/')) ?? '').trim().replace(/^at /, '')); return send(res, 500, 'Fehler', 'text/plain'); }
  });
  return { server, startToken, listen: () => new Promise((r) => server.listen(port, bind, () => r(server.address().port))), close: () => new Promise((r) => server.close(r)), sessions };
}
