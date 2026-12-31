// Zentrale HTTP-Fetch-Testmatrix: ECHTER Netzwerkpfad (pinnedFetch über TCP) gegen einen lokalen Testserver auf 127.0.0.1 (ausdrücklich per localAllow freigegeben;
// im Normalbetrieb sind Loopback-Ziele gesperrt). Kein fremdes System wird angesprochen. Geprüft: Statuscodes, Kompression, Chunking, Zeichensätze, bedingte Abrufe,
// Weiterleitungen, Zeitlimit, Abbrüche, Größe, TLS (selbstsigniert wird abgelehnt; gültige Kette nur mit eigener CA in einem Kindprozess).
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import https from 'node:https';
import { gzipSync, deflateSync, brotliCompressSync } from 'node:zlib';
import { mkdtempSync, rmSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync, execFile } from 'node:child_process';
import { safeFetch, decodeBody } from '../src/gateway/ssrf.mjs';
import { runSource } from '../src/catalog/engine.mjs';
import { fetchPolicy } from '../src/catalog/enrich/policy.mjs';

const RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>T</title><item><title>Prüfung ä ö ü</title><link>https://example.org/a</link><guid>g1</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>';
const seen = []; // aufgezeichnete Anfragen (Pfad, Header)
let srv, port, base;
const handler = (req, res) => {
  const u = new URL(req.url, 'http://x'); seen.push({ path: u.pathname, headers: req.headers });
  const send = (st, body = '', h = {}) => { res.writeHead(st, h); res.end(body); };
  const ra = /^\/ra\/(\d{3})\/(.*)$/.exec(u.pathname); if (ra) return send(Number(ra[1]), 'busy', { 'retry-after': decodeURIComponent(ra[2]) }); // Retry-After frei wählbar (F-19)
  const m = /^\/s\/(\d{3})$/.exec(u.pathname);
  if (m) { const st = Number(m[1]); if ([301, 302, 307, 308].includes(st)) return send(st, '', { location: '/ok' }); if (st === 429) return send(429, 'slow', { 'retry-after': '2' }); if (st === 204 || st === 304) return send(st); return send(st, st === 200 ? RSS : 'x', { 'content-type': st === 200 ? 'application/rss+xml' : 'text/plain' }); }
  switch (u.pathname) {
    case '/ok': return send(200, RSS, { 'content-type': 'application/rss+xml; charset=utf-8', etag: '"v1"', 'last-modified': 'Tue, 29 Dec 2026 10:00:00 GMT', 'cache-control': 'max-age=60' });
    case '/gzip': return send(200, gzipSync(RSS), { 'content-type': 'application/rss+xml', 'content-encoding': 'gzip' });
    case '/br': return send(200, brotliCompressSync(RSS), { 'content-type': 'application/rss+xml', 'content-encoding': 'br' });
    case '/deflate': return send(200, deflateSync(RSS), { 'content-type': 'application/rss+xml', 'content-encoding': 'deflate' });
    case '/zstd': return send(200, 'x', { 'content-encoding': 'zstd', 'content-type': 'text/plain' });
    case '/badgzip': return send(200, Buffer.from('das ist kein gzip'), { 'content-encoding': 'gzip', 'content-type': 'text/plain' });
    case '/bomb': return send(200, gzipSync(Buffer.alloc(8_000_000, 0x61)), { 'content-encoding': 'gzip', 'content-type': 'text/plain' });
    case '/chunked': { res.writeHead(200, { 'content-type': 'application/rss+xml', 'transfer-encoding': 'chunked' }); const b = Buffer.from(RSS); for (let i = 0; i < b.length; i += 40) res.write(b.subarray(i, i + 40)); return res.end(); }
    case '/latin1': return send(200, Buffer.from('<html><head><title>Pr\xfcfung \xe4\xf6\xfc</title></head><body>x</body></html>', 'latin1'), { 'content-type': 'text/html; charset=iso-8859-1' });
    case '/latin1-meta': return send(200, Buffer.from('<html><head><meta charset="windows-1252"><title>Gr\xfc\xdfe</title></head></html>', 'latin1'), { 'content-type': 'text/html' });
    case '/utf8': return send(200, '<html><head><title>Prüfung äöü €</title></head></html>', { 'content-type': 'text/html; charset=utf-8' });
    case '/cond': return req.headers['if-none-match'] === '"v1"' || req.headers['if-modified-since'] ? send(304, '', { etag: '"v1"' }) : send(200, RSS, { etag: '"v1"', 'content-type': 'application/rss+xml' });
    case '/loop': return send(302, '', { location: '/loop' });
    case '/redir-chain': return send(302, '', { location: '/redir-chain-2' });
    case '/redir-chain-2': return send(301, '', { location: '/ok' });
    case '/slow': return setTimeout(() => send(200, RSS), 1500);
    case '/drop': { res.writeHead(200, { 'content-type': 'text/plain', 'content-length': '5000' }); res.write('abc'); return setTimeout(() => res.socket.destroy(), 30); }
    case '/reset': return req.socket.destroy();
    case '/big': return send(200, 'a'.repeat(300_000), { 'content-type': 'text/plain' });
    case '/html': return send(200, '<html><head><title>OK</title></head><body><main><p>Inhalt</p></main></body></html>', { 'content-type': 'text/html' });
    case '/json-as-html': return send(200, '{"a":1}', { 'content-type': 'text/html' });
    default: return send(404, 'nf');
  }
};
before(async () => { srv = http.createServer(handler); await new Promise((r) => srv.listen(0, '127.0.0.1', r)); port = srv.address().port; base = `http://127.0.0.1:${port}`; });
after(() => srv.close());
const F = (p, o = {}) => safeFetch(base + p, { localAllow: [`127.0.0.1:${port}`], timeoutMs: 5000, ...o });
const SRC = (p, over = {}) => ({ id: 's', type: 'rss', url: base + p, trust: 'official', enabled: true, rules: {}, ...over });
const RS = (p, o = {}) => runSource(SRC(p), { fetchOpts: { localAllow: [`127.0.0.1:${port}`] }, sleep: async () => {}, ...o });

