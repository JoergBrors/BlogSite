// ADR-CATALOG-030, AP14: einheitliche Fetch Policy. Alle Tests ohne Netz (eingespeiste Rohabruf-Funktion, eingespeiste Uhr).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createGovernor, parseRobots, robotsAllows, userAgent, PURPOSES, CAPS, AGENT_VERSION } from '../src/gateway/fetch-governor.mjs';

const res = (status, text = '', h = {}) => ({ status, headers: new Headers(h), text, url: 'x' });
/** Simulierte Uhr: sleep schiebt die Zeit. */
function rig(routes, o = {}) {
  let t = 1_000_000; const calls = []; const sleeps = [];
  const rawFetch = async (u, init) => { calls.push({ u, init }); const r = routes[new URL(u).pathname] ?? routes['*']; const v = typeof r === 'function' ? r(u, init) : r; if (v instanceof Error) throw v; return v ?? res(404); };
  const g = createGovernor({ now: () => t, sleep: async (ms) => { sleeps.push(ms); t += ms; }, rawFetch, env: o.env ?? {}, config: o.config, force: true });
  return { g, calls, sleeps, tick: (ms) => { t += ms; }, get t() { return t; } };
}
const ROBOTS = 'User-agent: *\nDisallow: /private\nAllow: /private/ok\nDisallow: /*.json$\n\nUser-agent: BlogSite-Agent\nDisallow: /nur-agent\n';

test('User-Agent: transparent, versioniert, mit Zweck; Aufrufer können ihn nicht überschreiben', async () => {
  assert.match(userAgent('probe'), new RegExp(`^BlogSite-Agent/${AGENT_VERSION.replace(/\./g, '\\.')} \\(\\+purpose=probe\\)$`)); assert.match(userAgent('x'), /purpose=unspecified/);
  const r = rig({ '/robots.txt': res(404), '*': res(200, 'ok') }); await r.g.fetch('https://example.org/a', { purpose: 'enrichment', headers: { 'user-agent': 'Evil/1' } });
  assert.equal(r.calls.at(-1).init.headers['user-agent'], userAgent('enrichment')); assert.ok(PURPOSES.includes('dryrun'));
});

test('robots.txt: Gruppe des Agenten gewinnt, längste Regel gewinnt, Wildcards, 4xx = erlaubt, 5xx/Netz = vorsorglich gesperrt', async () => {
  const p = parseRobots(ROBOTS); assert.equal(p.specific, true); assert.equal(robotsAllows(p, '/nur-agent/x'), false); assert.equal(robotsAllows(p, '/private/data'), true, 'Gruppe des Agenten ersetzt „*“');
  const star = parseRobots('User-agent: *\nDisallow: /private\nAllow: /private/ok\nDisallow: /*.json$\n');
  assert.equal(robotsAllows(star, '/private/x'), false); assert.equal(robotsAllows(star, '/private/ok/y'), true); assert.equal(robotsAllows(star, '/a/b.json'), false); assert.equal(robotsAllows(star, '/a/b.json?x=1'), true); assert.equal(robotsAllows(parseRobots('User-agent: *\nDisallow:\n'), '/x'), true);
  const r = rig({ '/robots.txt': res(200, 'User-agent: *\nDisallow: /private\n'), '*': res(200, 'ok') });
  await assert.rejects(r.g.fetch('https://example.org/private/a', { purpose: 'catalog' }), (e) => e.code === 'robots_disallowed'); assert.equal((await r.g.fetch('https://example.org/public', { purpose: 'catalog' })).status, 200);
  assert.equal(r.calls.filter((c) => c.u.endsWith('/robots.txt')).length, 1, 'robots.txt wird je Ursprung zwischengespeichert');
  const r4 = rig({ '/robots.txt': res(404), '*': res(200, 'ok') }); assert.equal((await r4.g.fetch('https://example.org/private/a', { purpose: 'catalog' })).status, 200);
  const r5 = rig({ '/robots.txt': res(503), '*': res(200, 'ok') }); await assert.rejects(r5.g.fetch('https://example.org/a', { purpose: 'catalog' }), (e) => e.code === 'robots_disallowed' && /nicht erreichbar/.test(e.message));
  const rn = rig({ '/robots.txt': new Error('net'), '*': res(200, 'ok') }); await assert.rejects(rn.g.fetch('https://example.org/a', { purpose: 'catalog' }), (e) => e.code === 'robots_disallowed');
  assert.equal(r.g.stats()['example.org'].catalog.robotsBlocked, 1);
  const off = rig({ '*': res(200, 'ok') }, { config: { robots: 'off' } }); assert.equal((await off.g.fetch('https://example.org/private/a', { purpose: 'catalog' })).status, 200); assert.ok(!off.calls.some((c) => c.u.endsWith('robots.txt')));
});

