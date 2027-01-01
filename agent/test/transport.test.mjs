// P0 Transport & Quality: gemeinsamer sicherer Transport, strukturierte Fehlercodes, Retries, keine falschen PASS bei 0 Datensätzen.
// Synthetisch (eingespeiste Transportfunktion, Fake-DNS); keine Live-Abrufe.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { classifyError, diagnose } from '../src/gateway/transport.mjs';
import { safeFetch } from '../src/gateway/ssrf.mjs';
import { createGovernor, setGovernor } from '../src/gateway/fetch-governor.mjs';
import { fetchPolicy } from '../src/catalog/enrich/policy.mjs';
import { probeSource } from '../src/catalog/probe.mjs';
import { runSource } from '../src/catalog/engine.mjs';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate } from '../src/catalog/quality.mjs';

const PUBDNS = async () => [{ address: '93.184.216.34', family: 4 }];
const WP = 'https://example.org/wp-json/wp/v2/posts?per_page=5&_fields=id,title,date,link&orderby=date&order=desc';
const body = JSON.stringify([{ id: 1, title: { rendered: 'A' }, date: '2026-12-20T10:00:00', link: 'https://example.org/a' }, { id: 2, title: { rendered: 'B' }, date: '2026-12-21T10:00:00', link: 'https://example.org/b' }]);
const ok = () => new Response(body, { status: 200, headers: { 'content-type': 'application/json' } });
const err = (code, msg = code) => Object.assign(new TypeError('fetch failed'), { cause: Object.assign(new Error(msg), { code }) });

test('Klassifikation: DNS, TCP, TLS, Timeout, SSRF, Host, Redirects, Größe, Programmfehler', () => {
  const c = (e) => classifyError(e).code;
  assert.equal(c(err('ENOTFOUND')), 'dns_failure'); assert.equal(c(err('ECONNREFUSED')), 'tcp_refused'); assert.equal(c(err('ENETUNREACH')), 'tcp_unreachable');
  assert.equal(c(err('ECONNRESET')), 'tcp_reset'); assert.equal(c(err('CERT_HAS_EXPIRED')), 'tls_failure'); assert.equal(c(err('UNABLE_TO_VERIFY_LEAF_SIGNATURE')), 'tls_failure');
  assert.equal(c(Object.assign(new Error('x'), { name: 'TimeoutError' })), 'timeout');
  assert.equal(c(new Error('Zieladresse gesperrt (privat/lokal/Metadaten)')), 'ssrf_blocked'); assert.equal(c(new Error('Host nicht in der Erlaubnisliste')), 'host_not_allowed');
  assert.equal(c(new Error('Zu viele Umleitungen')), 'too_many_redirects'); assert.equal(c(new Error('Antwort zu groß')), 'too_large');
  assert.equal(c(new TypeError('base is not a function')), 'transport_unavailable');
  for (const k of ['ssrf_blocked', 'host_not_allowed', 'tls_failure']) assert.equal(classifyError(new Error(k === 'tls_failure' ? 'certificate' : k === 'ssrf_blocked' ? 'gesperrt' : 'Erlaubnisliste')).retryable, false, `${k} nie wiederholen`);
  assert.equal(classifyError(err('ENOTFOUND')).retryable, true);
});

test('Diagnose enthält keine Query-Parameter, Tokens oder Stacktraces', () => {
  const e = Object.assign(new Error('failed https://example.org/x?token=GEHEIM123&a=1 Bearer abcdef'), { cause: err('ENOTFOUND') });
  const d = diagnose({ url: 'https://example.org/p?apikey=GEHEIM123', classified: classifyError(e), ms: 5, agentVersion: '0.2.8' });
  const s = JSON.stringify(d); assert.ok(!/GEHEIM123/.test(s)); assert.ok(!/abcdef/.test(s)); assert.equal(d.runtimeVersion, '0.2.8'); assert.ok(d.causes.length >= 1); assert.match(d.target, /\?…$/);
});

test('SSRF: private Ziele, falsche Hosts und Redirect auf Loopback werden nie abgerufen', async () => {
  let calls = 0; const f = async () => { calls++; return ok(); };
  await assert.rejects(() => safeFetch('https://example.org/x', { allowHosts: ['example.org'], resolve: async () => [{ address: '10.0.0.5' }], fetchImpl: f }), (e) => e.tcode === 'ssrf_blocked');
  await assert.rejects(() => safeFetch('https://evil.example/x', { allowHosts: ['example.org'], resolve: PUBDNS, fetchImpl: f }), (e) => e.tcode === 'host_not_allowed');
  const red = async (u) => (u.includes('/start') ? new Response('', { status: 302, headers: { location: 'https://example.org/next' } }) : ok());
  const r = await safeFetch('https://example.org/start', { allowHosts: ['example.org'], resolve: PUBDNS, fetchImpl: red }); assert.equal(r.status, 200);
  const loop = async () => new Response('', { status: 302, headers: { location: 'https://example.org/again' } });
  await assert.rejects(() => safeFetch('https://example.org/a', { allowHosts: ['example.org'], resolve: PUBDNS, fetchImpl: loop, maxRedirects: 2 }), (e) => e.tcode === 'too_many_redirects');
  assert.equal(calls, 0);
});