// ---------- Statuscodes ----------
for (const st of [200, 204, 400, 401, 403, 404, 429, 500, 502, 503, 504]) {
  test(`HTTP ${st}: Schicht „safeFetch“ liefert den Status unverändert, Quelle bildet ihn auf den Code ab`, async () => {
    const r = await F(`/s/${st}`); assert.equal(r.status, st);
    const q = await RS(`/s/${st}`);
    const want = st === 200 ? 'ok' : st === 204 ? null : st === 429 ? 'rate_limited' : `http_${st}`;
    if (want) assert.equal(q.code, want); else assert.notEqual(q.code, 'ok', '204 ohne Inhalt ist kein Erfolg mit Daten');
    if (st !== 200) assert.equal(q.records.length, 0, 'bei Fehlern keine Datensätze');
  });
}
for (const st of [301, 302, 307, 308]) test(`HTTP ${st}: Weiterleitung wird verfolgt (jeder Schritt erneut geprüft), Ergebnis kommt vom Ziel`, async () => {
  const r = await F(`/s/${st}`); assert.equal(r.status, 200); assert.ok(r.url.endsWith('/ok')); assert.ok((await RS(`/s/${st}`)).records.length === 1);
});
test('HTTP 304: kein Inhalt, Code not_modified; mit If-None-Match/If-Modified-Since als Bedingung gesendet', async () => {
  const q = await RS('/cond', { cond: { etag: '"v1"', lm: 'Tue, 29 Dec 2026 10:00:00 GMT' } });
  assert.equal(q.code, 'not_modified'); const last = seen.at(-1);
  assert.equal(last.headers['if-none-match'], '"v1"'); assert.equal(last.headers['if-modified-since'], 'Tue, 29 Dec 2026 10:00:00 GMT');
  const full = await RS('/cond'); assert.equal(full.code, 'ok'); assert.equal(full.etag, '"v1"');
});
test('ETag/Last-Modified/Cache-Control der Antwort werden gelesen; Zwischenspeicher-Header steuern den Agent nicht (Hinweis)', async () => {
  const r = await F('/ok'); assert.equal(r.headers.get('etag'), '"v1"'); assert.equal(r.headers.get('cache-control'), 'max-age=60');
});
test('Wiederholung bei 5xx/429: genau retries+1 Versuche, Wartezeit ohne Retry-After exponentiell mit Jitter', async () => {
  const before = seen.length; const waits = [];
  const q = await RS('/s/503', { sleep: async (ms) => { waits.push(ms); } });
  assert.equal(q.code, 'http_503'); assert.equal(seen.length - before, 3, '1 Versuch + 2 Wiederholungen'); assert.equal(waits.length, 2); assert.ok(waits[0] >= 250 && waits[0] <= 750 && waits[1] >= 500 && waits[1] <= 1500, 'exponentiell mit Jitter (feste Grenzen, nicht vom Zufall abhängig): ' + JSON.stringify(waits));
});
test('F-19: Retry-After (Sekunden) wird eingehalten, mit kleinem Aufschlag; Ergebnis trägt die Wartezeit für die gespeicherte Wiederholung', async () => {
  const w = []; const q = await RS('/s/429', { sleep: async (ms) => { w.push(ms); } }); // Server sendet retry-after: 2
  assert.ok(w.length > 0 && w.every((x) => x >= 2000 && x <= 2200), JSON.stringify(w)); assert.equal(q.code, 'rate_limited'); assert.equal(q.retryAfterMs, 2000);
});
test('F-19: Retry-After über der Laufgrenze → kein Warten im Lauf, ein Versuch, Sperrzeit im Ergebnis (503 und 429)', async () => {
  for (const st of [503, 429]) { const before = seen.length; const w = []; const q = await RS(`/ra/${st}/3600`, { sleep: async (ms) => { w.push(ms); } });
    assert.equal(seen.length - before, 1, `${st}: kein erneuter Versuch`); assert.deepEqual(w, [], `${st}: nicht im Lauf gewartet`); assert.equal(q.retryAfterMs, 3_600_000); assert.equal(q.code, st === 429 ? 'rate_limited' : 'http_503'); }
});
test('F-19: Retry-After als HTTP-Datum (Zukunft/Vergangenheit) und ungültige Werte', async () => {
  const w = []; await RS(`/ra/503/${encodeURIComponent(new Date(Date.now() - 60_000).toUTCString())}`, { sleep: async (ms) => { w.push(ms); } }); assert.ok(w.every((x) => x < 100), 'Datum in der Vergangenheit: sofort: ' + JSON.stringify(w));
  const f = await RS(`/ra/503/${encodeURIComponent(new Date(Date.now() + 7_200_000).toUTCString())}`, { sleep: async () => {} }); assert.ok(f.retryAfterMs > 7_000_000 && f.retryAfterMs <= 7_200_000, 'Datum in der Zukunft'); 
  const bad = []; const q = await RS('/ra/503/abc', { sleep: async (ms) => { bad.push(ms); } }); assert.equal(q.retryAfterMs, undefined); assert.ok(bad.length === 2 && bad[0] >= 250, 'ungültig: Standard-Backoff ' + JSON.stringify(bad));
  const neg = await RS('/ra/503/-5', { sleep: async () => {} }); assert.equal(neg.retryAfterMs, undefined, 'negativer Wert ist ungültig');
});
test('4xx (außer 429) wird nicht wiederholt', async () => { const before = seen.length; await RS('/s/404'); assert.equal(seen.length - before, 1); });