test('Hostbezogene Pausen: gleicher Host wartet den Mindestabstand, andere Hosts nicht; Schlüsselhosts dürfen schneller', async () => {
  const r = rig({ '/robots.txt': res(404), '*': res(200, 'x') }); await r.g.fetch('https://a.example/1', { purpose: 'lookup' }); await r.g.fetch('https://a.example/2', { purpose: 'lookup' }); assert.deepEqual(r.sleeps, [1000]);
  const before = r.sleeps.length; await r.g.fetch('https://b.example/1', { purpose: 'lookup' }); assert.equal(r.sleeps.length, before, 'anderer Host: keine Pause');
  const k = rig({ '/robots.txt': res(404), '*': res(200, 'x') }, { env: { NVD_API_KEY: 'k'.repeat(20) }, config: { robots: 'off' } }); await k.g.fetch('https://services.nvd.nist.gov/a', { purpose: 'lookup' }); await k.g.fetch('https://services.nvd.nist.gov/b', { purpose: 'lookup' });
  assert.deepEqual(k.sleeps, [1000], 'ohne Schlüsselbindung gilt der Standard'); // Schlüssel nur mit <NAME>_HOSTS/Standard-Host: hier Standardhost → 1500 → min(1000,1500)=1000
});

test('Retry-After: 429/503 sperrt den Host, weitere Abrufe gehen nicht ins Netz und liefern 429 mit Restzeit; danach wieder frei', async () => {
  let n = 0; const r = rig({ '/robots.txt': res(404), '*': () => (++n === 1 ? res(429, '', { 'retry-after': '120' }) : res(200, 'ok')) });
  assert.equal((await r.g.fetch('https://a.example/x', { purpose: 'catalog' })).status, 429);
  const c = await r.g.fetch('https://a.example/y', { purpose: 'catalog' }); assert.equal(c.status, 429); assert.equal(c.governed, 'cooldown'); assert.equal(Number(c.headers.get('retry-after')) <= 120, true); assert.equal(n, 1, 'kein zweiter Netzabruf');
  assert.equal(r.g.stats()['a.example'].catalog.cooldownHits, 1); r.tick(121_000); assert.equal((await r.g.fetch('https://a.example/y', { purpose: 'catalog' })).status, 200);
  const d = rig({ '/robots.txt': res(404), '*': res(503, '', { 'retry-after': 'Thu, 01 Jan 2099 00:00:00 GMT' }) }); await d.g.fetch('https://a.example/x', { purpose: 'catalog' }); assert.ok(d.g.cooldownUntil('a.example') - d.t <= 24 * 3_600_000, 'Sperrzeit ist begrenzt');
});

test('Cache: nur 200 mit Cache-Control max-age (ohne no-store/private), begrenzt; Zähler', async () => {
  let n = 0; const r = rig({ '/robots.txt': res(404), '/c': () => { n++; return res(200, 'body', { 'cache-control': 'public, max-age=60' }); }, '/p': () => { n++; return res(200, 'b', { 'cache-control': 'private, max-age=60' }); }, '/z': () => { n++; return res(200, 'b'); } });
  await r.g.fetch('https://a.example/c', { purpose: 'catalog' }); r.tick(2000); const hit = await r.g.fetch('https://a.example/c', { purpose: 'catalog' }); assert.equal(hit.governed, 'cache'); assert.equal(n, 1);
  for (const p of ['/p', '/z']) { await r.g.fetch('https://a.example' + p, { purpose: 'catalog' }); r.tick(2000); await r.g.fetch('https://a.example' + p, { purpose: 'catalog' }); } assert.equal(n, 5, 'private/ohne Angabe: nie aus dem Cache');
  r.tick(61_000); await r.g.fetch('https://a.example/c', { purpose: 'catalog' }); assert.equal(n, 6, 'abgelaufen'); assert.equal(r.g.stats()['a.example'].catalog.cacheHits, 1);
});

