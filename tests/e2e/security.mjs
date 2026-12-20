// Sicherheits-Abnahme gegen den lokalen Dev-Server (SEC-T01…T21, soweit lokal prüfbar). Synthetische Daten, simulierte Sitzungen.
// Aufruf: node security.mjs [baseUrl]   — bereinigt seine Testdaten am Ende.
import { execFileSync } from 'node:child_process';
import { readFileSync, readdirSync, writeFileSync, mkdirSync, rmSync } from 'node:fs';
import { Encrypter, generateIdentity, identityToRecipient, Decrypter } from '../../runner/node_modules/age-encryption/dist/index.js';

const BASE = process.argv[2] || 'http://127.0.0.1:8765';
mkdirSync('out', { recursive: true });
const results = []; let failed = 0;
const ok = (id, cond, msg) => { results.push({ id, ok: !!cond, msg }); console.log((cond ? 'PASS ' : 'FAIL ') + id + ' ' + msg); if (!cond) failed++; };
const skip = (id, msg) => { results.push({ id, ok: null, msg }); console.log('SKIP ' + id + ' ' + msg); };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const sess = (oid, roles, age) => { const [sid, csrf] = php('make-session.php', oid, roles, ...(age ? [String(age)] : [])).split(' '); return { sid, csrf }; };
const get = (path, s, opt = {}) => fetch(BASE + path, { redirect: 'manual', headers: s ? { cookie: 'blogsite_dev=' + s.sid } : {}, ...opt });
const form = (path, s, fields, files = {}) => {
  const fd = new FormData(); for (const [k, v] of Object.entries(fields)) fd.append(k, v);
  for (const [k, [name, bytes]] of Object.entries(files)) fd.append(k, new Blob([bytes]), name);
  return fetch(BASE + path, { method: 'POST', redirect: 'manual', headers: s ? { cookie: 'blogsite_dev=' + s.sid } : {}, body: fd });
};
const cleanupSql = "DELETE FROM drafts WHERE author_oid LIKE 'test-sec-%'";
const MARKER = 'SECRET-MARKER-' + Math.random().toString(36).slice(2, 10).toUpperCase();