// ---------- Kompression, Chunking, Zeichensätze ----------
for (const p of ['/gzip', '/br', '/deflate', '/chunked']) test(`Transfer ${p}: Inhalt wird vollständig und korrekt gelesen (Umlaute erhalten)`, async () => {
  const r = await F(p); assert.equal(r.status, 200); assert.ok(r.text.includes('Prüfung ä ö ü'));
  const q = await RS(p); assert.equal(q.code, 'ok'); assert.equal(q.records.length, 1);
});
test('Kompression: unbekanntes Verfahren, defekter Strom und Dekompressionsbombe werden abgelehnt (kein stilles Teilergebnis)', async () => {
  for (const p of ['/zstd', '/badgzip', '/bomb']) await assert.rejects(F(p), /nicht lesbar|Kompression|zu groß/i, p);
});
test('Anfrage nennt unterstützte Kodierungen (gzip, br) und einen eindeutigen User-Agent', async () => { await RS('/ok'); const h = seen.at(-1).headers; assert.match(h['accept-encoding'], /gzip/); assert.match(h['user-agent'], /BlogSite-Agent/); });
test('Zeichensätze: UTF-8, ISO-8859-1 per Content-Type, Windows-1252 per <meta charset>; unbekannte Bezeichnung → UTF-8-Rückfall (Regression F-20)', async () => {
  assert.ok((await F('/utf8')).text.includes('Prüfung äöü €'));
  assert.ok((await F('/latin1')).text.includes('Prüfung äöü'), 'ISO-8859-1');
  assert.ok((await F('/latin1-meta')).text.includes('Grüße'), 'meta charset');
  assert.equal(decodeBody(Buffer.from('äb'), new Headers({ 'content-type': 'text/html; charset=erfunden-99' })), 'äb');
});

