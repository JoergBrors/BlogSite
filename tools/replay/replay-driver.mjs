// Production-Replay-Treiber (Modus A): lässt den echten Catalog-Worker und die echte Enrichment-Engine mit aufgezeichneten HTTP-Antworten laufen
// und speichert über die Server-Brücke (echter AgentPush-Code) in die isolierte Datenbank test_replay. Kein Internetzugriff: jede URL ohne Fixture wird als „replay_miss“ erfasst.
// Aufruf: node tools/replay/replay-driver.mjs keycloak [--out DIR]
import { readFileSync, writeFileSync, mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { CatalogWorker } from '../../agent/src/catalog/worker.mjs';
import { extractKeys } from '../../agent/src/catalog/lookup.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = process.argv.includes('--out') ? process.argv[process.argv.indexOf('--out') + 1] : join(ROOT, 'artifacts/blogsite-production-replay');
const FIX = join(OUT, 'fixtures');
const SCENARIOS = {
  keycloak: { catalog: 'blogsite.security-radar', sources: ['github-keycloak-reviewed', 'redhat-keycloak-discovery', 'nvd-keycloak-discovery', 'keycloak-releases', 'nvd-detail', 'epss-lookup', 'cveorg-record', 'redhat-cve'] },
  community: { catalog: 'blogsite.security-community', expect: 'community', sources: ['bleepingcomputer', 'hackernews-thn', 'krebs', 'heise-security', 'securityweek', 'therecord', 'rapid7', 'tenable', 'qualys', 'crowdstrike', 'mandiant', 'unit42', 'talos', 'huntress', 'wiz', 'nvd-detail', 'epss-lookup'], companions: [{ catalog: 'blogsite.security-radar', sources: ['nvd-detail', 'epss-lookup', 'cveorg-record'] }] },
  commvault: { catalog: 'blogsite.commvault-technical-v2', expect: 'commvault', sources: ['cv-community', 'cv-terraform', 'cv-nvd', 'cv-kev', 'cv-ms-learn', 'cv-python-pypi', 'cv-vendor-blog', 'cv-circl-cve'], companions: [{ catalog: 'blogsite.security-radar', sources: ['nvd-detail', 'epss-lookup', 'cveorg-record'] }] },
  apple: { catalog: 'blogsite.apple-macos-v2', expect: 'apple', sources: ['apple-dev-news', 'apple-dev-releases', 'apple-newsroom', 'sofa-macos', 'derflounder', 'eclectic-light', 'mr-macintosh', 'macrumors'], companions: [{ catalog: 'blogsite.security-radar', sources: ['nvd-detail', 'epss-lookup', 'cveorg-record'] }] },
  multi: { catalog: 'blogsite.security-radar', expect: 'multi', sources: ['nvd-critical-backfill-202612', 'nvd-critical-modified-backfill-202612', 'cisa-kev', 'redhat-critical-discovery', 'github-critical-reviewed', 'nvd-detail', 'epss-lookup', 'cveorg-record', 'redhat-cve'] },
  // Wettbewerb um das Lookup-Budget: zusätzlich KEV und EPSS-Top (viele neuere Kennungen vor den Keycloak-CVEs)
  'keycloak-contention': { catalog: 'blogsite.security-radar', sources: ['github-keycloak-reviewed', 'redhat-keycloak-discovery', 'nvd-keycloak-discovery', 'keycloak-releases', 'cisa-kev', 'epss-top', 'nvd-detail', 'epss-lookup', 'cveorg-record', 'redhat-cve'] },
};
const name = process.argv[2];
if (!SCENARIOS[name]) { console.error('Szenario unbekannt:', Object.keys(SCENARIOS).join(', ')); process.exit(2); }

// ---- Brücke zum echten Server-Code ----
const php = spawn(process.env.PHP_BIN ?? 'php', [...(process.env.PHP_INI ? ['-c', process.env.PHP_INI] : []), join(ROOT, 'tools/replay/server-bridge.php')], { stdio: ['pipe', 'pipe', 'inherit'], env: process.env });
const rl = createInterface({ input: php.stdout }); const waiting = [];
rl.on('line', (l) => waiting.shift()?.(JSON.parse(l)));
const bridge = (body) => new Promise((res) => { waiting.push(res); php.stdin.write(JSON.stringify(body) + '\n'); });
let only = []; // Szenario: nur dieser Catalog wird vom Worker gesehen
const api = async (_path, body) => { const r = await bridge(body); if (body.op === 'list' && only && Array.isArray(r.body?.catalogs)) r.body.catalogs = r.body.catalogs.filter((c) => only.includes(c.key)); return r; };

// ---- Replay-fetch: nur aufgezeichnete Antworten ----
const manifest = JSON.parse(readFileSync(join(FIX, 'fixture-manifest.json'), 'utf8')).fixtures;
const byUrl = new Map(manifest.filter((m) => m.status === 200).map((m) => [m.url, m]));
const requests = []; const misses = [];
const fetchImpl = async (url) => {
  const m = byUrl.get(String(url));
  if (!m) { misses.push(String(url)); requests.push({ url: String(url), status: 404, replay: 'miss' }); return new Response('{"replay":"miss"}', { status: 404, headers: { 'content-type': 'application/json' } }); }
  requests.push({ url: String(url), status: 200, fixture: m.id, sha256: m.sha256 });
  return new Response(readFileSync(join(FIX, m.file)), { status: 200, headers: { 'content-type': m.contentType || 'application/json' } });
};
const publicIp = () => [{ address: '93.184.216.34' }]; // Namensauflösung ersetzt; die SSRF-/Allowlist-Prüfung des Agents läuft unverändert

// ---- Test-Override: nur Quellen mit Fixture aktiv (ausgewiesen, Regeln unverändert) ----
const snap = JSON.parse(readFileSync(join(ROOT, 'tests/BlogSite_Produktiv_Catalog_Snapshot_2026-12-30.json'), 'utf8'));
const sc = SCENARIOS[name]; only = [sc.catalog, ...(sc.companions ?? []).map((c) => c.catalog)];
const def = structuredClone(snap.catalogs.find((c) => c.key === sc.catalog).definition);
const overrides = [];
for (const s of def.sources) if (s.enabled && !sc.sources.includes(s.id)) { s.enabled = false; overrides.push(s.id); }
await bridge({ op: '__reset', catalog: sc.catalog });
const sv = await bridge({ op: '__save', definition: def });
if (sv.status !== 200) { console.error('Definition abgelehnt', sv); process.exit(1); }
// Begleit-Catalogs (Regeln verweisen auf Lookup-Quellen anderer Catalogs): nur die genannten Quellen aktiv, Rest unverändert, aber deaktiviert
for (const cp of sc.companions ?? []) {
  const d2 = structuredClone(snap.catalogs.find((c) => c.key === cp.catalog).definition);
  for (const s of d2.sources) if (s.enabled && !cp.sources.includes(s.id)) { s.enabled = false; overrides.push(cp.catalog + '/' + s.id); }
  await bridge({ op: '__reset', catalog: cp.catalog });
  const r2 = await bridge({ op: '__save', definition: d2 }); if (r2.status !== 200) { console.error('Begleit-Definition abgelehnt', r2); process.exit(1); }
}

// ---- Worker mit virtueller Uhr ----
let clock = Date.now(); const now = () => clock; const sleep = async (ms) => { clock += ms; };
const dir = mkdtempSync(join(tmpdir(), 'replay-agent-'));
const dbg = process.env.REPLAY_DEBUG ? (m) => console.error('LOG', m) : () => {};
const w = new CatalogWorker({ api, dir, now, sleep, log: dbg, fetchOpts: { fetchImpl, resolve: publicIp }, listEveryMs: 1, sourceEveryMs: 1 });
const log = [];
for (let i = 0; i < Number(process.env.REPLAY_TICKS || 12); i++) {
  w.requestFetch('*'); const r = await w.tick(); clock += 130_000;
  const st = w.store.queueStats(sc.catalog); log.push({ tick: i + 1, ran: r.ran, uploaded: r.uploaded, queue: st, outbox: w.store.outboxCount(sc.catalog) });
  if (i > 1 && r.ran === 0 && !(st.pending || st.retry_pending || st.running) && !w.store.outboxCount(sc.catalog)) break;
}
const expected = JSON.parse(readFileSync(join(FIX, 'expected-values.json'), 'utf8'))[sc.expect ?? 'keycloak'];
const base = []; for (const o of def.sources) if (o.enabled && !o.lookup) base.push(...(w.cache.get(`${sc.catalog}/${o.id}`)?.records ?? []));
const keys = extractKeys(base, 'cve'); const lookupSeen = new Set(requests.filter((r) => r.fixture && /^(nvd-detail|epss-lookup|cveorg-record|redhat-cve)\./.test(r.fixture)).map((r) => r.fixture.split('.').slice(1, -0 || undefined).join('.')));
const keyRank = Object.fromEntries(Object.keys(expected).map((c) => [c, { rankInLookupKeys: keys.indexOf(c) + 1 || null, of: keys.length, lookedUp: [...lookupSeen].some((x) => x.includes(c)) }]));
const result = { allMisses: [...new Set(misses)], keycloakKeyRank: keyRank, scenario: name, mode: 'A-replay', catalog: sc.catalog, testOverrides: { disabledSourcesWithoutFixture: overrides, note: 'Nur enabled=false; Regeln, Mappings, Filter, Limits unverändert.' }, ticks: log, requests: { total: requests.length, fixtureHits: requests.filter((r) => r.fixture).length, misses: misses.length, missSample: misses.slice(0, 8) } };
mkdirSync(OUT, { recursive: true }); writeFileSync(join(OUT, `replay-${name}.json`), JSON.stringify(result, null, 1));
console.log(JSON.stringify({ ticks: log.length, last: log.at(-1), requests: result.requests }, null, 1));
php.stdin.end(); rmSync(dir, { recursive: true, force: true });
