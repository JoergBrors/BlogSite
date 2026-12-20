// Lokale Einrichtungsoberfläche (ADR-CONNECT-004). Standard: nur Loopback. Schutz: Host-Prüfung gegen DNS-Rebinding,
// Start-Token (steht nur im lokalen Container-Log), Sitzungs-Cookie (HttpOnly, SameSite=Strict), CSRF-Token, Origin-Prüfung,
// strenge CSP ohne Skripte. Der Kopplungscode wird nur an die Verbindung weitergereicht und nie gespeichert oder geloggt.
import { createServer } from 'node:http';
import { randomBytes, timingSafeEqual } from 'node:crypto';
import { mcpSection } from './gateway/mcp-ui.mjs';
import { agentsSection } from './agents-ui.mjs';
import { fromForm } from './definitions.mjs';
import { crawl } from './crawler.mjs';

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
    + row('Ausstehende Übertragungen', `${o.pending} wartend, ${o.failed} fehlgeschlagen`);
}

export function createUi({ conn, gateway = null, definitions = null, fetchImpl: ui_fetch, resolve: ui_resolve, profile, version, port, bind = '127.0.0.1', env = process.env, log = () => {}, runtime = null }) {
  const startToken = randomBytes(24).toString('hex');
  const sessions = new Map(); // sid -> csrf
  const allowedHost = (h) => new RegExp(`^(localhost|127\\.0\\.0\\.1|\\[::1\\]):${port}$`).test(h ?? '');
  const html = (body) => `<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>BlogSite Agent</title>
<style>body{font:16px/1.6 system-ui,sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem;color:#1b2030}h1{font-size:1.5rem}table{border-collapse:collapse;width:100%}td,th{text-align:left;padding:.4rem .6rem;border-bottom:1px solid #d5d9e6}
input,button{font:inherit;padding:.6rem .8rem;min-height:44px;border:1px solid #8b93ad;border-radius:8px}button{background:#2457d6;color:#fff;border-color:#2457d6;cursor:pointer}button.sec{background:#fff;color:#1b2030}
.n{padding:.6rem .8rem;border:1px solid #2457d6;border-radius:8px;background:#eef3ff}.e{border-color:#b3261e;background:#fdecea}code{background:#f0f2f8;padding:.1rem .3rem;border-radius:4px;overflow-wrap:anywhere}
label{display:block;margin:.6rem 0 .2rem}:focus-visible{outline:3px solid #2457d6;outline-offset:2px}@media(prefers-color-scheme:dark){body{background:#0e1220;color:#e8ecf8}td,th{border-color:#2b3350}.n{background:#17203b}.e{background:#3a1a1a}code{background:#1a2036}input,button.sec{background:#151b30;color:#e8ecf8}}</style></head><body>${body}</body></html>`;

  function page(sess, flash, edit = null) {
    const i = conn.info();
    const row = (k, v) => `<tr><th scope="row">${esc(k)}</th><td>${v}</td></tr>`;
    const keys = PROVIDER_KEYS.map((k) => `${esc(k)}: ${env[k] ? 'gesetzt' : 'nicht gesetzt'}`).join('<br>');
    const f = (action, label, cls = '', extra = '') => `<form method="post" action="${action}" style="display:inline"><input type="hidden" name="csrf" value="${esc(sess.csrf)}">${extra}<button class="${cls}" type="submit">${esc(label)}</button></form>`;
    return html(`<h1>BlogSite Agent</h1>${flash ? `<p class="n${flash.ok ? '' : ' e'}" role="${flash.ok ? 'status' : 'alert'}">${esc(flash.msg)}</p>` : ''}
${(() => { const n = i.paired ? expiryNotice(i.certNotAfter) : null; return n ? `<p class="n${n.level === 'error' ? ' e' : ''}" role="${n.level === 'error' ? 'alert' : 'status'}">${esc(n.text)}</p>` : ''; })()}<h2>Verbindung</h2><table>${row('Status', i.paired ? esc(i.serverStatus === 'active' ? 'verbunden und aktiv' : i.serverStatus === 'pending' ? 'gekoppelt – wartet auf Bestätigung in BlogSite' : (i.lastError ? 'Fehler: ' + i.lastError : 'gekoppelt')) : 'nicht gekoppelt')}
${row('BlogSite', esc(i.baseUrl ?? '–'))}${row('Name', esc(i.name ?? '–'))}${row('Zertifikat (Fingerabdruck)', i.fingerprint ? `<code>${esc(i.fingerprint)}</code>` : '–')}
${row('Zertifikat gültig bis', esc(i.certNotAfter ?? '–'))}${row('Letzter Kontakt', esc(i.lastContact ?? '–'))}${row('Funktionen', esc(i.scopes.join(', ') || '–'))}</table>
${i.paired ? `<p>${f('/test', 'Verbindung testen')} ${f('/renew', 'Zertifikat erneuern', 'sec')} ${f('/unpair', 'Entkoppeln', 'sec')}</p>` : `<h2>Mit BlogSite koppeln</h2>
<form method="post" action="/pair" autocomplete="off"><input type="hidden" name="csrf" value="${esc(sess.csrf)}">
<label for="u">BlogSite-Adresse</label><input id="u" name="url" type="url" required placeholder="https://blog.example" size="40">
<label for="n">Name dieser Installation</label><input id="n" name="name" maxlength="60" required value="docker-agent">
<label for="c">Kopplungscode (aus BlogSite → Verbindungen)</label><input id="c" name="code" required autocomplete="off" spellcheck="false" size="40">
<p><button type="submit">Koppeln</button></p></form><p>Der Code wird nicht gespeichert. Der private Schlüssel entsteht hier und verlässt diesen Rechner nie.</p>`}
<h2>Betrieb</h2><table>${row('Profil', esc(profile))}${row('Version', esc(version))}${runtime ? runtimeRows(runtime, row, esc) : ''}${row('Provider-Zugangsdaten', keys)}${row('MCP', gateway ? 'aktiv (siehe unten)' : 'nicht aktiv (Profil mcp oder all-in-one)')}</table>
${gateway ? mcpSection(gateway, sess, f, esc) : ""}
${definitions ? agentsSection(definitions, gateway?.registry ?? null, sess, f, esc, edit, runtime ? Object.fromEntries(runtime.sched.snapshot().map((s) => [s.key, s])) : {}) : ''}
<p><a href="/diagnose">Diagnose (ohne Geheimnisse)</a></p>`);
  }

  const send = (res, code, body, type = 'text/html; charset=utf-8', extra = {}) => {
    res.writeHead(code, { 'content-type': type, 'cache-control': 'no-store', 'x-content-type-options': 'nosniff', 'referrer-policy': 'no-referrer', 'x-frame-options': 'DENY',
      'content-security-policy': "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'", ...extra });
    res.end(body);
  };
  const cookieOf = (req) => Object.fromEntries((req.headers.cookie ?? '').split(/;\s*/).map((c) => c.split('=')).filter((p) => p.length === 2));
  const flashes = new Map();

  const server = createServer(async (req, res) => {
    try {
      if (!allowedHost(req.headers.host)) return send(res, 421, 'Falscher Host', 'text/plain');
      const url = new URL(req.url, `http://${req.headers.host}`);
      if (url.pathname === '/healthz') { const h = runtime ? runtime.health() : { ok: true }; return send(res, h.ok ? 200 : 503, h.ok ? 'ok' : JSON.stringify(h), 'text/plain'); }
      let sid = cookieOf(req).sid;
      if (url.pathname === '/' && url.searchParams.has('t') && eq(url.searchParams.get('t'), startToken)) {
        sid = randomBytes(24).toString('hex');
        sessions.set(sid, randomBytes(24).toString('hex'));
        return send(res, 303, '', 'text/plain', { location: '/', 'set-cookie': `sid=${sid}; HttpOnly; SameSite=Strict; Path=/` });
      }
      if (!sid || !sessions.has(sid)) return send(res, 401, html('<h1>BlogSite Agent</h1><p>Öffne den Link mit Zugriffstoken aus dem Start-Log des Containers (<code>docker logs</code>).</p>'));
      const sess = { csrf: sessions.get(sid) };
      if (req.method === 'GET' && url.pathname === '/') { const fl = flashes.get(sid); flashes.delete(sid); const ed = url.searchParams.get('edit'); return send(res, 200, page(sess, fl, ed && /^[a-z0-9-]{2,40}$/.test(ed) ? ed : null)); }
      if (req.method === 'GET' && url.pathname === '/diagnose') {
        return send(res, 200, JSON.stringify({ version, profile, node: process.version, uptimeSeconds: Math.round(process.uptime()), ...conn.info(), providerKeysPresent: Object.fromEntries(PROVIDER_KEYS.map((k) => [k, !!env[k]])) }, null, 2), 'application/json; charset=utf-8');
      }
      if (req.method === 'POST') {
        const origin = req.headers.origin;
        const originHost = (() => { try { return new URL(origin).host; } catch { return null; } })();
        // Origin „null“ (Formular unter no-referrer): nur zulassen, wenn der Browser same-origin bestätigt.
        if (origin && (originHost ? originHost !== req.headers.host : req.headers['sec-fetch-site'] !== 'same-origin')) return send(res, 403, 'Origin nicht erlaubt', 'text/plain');
        let raw = ''; let size = 0;
        for await (const chunk of req) { size += chunk.length; if (size > 24000) return send(res, 413, 'zu groß', 'text/plain'); raw += chunk; }
        const form = new URLSearchParams(raw);
        if (!eq(form.get('csrf') ?? '', sess.csrf)) return send(res, 403, 'Ungültige Anfrage', 'text/plain');
        let flash;
        try {
          if (url.pathname === '/pair') { const r = await conn.pair({ baseUrl: form.get('url') ?? '', name: (form.get('name') ?? '').trim(), code: form.get('code') ?? '' }); flash = { ok: true, msg: `Gekoppelt. Bitte die Verbindung in BlogSite bestätigen. Fingerabdruck: ${r.fingerprint.slice(0, 16)}…` }; log('gekoppelt'); }
          else if (url.pathname === '/test') { const r = await conn.check(); flash = r.ok ? { ok: true, msg: `Verbindung in Ordnung (Status: ${r.status}).` } : { ok: false, msg: r.error }; }
          else if (url.pathname === '/renew') { const r = await conn.renew(); flash = { ok: true, msg: `Zertifikat erneuert (gültig bis ${r.notAfter.toISOString().slice(0, 10)}).` }; }
          else if (url.pathname === '/unpair') { conn.store.wipe(); flash = { ok: true, msg: 'Entkoppelt, Schlüssel gelöscht. Die Verbindung in BlogSite bitte widerrufen oder entfernen.' }; }
          else if (gateway && url.pathname === "/mcp/discover") { const r = await gateway.discover(form.get("server") ?? ""); flash = { ok: true, msg: `Erkennung abgeschlossen: ${r.added} neu (gesperrt), ${r.relocked} wegen Änderung wieder gesperrt.` }; }
          else if (gateway && url.pathname === "/mcp/approve") { const n = (k) => form.get(k) || undefined; gateway.registry.approve(form.get("tool") ?? "", { scope: form.get("scope") ?? "", timeoutMs: n("timeoutMs"), maxBytes: n("maxBytes"), budget: n("budget") }); flash = { ok: true, msg: "Tool freigegeben." }; log("mcp-tool freigegeben"); }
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
          else if (runtime && url.pathname === '/agents/cancel') { const n = runtime.sched.cancel(form.get('id') ?? ''); flash = { ok: true, msg: n ? `${n} Lauf/Läufe abgebrochen.` : 'Kein laufender Lauf.' }; }
          else if (runtime && url.pathname === '/outbox/retry') { const n = runtime.outbox.list('failed', 100).filter((x) => runtime.outbox.retry(x.id)).length; flash = { ok: true, msg: n ? `${n} Übertragung(en) werden erneut versucht.` : 'Nichts zu wiederholen.' }; }
          else return send(res, 404, 'Nicht gefunden', 'text/plain');
        } catch (e) { flash = { ok: false, msg: String(e.message ?? e).slice(0, 200) }; }
        flashes.set(sid, flash);
        return send(res, 303, '', 'text/plain', { location: '/' });
      }
      return send(res, 404, 'Nicht gefunden', 'text/plain');
    } catch (e) { log('ui-fehler ' + e.name + ': ' + String(e.message ?? '').slice(0, 120) + ' @ ' + (String(e.stack ?? '').split('\n').find((l) => l.includes('/src/')) ?? '').trim().replace(/^at /, '')); return send(res, 500, 'Fehler', 'text/plain'); }
  });
  return { server, startToken, listen: () => new Promise((r) => server.listen(port, bind, () => r(server.address().port))), close: () => new Promise((r) => server.close(r)), sessions };
}
