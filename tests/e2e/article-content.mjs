// E2E (lokal, SIMULIERT gegen die Dev-Datenbank; KEINE Dev-Cloud): verlustfreier Artikelabruf über Public REST und Public MCP – Hash-Gleichheit, Rekonstruktion,
// ETag/304, manipulierte Cursor, Versionswechsel, Rückzug während der Paginierung, Entwürfe, Schreibwerkzeuge fehlen. Eigener PHP-Server auf Port 8772
// (Dev-Server 8765 bleibt unberührt); nur synthetische Artikel tst-e2e-acs-*, werden aufgeräumt.
import { execFileSync, spawn } from 'node:child_process';
import http from 'node:http';
import crypto from 'node:crypto';
const PORT = 8772; const ROOT = new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
const HERE = new URL('.', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
let failed = 0, passed = 0; const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (c) passed++; else failed++; };
const env = { ...process.env, APP_URL: `http://127.0.0.1:${PORT}`, PUBLIC_MCP: '1', PUBLIC_MCP_TOOLS: '' };
const php = (...a) => execFileSync('powershell', ['-NoProfile', '-File', ROOT + 'tools/php.ps1', ...a], { encoding: 'utf8', env, cwd: HERE }).trim();
const send = (path, method = 'GET', headers = {}, body) => new Promise((res, rej) => { const q = http.request({ host: '127.0.0.1', port: PORT, path, method, headers: { connection: 'close', ...headers, ...(body ? { 'content-length': Buffer.byteLength(body) } : {}) } }, (r) => { const c = []; r.on('data', (d) => c.push(d)); r.on('end', () => res({ status: r.statusCode, headers: r.headers, body: Buffer.concat(c).toString('utf8') })); }); q.on('error', rej); if (body) q.write(body); q.end(); });
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
const J = (r) => JSON.parse(r.body);
const mcp = async (name, args) => J(await send('/mcp/public', 'POST', { 'content-type': 'application/json' }, JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: args } })));
try {
  for (let i = 0; i < 40; i++) { try { await send('/'); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  const mdHash = php('article-content-seed.php', 'seed');
  const base = '/api/public/posts/blog/tst-e2e-acs-pub';
  const v = J(await send(base + '/version'));
  ok(v.hashes?.markdownHash === mdHash, 'REST version: markdownHash entspricht SHA-256 des gespeicherten Markdown');
  // Rekonstruktion über alle Seiten per REST
  let all = '', cur = '', pages = 0, last;
  do { const r = await send(base + '/content?limit=5000' + (cur ? '&cursor=' + encodeURIComponent(cur) : '')); last = J(r); all += last.content; cur = last.nextCursor || ''; pages++; } while (cur && pages < 50);
  ok(pages > 1 && crypto.createHash('sha256').update(all, 'utf8').digest('hex') === mdHash && last.contentHash === mdHash, `REST content: ${pages} Seiten ergeben exakt die Darstellung (SHA-256 über UTF-8-Bytes)`);
  ok(last.totalBytes === Buffer.byteLength(all, 'utf8') && last.totalChars === [...all].length, 'Bytes und Codepoints getrennt und korrekt');
  const pm = await mcp('article_get_content', { area: 'blog', slug: 'tst-e2e-acs-pub', limit: 40000, format: 'markdown' });
  ok(pm.result?.structuredContent?.contentHash === mdHash, 'Public MCP liefert denselben Hash wie REST');
  const o = J(await send(base + '/outline')); ok(o.sections.map((s) => s.id).join() === 'einleitung-vorspann,titel,einleitung,änderungen-seit-dem-letzten-stand,ende', 'REST outline: stabile Abschnittskennungen (auch mit Umlauten)');
  const um = await send(base + '/section/' + encodeURIComponent('änderungen-seit-dem-letzten-stand')); const umj = um.status === 200 ? J(um) : {};
  ok(um.status === 200 && umj.sectionId === 'änderungen-seit-dem-letzten-stand' && crypto.createHash('sha256').update(umj.content, 'utf8').digest('hex') === umj.sectionHash, 'REST section: Kennung mit Umlaut (prozentkodiert) ist abrufbar');
  ok((await send(base + '/section/' + encodeURIComponent('a b'))).status === 404 && (await send(base + '/section/' + encodeURIComponent('x.y'))).status === 404, 'REST section: ungültige Kennungen liefern 404');
  const s = J(await send(base + '/section/einleitung?limit=40000')); ok(crypto.createHash('sha256').update(s.content, 'utf8').digest('hex') === s.sectionHash && s.sectionHash === o.sections[2].sectionHash, 'REST section: sectionHash stimmt mit Outline überein');
  // ETag / 304
  const a = await send(base + '/version'); const etag = a.headers.etag;
  const b = await send(base + '/version', 'GET', { 'if-none-match': etag });
  ok(!!etag && b.status === 304 && b.body === '', 'ETag und bedingter Abruf: HTTP 304 ohne Inhalt');
  // Sichtbarkeit
  ok((await send('/api/public/posts/blog/tst-e2e-acs-draft/content')).status === 404, 'Entwurf ist nicht abrufbar');
  ok((await mcp('article_get_content', { area: 'blog', slug: 'tst-e2e-acs-draft' })).result?.isError === true, 'Public MCP: Entwurf nicht abrufbar');
  const tools = J(await send('/mcp/public', 'POST', { 'content-type': 'application/json' }, '{"jsonrpc":"2.0","id":2,"method":"tools/list"}')).result.tools.map((t) => t.name);
  ok(['article_get_content', 'article_get_outline', 'article_get_section', 'article_get_sources', 'article_get_media', 'article_get_version'].every((n) => tools.includes(n)) && !tools.some((n) => /create|revision|publish|draft|request/.test(n)), 'Public MCP: Lesewerkzeuge vorhanden, keine Schreibwerkzeuge');
  // Cursor: manipuliert, Versionswechsel, Rückzug
  const first = J(await send(base + '/content?limit=5000')); const c0 = first.nextCursor;
  const bad = await send(base + '/content?cursor=' + encodeURIComponent(c0.slice(0, -1) + (c0.endsWith('0') ? '1' : '0'))); ok(bad.status === 400 && J(bad).error === 'cursor_invalid', 'manipulierter Cursor: 400 cursor_invalid');
  php('article-content-seed.php', 'edit');
  const stale = await send(base + '/content?cursor=' + encodeURIComponent(c0)); ok(stale.status === 409 && J(stale).error === 'cursor_stale', 'Versionswechsel während der Paginierung: 409 cursor_stale');
  const fresh = J(await send(base + '/content?limit=5000')); const c1 = fresh.nextCursor;
  php('article-content-seed.php', 'archive');
  ok((await send(base + '/content?cursor=' + encodeURIComponent(c1))).status === 404, 'Rückzug während der Paginierung: alter Cursor liefert 404');
  ok((await mcp('article_get_content', { area: 'blog', slug: 'tst-e2e-acs-pub', cursor: c1 })).result?.isError === true, 'Public MCP: zurückgezogener Artikel auch mit altem Cursor nicht abrufbar');
} catch (e) { console.log('FAIL Ausnahme: ' + e.message); failed++; }
finally { try { php('article-content-seed.php', 'clean'); } catch {} server.kill(); try { execFileSync('powershell', ['-NoProfile', '-Command', `Get-NetTCPConnection -LocalPort ${PORT} -State Listen -ErrorAction SilentlyContinue | ForEach-Object { Stop-Process -Id $_.OwningProcess -Force }`], { stdio: 'ignore' }); } catch {} }
console.log(`article-content: ${passed} PASS, ${failed} FAIL`); process.exit(failed ? 1 : 0);