test('Identische URL (WordPress-JSON, mehrere Query-Parameter) auf allen Transportpfaden unverändert', async () => {
  const seen = []; const f = async (u) => { seen.push(u); return ok(); };
  const http = { allowedHosts: ['example.org'], allowedContentTypes: ['application/json'], maxBytes: 100000, timeoutSeconds: 5, maxRedirects: 2 };
  assert.equal((await fetchPolicy(WP, http, { fetchImpl: f, resolve: PUBDNS })).code, 'ok');
  assert.equal((await probeSource(WP, { fetchImpl: f, resolve: PUBDNS })).code, 'ok');
  const src = { id: 'wp', type: 'json', url: WP, rules: { map: { external_id: 'id', title: 'title.rendered', published_at: 'date', canonical_url: 'link' } } };
  assert.equal((await runSource(src, { fetchOpts: { fetchImpl: f, resolve: PUBDNS }, retries: 0 })).code, 'ok');
  const d = await runDryRun({ key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [{ ...src, enabled: true }] } }, { mode: 'live', allowLive: true, fetchImpl: f, resolve: PUBDNS });
  assert.equal(d.sources[0].code, 'ok');
  assert.ok(seen.length >= 4 && seen.every((u) => u === WP), `alle Pfade rufen dieselbe URL ab: ${[...new Set(seen)].join(' | ')}`);
});

test('Root Cause: Live-Dry-Run ohne eingespeiste Funktion nutzt den sicheren Transport (früher network, 0 Byte)', async () => {
  const seen = [];
  setGovernor(createGovernor({ config: { robots: 'off', minIntervalMs: 0 }, rawFetch: (u, o) => { seen.push(u); return safeFetch(u, { ...o, resolve: PUBDNS, fetchImpl: async () => ok() }); } }));
  try {
    const src = { id: 'wp', type: 'json', url: WP, enabled: true, rules: { map: { external_id: 'id', title: 'title.rendered', published_at: 'date', canonical_url: 'link' } } };
    const d = await runDryRun({ key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [src] } }, { mode: 'live', allowLive: true });
    assert.equal(d.sources[0].code, 'ok'); assert.equal(d.sources[0].kept, 2); assert.equal(d.usage.externalRequests, 1); assert.ok(d.usage.bytes > 0, 'Bytes gezählt');
    assert.ok(seen.includes(WP));
  } finally { setGovernor(null); }
});

test('Transportfehler ist Laufzeitbefund (cause transport), abhängige Prüfungen nie PASS; fehlende/leere Daten bleiben unknown', async () => {
  const f = async () => { throw err('ENOTFOUND'); };
  const src = { id: 'wp', type: 'json', url: WP, enabled: true, rules: { map: { external_id: 'id', title: 'title.rendered' } } };
  const cat = { key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [src] } };
  const d = await runDryRun(cat, { mode: 'live', allowLive: true, fetchImpl: f, resolve: PUBDNS });
  assert.equal(d.sources[0].code, 'network'); assert.equal(d.sources[0].transport.code, 'dns_failure'); assert.equal(d.sources[0].transport.retryable, true);
  const q = evaluate(d, cat.definition, undefined, { now: Date.parse('2026-12-31') });
  const chk = (id) => q.sources[0].checks.find((c) => c.id === id);
  assert.equal(chk('reachable').verdict, 'fail'); assert.equal(chk('reachable').cause, 'transport');
  for (const id of ['records', 'freshness_days', 'date_coverage', 'url_coverage', 'duplicate_rate', 'mapping_complete']) assert.notEqual(chk(id).verdict, 'pass', id);
  const empty = async () => new Response('', { status: 200, headers: { 'content-type': 'application/json' } });
  const r = await runSource(src, { fetchOpts: { fetchImpl: empty, resolve: PUBDNS }, retries: 0 }); assert.equal(r.code, 'empty_response'); assert.equal(r.transport.code, 'empty_response');
});