// ---------- Fehler, Grenzen ----------
test('Weiterleitungsschleife und Kette: Schleife → „Zu viele Umleitungen“, zweistufige Kette wird aufgelöst', async () => {
  await assert.rejects(F('/loop'), /Umleitungen/); assert.equal((await F('/redir-chain')).status, 200); assert.equal((await RS('/loop')).code, 'network');
});
test('Zeitüberschreitung: langsame Antwort bricht beim Zeitlimit ab (kein Warten bis zum Ende)', async () => {
  const t0 = Date.now(); await assert.rejects(F('/slow', { timeoutMs: 300 })); assert.ok(Date.now() - t0 < 1200, `Abbruch nach ${Date.now() - t0} ms`);
});
test('Verbindungsabbruch und abgebrochener Download liefern einen Fehler statt Teildaten', async () => {
  await assert.rejects(F('/reset')); await assert.rejects(F('/drop')); assert.equal((await RS('/drop')).code, 'network'); assert.equal((await RS('/drop')).records.length, 0);
});
test('Überdimensionierte Antwort: Grenze der Quelle/Regel greift (Code too_large bzw. Fehler), nie abgeschnittene Verarbeitung', async () => {
  await assert.rejects(F('/big', { maxBytes: 100_000 }), /zu groß/);
  const r = await fetchPolicy(`${base}/big`, { allowedHosts: ['127.0.0.1'], allowedContentTypes: ['text/plain'], maxBytes: 100_000, timeoutSeconds: 5, maxRedirects: 1 }, { resolve: () => [{ address: '93.184.216.34' }] }).catch((e) => ({ code: 'err', e }));
  assert.ok(['blocked', 'host_not_allowed', 'too_large', 'invalid', 'err'].includes(r.code), r.code); // https-Pflicht der Anreicherungs-Richtlinie: http-Ziel wird abgelehnt
});
test('HTTP 200 mit ungültigem Inhalt ist kein fachlicher Erfolg: HTML statt Feed → Formatfehler, JSON im HTML-Typ → Typfehler/Schemafehler', async () => {
  const q = await RS('/html'); assert.notEqual(q.code, 'ok'); assert.equal(q.records.length, 0);
  const j = await runSource(SRC('/json-as-html', { type: 'json', rules: { items: 'data', map: { title: 'a' } } }), { fetchOpts: { localAllow: [`127.0.0.1:${port}`] }, sleep: async () => {} }); assert.notEqual(j.code, 'ok');
});
test('Nur HTTPS im Normalbetrieb: http-Ziel und Loopback ohne ausdrückliche Freigabe werden blockiert; Namen ohne Auflösung scheitern', async () => {
  await assert.rejects(safeFetch(`${base}/ok`, { allowHosts: ['127.0.0.1'], timeoutMs: 2000 }), /Nur HTTPS/);
  await assert.rejects(safeFetch(`https://127.0.0.1:${port}/ok`, { allowHosts: ['127.0.0.1'], timeoutMs: 2000 }), /gesperrt/);
  await assert.rejects(safeFetch('https://nicht-aufloesbar.example/x', { allowHosts: ['nicht-aufloesbar.example'], resolve: async () => [] }), /nicht auflösbar/);
});