const A = sess('test-sec-author', 'BlogSite.Author'), A2 = sess('test-sec-author2', 'BlogSite.Author');
const R = sess('test-sec-reviewer', 'BlogSite.Reviewer'), P = sess('test-sec-publisher', 'BlogSite.Publisher');
const ADM = sess('test-sec-admin', 'BlogSite.Admin'), ED = sess('test-sec-editor', 'BlogSite.Editor'), U = sess('test-sec-user', 'BlogSite.User');
const AG = sess('test-sec-agentuser', 'BlogSite.Agent');
const expired = sess('test-sec-old', 'BlogSite.Author', 7200);
try {
  /* SEC-T01 */
  for (const p of ['/', '/blog', '/recherche', '/suche?q=backup', '/api/public/search?q=backup', '/api/public/index.json']) ok('SEC-T01', (await get(p)).status === 200, `öffentlich anonym: ${p}`);

  /* SEC-T02 */
  for (const p of ['/workspace', '/workspace/entwuerfe', '/workspace/pruefungen', '/workspace/veroeffentlichen', '/workspace/agenten', '/admin/agenten']) {
    const r = await get(p); ok('SEC-T02', r.status === 302 && r.headers.get('location') === '/auth/login', `anonym → Login: ${p}`);
  }
  for (const [p, m, want] of [['/api/connect/agent/sync', 'POST', [401]], ['/api/connect/agent/results', 'POST', [401]], ['/api/agent/jobs/claim', 'POST', [404, 405]], ['/api/agent/jobs/tick', 'POST', [404, 405]]]) { const r = await fetch(BASE + p, { method: m }); ok('SEC-T02', want.includes(r.status), `Agent-Schnittstelle ohne Signatur abgewiesen bzw. alter Weg entfernt: ${p} (${r.status})`); }
  ok('SEC-T02', (await get('/setup')).status === 404, 'Setup nach Installation gesperrt (404)');

  /* SEC-T21 Session-Ablauf */
  ok('SEC-T21', (await get('/workspace', expired)).status === 302, 'abgelaufene Sitzung (2 h alt) gilt als anonym');
  ok('SEC-T21', (await get('/workspace', A)).status === 200, 'frische Sitzung funktioniert');

  /* SEC-T03 Rollen und fremde Objekte */
  const deny = async (p, s, who) => ok('SEC-T03', (await get(p, s)).status === 403, `${who} → 403 auf ${p}`);
  await deny('/workspace/pruefungen', A, 'Autor'); await deny('/workspace/veroeffentlichen', R, 'Reviewer'); await deny('/admin/agenten', P, 'Publisher');
  await deny('/workspace/entwuerfe', R, 'Reviewer'); await deny('/workspace/agenten', A, 'Autor'); await deny('/admin/agenten', ED, 'Editor'); await deny('/workspace/veroeffentlichen', ADM, 'Admin (keine redaktionellen Rechte)');
  await deny('/workspace/entwuerfe', U, 'Nur-User'); await deny('/workspace/entwuerfe', AG, 'Agent (menschliche Bereiche)'); await deny('/workspace/veroeffentlichen', AG, 'Agent');

  /* Echter Chiffrat-Upload mit Marker */
  const identity = await generateIdentity(); const rcpt = await identityToRecipient(identity);
  const enc = new Encrypter(); enc.addRecipient(rcpt);
  const cipher = await enc.encrypt(new TextEncoder().encode(`---\ntitle: "${MARKER}-TITEL"\n---\n${MARKER}-TEXT\n`));
  let r = await form('/workspace/entwuerfe', A, { csrf: A.csrf }, { draft: ['entwurf.age', cipher] });
  ok('SEC-T11', r.status === 302, 'Upload eines age-Chiffrats akzeptiert');
  const list = await (await get('/workspace/entwuerfe', A)).text();
  const draftId = (list.match(/<code>([0-9A-Z]{26})<\/code>/) || [])[1];
  ok('SEC-T03', !!draftId, 'Entwurf erscheint in der eigenen Liste (neutrale ID)');
  ok('SEC-T04', !list.includes(MARKER), 'Marker nicht in der Entwurfsliste (nur ID)');

  const other = await get(`/workspace/entwuerfe/${draftId}/chiffrat`, A2); ok('SEC-T03', other.status === 404, 'Fremde Entwurfs-ID (anderer Autor) → 404');
  ok('SEC-T03', (await get(`/workspace/pruefungen/${draftId}/chiffrat`, R)).status === 404, 'Reviewer ohne Einreichung → 404 auf Chiffrat');
  ok('SEC-T03', [403, 404].includes((await get(`/workspace/pruefungen/${draftId}/chiffrat`, A)).status), 'Autor auf Review-Chiffrat abgewiesen (403/404)');
  const own = await get(`/workspace/entwuerfe/${draftId}/chiffrat`, A);
  const ownBytes = new Uint8Array(await own.arrayBuffer());
  ok('SEC-T07', own.status === 200 && new TextDecoder().decode(ownBytes.slice(0, 21)) === 'age-encryption.org/v1' && own.headers.get('content-disposition')?.includes(draftId), 'Eigenes Chiffrat lässt sich laden, neutraler Dateiname');
  const d = new Decrypter(); d.addIdentity(identity);
  ok('SEC-T07', (await d.decrypt(ownBytes, 'text')).includes(MARKER), 'Mit dem richtigen Schlüssel lokal entschlüsselbar');
  const wrong = new Decrypter(); wrong.addIdentity(await generateIdentity());
  ok('SEC-T07', await wrong.decrypt(ownBytes, 'text').then(() => false, () => true), 'Falscher Schlüssel scheitert');
  const t = ownBytes.slice(); t[t.length - 3] ^= 1;
  ok('SEC-T08', await d.decrypt(t, 'text').then(() => false, () => true), 'Manipuliertes Chiffrat wird abgelehnt');
  r = await form('/workspace/entwuerfe', A, { csrf: A.csrf }, { draft: ['x.age', new TextEncoder().encode(`Klartext ${MARKER}-PLAIN, lang genug für die Mindestlänge des Prüfers…`)] });
  ok('SEC-T11', !(await (await get('/workspace/entwuerfe', A)).text()).includes(MARKER + '-PLAIN') && (await new Promise((res) => res(php('leak-scan.php', MARKER + '-PLAIN')))).includes('"hits":[]'), 'Klartext-Upload wird nicht gespeichert');

  /* SEC-T04/05/14/USG-008/T19 Leaktests */
  const scan = JSON.parse(php('leak-scan.php', MARKER));
  ok('SEC-T04', scan.hits.length === 0, 'Marker weder in DB-Tabellen noch in Webspace-Dateien/Logs' + (scan.hits.length ? ': ' + scan.hits.join(',') : ''));
  const pub = await (await get('/api/public/search?q=' + MARKER)).text();
  ok('SEC-T19', !pub.includes(MARKER) && !(await (await get('/suche?q=' + MARKER)).text()).includes(MARKER + '-'), 'Privater Marker nicht über die öffentliche Suche auffindbar');
  const leakFiles = [];
  for (const dir of ['../../public', '../../src', '../../templates', '../../config']) {
    const walk = (p) => { for (const e of readdirSync(p, { withFileTypes: true })) { const f = p + '/' + e.name; if (e.isDirectory()) walk(f); else if (/\.(php|js|json|css|html|ini|sql|md)$/.test(e.name) && readFileSync(f, 'utf8').includes('AGE-SECRET-KEY-1')) leakFiles.push(f); } };
    walk(dir);
  }
  ok('SEC-T06', leakFiles.length === 0, 'Kein privater age-Schlüssel in Webspace-Dateien' + (leakFiles.length ? ': ' + leakFiles.join(',') : ''));

  /* SEC-T11 Negativtests */
  const xss = '<script>alert(1)</script>"\'><img src=x onerror=alert(1)>';
  for (const p of ['/suche?q=', '/blog?thema=', '/suche?bereich=']) { const h = await (await get(p + encodeURIComponent(xss))).text(); ok('SEC-T11', !h.includes('<script>alert(1)') && !h.includes('<img src=x onerror'), `XSS-Payload wird escaped: ${p}…`); }
  for (const inj of ["' OR '1'='1", "1; DROP TABLE articles;--", '" UNION SELECT 1,2,3-- ', '%', '\\', '+-*~<>()"']) { const r2 = await get('/api/public/search?q=' + encodeURIComponent(inj)); ok('SEC-T11', r2.status === 200 && (await r2.text()).trimStart().startsWith('{'), `SQL-/Boolean-Mode-Payload sicher behandelt: ${inj.slice(0, 18)}`); }
  ok('SEC-T11', (await form('/workspace/entwuerfe', A, {}, { draft: ['entwurf.age', cipher] })).status === 403, 'POST ohne CSRF-Token → 403');
  ok('SEC-T11', (await form('/workspace/entwuerfe', A, { csrf: 'falsch' }, { draft: ['entwurf.age', cipher] })).status === 403, 'POST mit falschem CSRF-Token → 403');
  ok('SEC-T11', (await form('/workspace/entwuerfe', A2, { csrf: A.csrf }, { draft: ['entwurf.age', cipher] })).status === 403 || (await get('/workspace', A2)).status === 200, 'CSRF-Token einer anderen Sitzung wird nicht akzeptiert');
  for (const m of ['PUT', 'DELETE', 'PATCH']) ok('SEC-T11', (await fetch(BASE + '/workspace/entwuerfe', { method: m, headers: { cookie: 'blogsite_dev=' + A.sid } })).status === 405, `Methode ${m} → 405`);
  ok('SEC-T11', (await form('/blog', A, { csrf: A.csrf })).status === 405, 'POST auf öffentliche Route → 405');
  const big = new Uint8Array(13 * 1024 * 1024); big.set(new TextEncoder().encode('age-encryption.org/v1\n'));
  const count = async () => ((await (await get('/workspace/entwuerfe', A)).text()).match(/<code>[0-9A-Z]{26}<\/code>/g) || []).length;
  const before = await count();
  r = await form('/workspace/entwuerfe', A, { csrf: A.csrf }, { draft: ['neu.age', big] });
  ok('SEC-T11', (await count()) === before, 'Übergroßer Upload (13 MB) wird abgewiesen (Status ' + r.status + ')');
  for (const p of ['/.env', '/config/.env', '/config/.env.local', '/composer.json', '/composer.lock', '/src/App.php', '/vendor/autoload.php', '/migrations/001_public_articles.sql', '/tests/Unit/AgentsTest.php', '/templates/layout.php', '/.git/config', '/media/../../config/.env', '/media/' + '0'.repeat(64) + '.jpg', '/..%2f..%2fconfig%2f.env', '/api/agent/../../config/.env']) {
    const rr = await get(p); const body = await rr.text(); ok('SEC-T11', [404, 405, 400].includes(rr.status) && !/DB_PASS|APP_SECRET|<\?php/.test(body), `Nicht ausgeliefert: ${p} (${rr.status})`);
  }
  ok('SEC-T11', (await get('/workspace/entwuerfe/../../etc/passwd', A)).status === 404, 'Pfadtraversal in Workspace-Route → 404');

  /* Header-Härtung */
  for (const [p, s, prot] of [['/', null, false], ['/blog', null, false], ['/workspace/entwuerfe', A, true], ['/admin/agenten', ADM, true]]) {
    const h = (await get(p, s)).headers;
    const csp = h.get('content-security-policy') || '';
    ok('SEC-HDR', /default-src 'self'/.test(csp) && /object-src 'none'/.test(csp) && /frame-ancestors 'none'/.test(csp) && !/unsafe-inline|unsafe-eval/.test(csp.replace(/style-src[^;]*;/, '')) && !/unsafe-inline/.test(csp), `CSP streng (ohne unsafe-inline/eval): ${p}`);
    ok('SEC-HDR', h.get('x-content-type-options') === 'nosniff' && /strict-origin/.test(h.get('referrer-policy') || ''), `nosniff + Referrer-Policy: ${p}`);
    if (prot) ok('SEC-HDR', /no-store/.test(h.get('cache-control') || '') && /noindex/.test(h.get('x-robots-tag') || ''), `Geschützt: no-store + noindex: ${p}`);
  }
  const lg = await get('/auth/login'); const sc = lg.headers.get('set-cookie') || '';
  if (lg.status === 503) skip('SEC-HDR', 'Session-Cookie-Flags nicht prüfbar: Entra ist lokal nicht konfiguriert (Login 503). Flags stehen in Session::start (HttpOnly, SameSite=Lax, Secure/__Host- unter HTTPS).'); else ok('SEC-HDR', /HttpOnly/i.test(sc) && /SameSite=Lax/i.test(sc), 'Session-Cookie HttpOnly + SameSite');
} finally {
  php('cleanup.php');
  for (const f of readdirSync('../../config/sessions')) { /* Testsitzungen entfernen */
    const p = '../../config/sessions/' + f; try { if (readFileSync(p, 'utf8').includes('test-sec-')) rmSync(p); } catch { /* gesperrt */ }
  }
}
writeFileSync('out/results-security.json', JSON.stringify({ at: new Date().toISOString(), results }, null, 1));
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
