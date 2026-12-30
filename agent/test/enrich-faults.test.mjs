// Fehlerszenarien der Anreicherung (Production-Replay Modus C): deterministisch, ohne Netz. Jede Störung wird in der echten Engine ausgelöst
// (Richtlinie, Abruf, Extraktion) und der Zustandsübergang der Warteschlange geprüft: kein Absturz, keine Teildaten, richtige Wiederholungsart.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runEnrichment } from '../src/catalog/enrich/engine.mjs';
import { nextRow, isTransient, backoffMs, isDue, DAY } from '../src/catalog/enrich/queue.mjs';

const pub = () => [{ address: '93.184.216.34' }];
const URN = 'urn:fault:1'; const URL1 = 'https://www.heise.de/news/a-1.html';
const resp = (body, { status = 200, type = 'text/html; charset=utf-8', headers = {} } = {}) => ({ status, headers: new Headers({ 'content-type': type, ...headers }), arrayBuffer: async () => new TextEncoder().encode(body).buffer });
const RULE = { id: 'art', name: 'Artikel', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' },
  http: { method: 'GET', allowedHosts: ['www.heise.de'], allowedContentTypes: ['text/html'], maxBytes: 20_000, timeoutSeconds: 5, maxRedirects: 2 }, limits: { maxPerRun: 5, cacheDays: 7, minIntervalMs: 0 },
  extract: { title: true, description: true, articleBody: true, author: true, publishedAt: true, updatedAt: true, references: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };
const cat = (rules) => ({ key: 'blogsite.fault', visibility: 'public', definition: { id: 'blogsite.fault', enrichment: { enabled: true, execution: { mode: 'deterministic', maxRequestsPerRun: 60, maxDepth: 2, maxConcurrency: 2, maxRunSeconds: 120 }, cache: { enabled: false, scope: 'public-global', negativeCacheHours: 6 }, rules } } });
const rec = () => ({ external_id: URN, title: 'T', summary: '', canonical_url: URL1 });
const run = (fetchImpl) => runEnrichment(cat([RULE]), [rec()], { fetchImpl, resolve: pub, sleep: async () => {} });
const GOOD = '<html><head><title>Gut</title></head><body><main><p>CVE-2026-1111</p></main></body></html>';

const MATRIX = [
  // [Name, Antwort/Fehler, erwarteter Code, vorübergehend?]
  ['HTTP 401', () => resp('x', { status: 401 }), 'http_401', true],
  ['HTTP 403 (Bot-Schutz)', () => resp('x', { status: 403 }), 'http_403', true],
  ['HTTP 404', () => resp('x', { status: 404 }), 'http_404', false],
  ['HTTP 410', () => resp('x', { status: 410 }), 'http_410', false],
  ['HTTP 429', () => resp('x', { status: 429, headers: { 'retry-after': '120' } }), 'rate_limited', true],
  ['HTTP 500', () => resp('x', { status: 500 }), 'http_500', true],
  ['HTTP 502', () => resp('x', { status: 502 }), 'http_502', true],
  ['HTTP 503', () => resp('x', { status: 503 }), 'http_503', true],
  ['Netzwerkfehler', () => { throw new Error('ECONNRESET'); }, 'network', true],
  ['Zeitüberschreitung (AbortError)', () => { throw Object.assign(new Error('The operation was aborted'), { name: 'AbortError' }); }, 'network', true],
  ['falscher Inhaltstyp (PDF)', () => resp('%PDF-1.7', { type: 'application/pdf' }), 'type_not_allowed', false],
  ['Antwort über Größenlimit', () => resp('x'.repeat(30_000)), 'too_large', false],
  ['HTTP 200 mit leerer JavaScript-Hülle', () => resp('<html><head><title>App</title><script src="/a.js"></script></head><body><div id="root"></div></body></html>'), 'js_required', false],
  ['HTTP 200 mit Anmeldeseite', () => resp('<html><head><title>Sign in</title></head><body><form><input type="password" name="p"></form></body></html>'), 'login_required', false],
  ['HTTP 200 mit Challenge-Seite', () => resp('<html><head><title>Just a moment...</title></head><body>Checking your browser before accessing</body></html>'), 'challenge', false],
  ['HTTP 200 mit Einwilligungsseite', () => resp('<html><head><title>Before you continue</title></head><body><p>We use cookies. Accept all cookies and consent.</p></body></html>'), 'consent_wall', false],
  ['Weiterleitung auf fremden Host', () => resp('', { status: 302, headers: { location: 'https://evil.example/x' } }), 'blocked', false],
  ['Weiterleitung auf private Adresse', () => resp('', { status: 302, headers: { location: 'https://127.0.0.1/x' } }), 'blocked', false],
];
for (const [name, handler, code, transient] of MATRIX) {
  test(`Fehlerfall ${name}: Code ${code}, keine Teildaten, ${transient ? 'Wiederholung mit Wartezeit' : 'dauerhaft negativ'}`, async () => {
    const r = await run(async () => handler());
    const res = r.results.find((x) => x.ruleId === 'art');
    assert.equal(res.status, 'failed'); assert.equal(res.code, code);
    assert.equal(r.enriched[URN]?.enrichment?.article, undefined, 'keine Teildaten aus einer fehlgeschlagenen Abfrage');
    assert.equal(isTransient(res.code), transient);
    const row = nextRow(undefined, res, 'h1', 1_000_000);
    assert.equal(row.state, transient ? 'retry_pending' : 'failed');
    assert.ok(row.nextMs > 1_000_000, 'nie sofort erneut');
    assert.equal(isDue(row, RULE, 'h1', 1_000_000), false, 'nicht im selben Lauf wieder fällig');
    assert.equal(isDue(row, RULE, 'h1', row.nextMs), true, 'nach der Wartezeit wieder fällig');
  });
}

test('Defekte Nutzlast: leerer Rumpf, Binärmüll und abgeschnittenes HTML stürzen nicht ab; ohne Titel/Text kein „ok“ mit Leerdaten', async () => {
  for (const body of ['', '\u0000\u0001\u0002\uFFFD'.repeat(50), '<html><head><title>Abgeschn', '<<<>>>&&&;;;']) {
    const r = await run(async () => resp(body));
    const res = r.results.find((x) => x.ruleId === 'art');
    assert.ok(['ok', 'failed'].includes(res.status), `Status ${res.status} für ${JSON.stringify(body).slice(0, 20)}`);
    if (res.status === 'ok') assert.ok(r.enriched[URN].enrichment.article, 'ok nur mit Daten');
  }
});

test('Wechselhafter Quelle: 503, dann 429, dann Erfolg – Zähler wachsen, Wartezeit steigt, ok setzt zurück; letzter Erfolg bleibt bei späterem Fehler erhalten', async () => {
  const seq = [() => resp('x', { status: 503 }), () => resp('x', { status: 429 }), () => resp(GOOD), () => resp('x', { status: 500 })];
  let row; let t = 10 * DAY; const waits = [];
  for (const h of seq) {
    const r = await run(async () => h()); const res = r.results.find((x) => x.ruleId === 'art');
    row = nextRow(row, res, 'h1', t); waits.push(row.nextMs - t); t = row.nextMs;
  }
  assert.deepEqual(waits.slice(0, 2), [backoffMs(1), backoffMs(2)]); assert.ok(waits[1] > waits[0], 'Wartezeit steigt');
  assert.ok(row.lastOkMs > 0, 'der frühere Erfolg bleibt als letzter Erfolg vermerkt, auch nach dem späteren Fehler');
  assert.equal(row.state, 'retry_pending'); assert.equal(row.attempts, 1, 'Zähler nach Erfolg neu begonnen');
});

test('Mehrere Datensätze: ein Fehler stoppt die übrigen nicht; Erfolge und Fehler werden getrennt gemeldet', async () => {
  const recs = [1, 2, 3].map((i) => ({ external_id: `urn:fault:${i}`, title: 'T' + i, summary: '', canonical_url: `https://www.heise.de/news/b-${i}.html` }));
  const f = async (u) => (u.endsWith('b-2.html') ? resp('x', { status: 500 }) : resp(GOOD));
  const r = await runEnrichment(cat([RULE]), recs, { fetchImpl: f, resolve: pub, sleep: async () => {} });
  assert.deepEqual(r.results.map((x) => x.status).sort(), ['failed', 'ok', 'ok']);
  assert.ok(r.enriched['urn:fault:1'] && r.enriched['urn:fault:3'] && !r.enriched['urn:fault:2']?.enrichment?.article);
});

test('Grenzen: Anfragebudget und Laufzeit erschöpft → aufgeschoben (deferred), nie verloren', async () => {
  const recs = Array.from({ length: 6 }, (_v, i) => ({ external_id: `urn:fault:b${i}`, title: 'T', summary: '', canonical_url: `https://www.heise.de/news/c-${i}.html` }));
  const c = cat([RULE]); c.definition.enrichment.execution.maxRequestsPerRun = 2;
  const r = await runEnrichment(c, recs, { fetchImpl: async () => resp(GOOD), resolve: pub, sleep: async () => {} });
  const by = (s) => r.results.filter((x) => x.status === s).length;
  assert.equal(by('ok'), 2); assert.equal(by('deferred'), 4);
  assert.equal(nextRow(undefined, r.results.find((x) => x.status === 'deferred'), 'h', 5).state, 'deferred');
});