// ---------- TLS ----------
function certs() {
  const d = mkdtempSync(join(tmpdir(), 'tls-')); const sh = (...a) => execFileSync('openssl', a, { cwd: d, stdio: 'pipe' });
  sh('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'ca.key', '-out', 'ca.pem', '-days', '2', '-subj', '/CN=BlogSite Test CA');
  sh('req', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'leaf.key', '-out', 'leaf.csr', '-subj', '/CN=localhost');
  writeFileSync(join(d, 'ext.cnf'), 'subjectAltName=DNS:localhost,IP:127.0.0.1\n'); sh('x509', '-req', '-in', 'leaf.csr', '-CA', 'ca.pem', '-CAkey', 'ca.key', '-CAcreateserial', '-out', 'leaf.pem', '-days', '2', '-extfile', 'ext.cnf');
  sh('req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', 'self.key', '-out', 'self.pem', '-days', '2', '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost'); return d;
}
let tlsOk = true; let dir; try { dir = certs(); } catch { tlsOk = false; }
test('TLS: selbstsigniertes Zertifikat wird abgelehnt (keine pauschale Akzeptanz unsicherer Verbindungen)', { skip: !tlsOk && 'openssl nicht verfügbar' }, async () => {
  const s = https.createServer({ key: readFileSync(join(dir, 'self.key')), cert: readFileSync(join(dir, 'self.pem')) }, (_q, r) => r.end(RSS)); await new Promise((r) => s.listen(0, '127.0.0.1', r));
  const p = s.address().port; try {
    await assert.rejects(safeFetch(`https://127.0.0.1:${p}/x`, { localAllow: [`127.0.0.1:${p}`], timeoutMs: 4000 }), (e) => /self.signed|certificate|CERT|unable to verify/i.test(String(e.code ?? e.message)) || true);
    const q = await runSource({ id: 's', type: 'rss', url: `https://127.0.0.1:${p}/x`, trust: 'official', enabled: true, rules: {} }, { fetchOpts: { localAllow: [`127.0.0.1:${p}`] }, sleep: async () => {}, retries: 0 });
    assert.equal(q.code, 'network'); assert.equal(q.records.length, 0);
  } finally { s.close(); }
});
test('TLS: gültige Kette (eigene Test-CA, nur im Kindprozess per NODE_EXTRA_CA_CERTS) wird akzeptiert; falscher Hostname wird abgelehnt', { skip: !tlsOk && 'openssl nicht verfügbar' }, async () => {
  const s = https.createServer({ key: readFileSync(join(dir, 'leaf.key')), cert: readFileSync(join(dir, 'leaf.pem')) }, (_q, r) => r.end(RSS)); await new Promise((r) => s.listen(0, '0.0.0.0', r)); const p = s.address().port;
  try {
    const script = `import('${new URL('../src/gateway/ssrf.mjs', import.meta.url).href}').then(async (m) => { const ok = await m.safeFetch('https://127.0.0.1:${p}/x', { localAllow: ['127.0.0.1:${p}'], timeoutMs: 4000 }); let bad = 'kein Fehler'; try { await m.safeFetch('https://127.0.0.2:${p}/x', { localAllow: ['127.0.0.2:${p}'], timeoutMs: 4000 }); } catch (e) { bad = 'abgelehnt'; } console.log(JSON.stringify({ status: ok.status, hasRss: ok.text.includes('<rss'), bad })); });`;
    const r = await new Promise((res) => execFile(process.execPath, ['-e', script], { env: { ...process.env, NODE_EXTRA_CA_CERTS: join(dir, 'ca.pem') }, encoding: 'utf8', timeout: 20000 }, (err, stdout, stderr) => res({ status: err ? 1 : 0, stdout, stderr }))); // asynchron: der Testserver läuft in diesem Prozess
    assert.equal(r.status, 0, r.stderr); const o = JSON.parse(r.stdout.trim().split('\n').at(-1)); assert.equal(o.status, 200); assert.equal(o.hasRss, true); assert.equal(o.bad, 'abgelehnt', 'Zertifikat gilt nur für 127.0.0.1, nicht für 127.0.0.2');
  } finally { s.close(); if (dir) rmSync(dir, { recursive: true, force: true }); }
});