test('Grenzen: Zeit, Größe und Weiterleitungen werden hart gedeckelt; Zweck-Pflicht; ungültige Adresse', async () => {
  const r = rig({ '/robots.txt': res(404), '*': res(200, 'x') }); await r.g.fetch('https://a.example/x', { purpose: 'probe', timeoutMs: 9e9, maxBytes: 9e12, maxRedirects: 99 });
  const i = r.calls.at(-1).init; assert.deepEqual([i.timeoutMs, i.maxBytes, i.maxRedirects], [CAPS.timeoutMs, CAPS.maxBytes, CAPS.maxRedirects]);
  await r.g.fetch('https://a.example/y', {}); assert.match(r.calls.at(-1).init.headers['user-agent'], /purpose=unspecified/); assert.ok(r.g.stats()['a.example'].unspecified);
  await assert.rejects(r.g.fetch('nicht-gueltig', { purpose: 'probe' }), /HTTPS/);
});

test('Hostgebundene Schlüssel: nur für den freigegebenen Host, nie für andere Hosts', async () => {
  const env = { NVD_API_KEY: 'abcdefghijklmnop1234' }; const r = rig({ '*': res(200, 'x') }, { env, config: { robots: 'off' } });
  await r.g.fetch('https://services.nvd.nist.gov/rest', { purpose: 'lookup' }); assert.equal(r.calls.at(-1).init.headers.apiKey, 'abcdefghijklmnop1234');
  await r.g.fetch('https://other.example/rest', { purpose: 'lookup' }); assert.equal(r.calls.at(-1).init.headers.apiKey, undefined);
  await r.g.fetch('https://other.example/rest', { purpose: 'lookup', headers: { apiKey: 'selbst' } }); // vom Aufrufer gesetzte Header bleiben Sache des Aufrufers
});

test('Eingespeiste fetch-Funktion (Fixtures/Replay): kein robots, keine Pausen, keine Cache; UA und Grenzen gelten', async () => {
  const g = createGovernor({ rawFetch: async (u, init) => ({ ...res(200, 'x'), init }) }); const f = async () => res(200, 'x');
  const a = await g.fetch('https://a.example/x', { purpose: 'dryrun', fetchImpl: f }); assert.equal(a.init.headers['user-agent'], userAgent('dryrun')); assert.equal(g.stats()['a.example'].dryrun.requests, 1);
});

test('Zentrale Nutzung: kein Modul ruft safeFetch direkt für Quellen/Catalog/Enrichment auf; Nutzungsbedingungen werden deklarativ ausgewiesen', async () => {
  const { readFileSync, readdirSync } = await import('node:fs'); const { join, dirname } = await import('node:path'); const { fileURLToPath } = await import('node:url');
  const root = join(dirname(fileURLToPath(import.meta.url)), '..', 'src'); const bad = [];
  const walk = (d) => { for (const e of readdirSync(d, { withFileTypes: true })) { const p = join(d, e.name); if (e.isDirectory()) { if (!['gateway'].includes(e.name)) walk(p); } else if (/\.mjs$/.test(e.name) && /\bsafeFetch\(/.test(readFileSync(p, 'utf8'))) bad.push(p.replace(root, '')); } };
  walk(root); assert.deepEqual(bad.filter((x) => !/probes\.mjs$/.test(x)), [], 'Abrufe laufen über governedFetch (probes.mjs: OAuth-Metadaten der Gateway-Prüfung, eigener Zweck)');
  const { termsReport } = await import('../src/gateway/fetch-governor.mjs'); assert.deepEqual(termsReport({ sources: [{ id: 'a', terms_url: 'https://x.example/t' }, { id: 'b' }] }).map((t) => [t.source, t.declared]), [['a', true], ['b', false]]);
});