test('Retries: transiente Fehler mit Backoff und Grenze, Sicherheitsfehler nie', async () => {
  const http = { allowedHosts: ['example.org'], allowedContentTypes: ['application/json'], timeoutSeconds: 5 };
  let n = 0; const flaky = async () => { if (++n < 3) throw err('ECONNRESET'); return ok(); }; const waits = [];
  const a = await fetchPolicy(WP, http, { fetchImpl: flaky, resolve: PUBDNS, retries: 2, sleep: async (ms) => { waits.push(ms); } });
  assert.equal(a.code, 'ok'); assert.equal(a.attempts, 3); assert.equal(waits.length, 2);
  n = 0; const dead = async () => { n++; throw err('ENOTFOUND'); };
  const b = await fetchPolicy(WP, http, { fetchImpl: dead, resolve: PUBDNS, retries: 2, sleep: async () => {} }); assert.equal(n, 3); assert.equal(b.transport.attempts, 3);
  n = 0; const sec = await fetchPolicy(WP, http, { fetchImpl: async () => { n++; return ok(); }, resolve: async () => [{ address: '127.0.0.1' }], retries: 2, sleep: async () => {} });
  assert.equal(sec.code, 'blocked'); assert.equal(sec.transport.code, 'ssrf_blocked'); assert.equal(n, 0, 'keine Wiederholung und kein Abruf bei SSRF');
  const tls = await fetchPolicy(WP, http, { fetchImpl: async () => { n++; throw err('CERT_HAS_EXPIRED'); }, resolve: PUBDNS, retries: 2, sleep: async () => {} }); assert.equal(n, 1); assert.equal(tls.transport.code, 'tls_failure');
});

test('Request-Budget des Dry-Runs wird auch im Live-Transport eingehalten', async () => {
  setGovernor(createGovernor({ config: { robots: 'off', minIntervalMs: 0 }, rawFetch: (u, o) => safeFetch(u, { ...o, resolve: PUBDNS, fetchImpl: async () => { throw err('ECONNRESET'); } }) }));
  try {
    const src = { id: 'wp', type: 'json', url: WP, enabled: true, rules: { map: { external_id: 'id', title: 'title.rendered' } } };
    const d = await runDryRun({ key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [src] } }, { mode: 'live', allowLive: true, limits: { maxRequests: 2 } });
    assert.ok(d.usage.externalRequests <= 2, `Budget: ${d.usage.externalRequests}`);
  } finally { setGovernor(null); }
});

test('Quellenspezifische Freshness: historical ohne Grenze, events/reglements großzügiger, explizite Tage', async () => {
  const mk = (fr) => ({ key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [{ id: 's', type: 'json', url: 'https://example.org/x', enabled: true, ...(fr ? { freshness: fr } : {}), rules: { items: 'i', map: { external_id: 'id', title: 't', published_at: 'd', canonical_url: 'u' } } }] } });
  const fx = { 'https://example.org/x': { headers: { 'content-type': 'application/json' }, body: JSON.stringify({ i: [{ id: 'A', t: 'T', d: '2026-03-01', u: 'https://example.org/a' }] }) } };
  const verdict = async (fr) => { const c = mk(fr); const d = await runDryRun(c, { fixtures: fx }); return evaluate(d, c.definition, undefined, { now: Date.parse('2026-12-31') }).sources[0].checks.find((x) => x.id === 'freshness_days'); };
  assert.equal((await verdict(null)).verdict, 'fail'); assert.equal((await verdict({ kind: 'historical' })).verdict, 'not_applicable');
  assert.equal((await verdict({ kind: 'events' })).verdict, 'pass'); assert.equal((await verdict({ kind: 'news', maxAgeDays: 400 })).verdict, 'pass'); assert.equal((await verdict({ kind: 'news', maxAgeDays: 100 })).verdict, 'fail');
});

test('Zwei Ausführungen derselben Entwurfsversion: getrennte executionIds und Idempotenzschlüssel (keine veralteten Berichte)', async () => {
  const { runEngineeringJob } = await import('../src/catalog/engineering-job.mjs');
  const keys = [];
  const api = async (url, b) => { if (b.op === 'claim') return { status: 200, body: { status: 'claimed', token: '0123456789abcdef', budget: { maxIterations: 1, maxRequests: 10, maxSeconds: 60 }, used: {}, goal: 'T', input: { catalogId: 'tst-x', urls: ['https://example.org/f'], mode: 'fixture', fixtures: { 'https://example.org/f': { headers: { 'content-type': 'application/rss+xml' }, body: '<rss version="2.0"><channel><title>T</title><item><title>A</title><link>https://example.org/a</link><guid>a</guid></item></channel></rss>' } } } } }; if (b.op === 'draft') return { status: 200, body: { version: 1, configHash: 'a'.repeat(64) } }; if (b.op === 'report') keys.push({ k: b.idempotencyKey, e: b.metrics.executionId }); return { status: 200, body: { stored: true, applied: true, state: 'done', stop: null } }; };
  const RUN = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
  await runEngineeringJob({ api, runId: RUN, version: '0.2.7', heartbeatMs: 0 }); await runEngineeringJob({ api, runId: RUN, version: '0.2.7', heartbeatMs: 0 });
  const dry = keys.filter((x) => x.e); assert.ok(dry.length >= 2);
  assert.equal(new Set(keys.map((x) => x.k)).size, keys.length, 'alle Schlüssel verschieden'); assert.ok(new Set(keys.map((x) => x.e)).size >= 2);
});
