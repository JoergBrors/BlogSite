import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { Db } from '../src/db.mjs';
import { AgentRepo } from '../src/repo.mjs';
import { Central, defaultSecretPresent, defaultSecretValue } from '../src/central.mjs';

const T0 = Date.parse('2026-12-20T10:00:00Z');
const def = (o = {}) => ({ name: 'W', task: 't', instructions: 'i', provider: 'mock', review: true, schedule: { kind: 'interval', minutes: 30 }, ...o });
const wl = (key, o = {}, extra = {}) => ({ key, kind: 'research', name: key, enabled: true, version: 1, epoch: 1, definition: def(o), ...extra });
const pack = (version, workloads, o = {}) => { const text = JSON.stringify({ schema: 1, connection: 7, workloads, providers: [], users: [], ...o }); return { version, checksum: createHash('sha256').update(text).digest('hex'), package: text }; };
function env(opts = {}) {
  const db = new Db(':memory:'), repo = new AgentRepo(db, () => T0);
  const central = new Central({ db, repo, registry: () => opts.registry ?? new Map(), connectionId: () => 7, adapters: ['mock'], secretPresent: (r) => r === 'have', now: () => T0 });
  return { db, repo, central };
}

test('Paket wird atomar angewendet; mehrere Workloads, Quelle zentral, lokal schreibgeschützt', () => {
  const { repo, central, db } = env();
  assert.deepEqual(central.handle(pack(1, [wl('wl-a'), wl('wl-b', { schedule: { kind: 'daily', time: '06:30' } })])), { ok: true, state: 'synced' });
  assert.deepEqual(repo.list().map((a) => a.id), ['wl-a', 'wl-b']);
  assert.equal(repo.origin('wl-a'), 'central');
  assert.throws(() => repo.save('wl-a', def()), /Zentral verwaltet/);
  assert.throws(() => repo.remove('wl-a'), /Zentral verwaltet/);
  assert.equal(central.state().appliedVersion, 1);
  // gleiche Version/Prüfsumme: kein Effekt; Inhaltsänderung: neue lokale Konfigurationsversion
  central.handle(pack(1, [wl('wl-a'), wl('wl-b', { schedule: { kind: 'daily', time: '06:30' } })]));
  assert.equal(repo.get('wl-a').version, 1);
  central.handle(pack(2, [wl('wl-a', { task: 'neu' }, { version: 2 }), wl('wl-b', { schedule: { kind: 'daily', time: '06:30' } })]));
  assert.equal(repo.get('wl-a').version, 2); assert.equal(repo.get('wl-b').version, 1);
  assert.equal(db.get('SELECT COUNT(*) AS n FROM agent_versions').n, 3);
});

test('Prüfsumme, Downgrade, falsche Verbindung und ungültige Definition werden abgewiesen; letzte gültige Version bleibt', () => {
  const { repo, central } = env();
  central.handle(pack(3, [wl('wl-a')]));
  const tampered = pack(4, [wl('wl-a', { task: 'x' })]); tampered.package = tampered.package.replace('"x"', '"y"');
  assert.equal(central.handle(tampered).error, 'checksum');
  assert.equal(central.handle(pack(2, [wl('wl-a')])).error, 'downgrade');
  assert.equal(central.handle(pack(3, [wl('wl-a', { task: 'anders' })])).error, 'downgrade', 'gleiche Version, anderer Inhalt');
  assert.equal(central.handle(pack(5, [wl('wl-a')], { connection: 8 })).error, 'wrong_connection');
  const bad = central.handle(pack(6, [wl('wl-a', { task: 'ok' }), wl('wl-b', { review: false })]));
  assert.equal(bad.error, 'invalid');
  assert.equal(repo.get('wl-a').def.task, 't', 'Rollback: kein Workload teilweise angewendet');
  assert.equal(repo.get('wl-b'), null);
  assert.equal(central.state().appliedVersion, 3); assert.equal(central.state().state, 'error');
  assert.equal(central.handle(pack(7, [wl('wl-a', { publish: true })])).error, 'invalid');
});

test('Transaktionsfehler mitten im Anwenden rollt alles zurück', () => {
  const { repo, central } = env();
  central.handle(pack(1, [wl('wl-a')]));
  const orig = repo.saveCentral.bind(repo); let n = 0;
  repo.saveCentral = (...a) => { if (++n === 2) throw new Error('boom'); return orig(...a); };
  const r = central.handle(pack(2, [wl('wl-a', { task: 'neu' }), wl('wl-b')]));
  assert.equal(r.ok, false); assert.equal(repo.get('wl-a').def.task, 't'); assert.equal(repo.get('wl-b'), null); assert.equal(central.state().appliedVersion, 1);
});

test('Lokale Definition mit gleicher Kennung wird nicht überschrieben', () => {
  const { repo, central } = env(); repo.save('wl-a', def({ task: 'lokal' }));
  assert.equal(central.handle(pack(1, [wl('wl-a')])).error, 'local_conflict');
  assert.equal(repo.origin('wl-a'), 'local');
});

test('Kritische Werte (Provider-Endpunkt, Quellenhost, nicht freigegebenes Tool) warten auf lokale Freigabe', () => {
  const reg = new Map([['srv/ok', { status: 'approved' }]]);
  const { repo, central } = env({ registry: reg });
  const p = pack(1, [wl('wl-a', { sources: ['https://News.Example.org/feed'], tools: ['srv/ok', 'srv/neu'] })], { providers: [{ name: 'p1', provider: 'openai', endpoints: ['https://api.example.com/v1'], secret_ref: 'have' }] });
  const r = central.handle(p);
  assert.equal(r.state, 'pending_approval'); assert.equal(repo.get('wl-a'), null); assert.equal(central.state().appliedVersion, 0);
  assert.deepEqual(central.state().gaps.map((g) => `${g.kind}:${g.value}`).sort(), ['endpoint:api.example.com', 'source:news.example.org', 'tool:srv/neu']);
  central.approve('endpoint', 'api.example.com'); central.approve('source', 'news.example.org');
  assert.equal(central.state().state, 'pending_approval', 'Tool noch offen');
  reg.set('srv/neu', { status: 'approved' }); // lokale MCP-Freigabe
  assert.equal(central.retryPending().ok, true);
  assert.equal(repo.get('wl-a').def.sources[0], 'https://News.Example.org/feed'); assert.equal(central.state().appliedVersion, 1);
  assert.deepEqual(central.capabilities().secrets, { have: true });
});

test('Entfernter Workload wird erst nach Lauf und Ergebnisübertragung freigegeben und als released gemeldet', () => {
  const { db, repo, central } = env();
  central.handle(pack(1, [wl('wl-a', {}, { epoch: 4 }), wl('wl-b')]));
  db.run("INSERT INTO runs (agent_key, run_key, config_version, trigger, state, max_attempts, available_ms, created_ms) VALUES ('wl-a','k',1,'manual','running',3,0,0)");
  central.handle(pack(2, [wl('wl-b')]));
  assert.equal(repo.get('wl-a').paused, true, 'gestoppt, aber Lauf darf enden'); assert.deepEqual(central.released(), []);
  db.run("UPDATE runs SET state = 'succeeded'"); db.run("INSERT INTO outbox (dedupe, kind, agent_key, payload, bytes, state, next_ms, created_ms) VALUES ('d','result','wl-a','{}',2,'pending',0,0)");
  central.sweep(); assert.deepEqual(central.released(), [], 'Ergebnis noch nicht übertragen');
  db.run("UPDATE outbox SET state = 'delivered'"); const part = central.syncPart();
  assert.deepEqual(part.released, [{ key: 'wl-a', epoch: 4 }]); assert.equal(repo.get('wl-a'), null); assert.equal(part.config.applied_version, 2);
  central.ackReleased(part.released); assert.deepEqual(central.released(), []);
});

test('Deaktivierung zentral pausiert; Neustart (neue Instanz) erhält den Zustand', () => {
  const { db, repo, central } = env();
  central.handle(pack(1, [wl('wl-a')]));
  central.handle(pack(2, [wl('wl-a', {}, { enabled: false, version: 2 })]));
  assert.equal(repo.get('wl-a').paused, true);
  const again = new Central({ db, repo, connectionId: () => 7, now: () => T0 });
  assert.equal(again.state().appliedVersion, 2); assert.equal(again.syncPart().config.state, 'synced');
});

test('Sync: desired wird angewendet, Stand und released im nächsten Sync gemeldet, Server ohne desired ändert nichts', async () => {
  const { PushClient } = await import('../src/push.mjs');
  const { db, repo, central } = env(); const bodies = []; let desired = pack(1, [wl('wl-a')]);
  const sched = { reason: null, snapshot: () => [], setGrant() {} }, outbox = { stats: () => ({ pending: 0, failed: 0, bytes: 0 }) };
  const push = new PushClient({ api: async (p, b) => { bodies.push(b); return { status: 200, body: { api: 2, grant: { valid_until: new Date(T0 + 1e9).toISOString() }, commands: [], ...(desired ? { desired } : {}) } }; }, db, repo, sched, outbox, version: '1', now: () => T0, central });
  await push.sync();
  assert.equal(bodies[0].config.applied_version, 0); assert.equal(repo.get('wl-a').version, 1); assert.equal(push.forceSync, true);
  desired = pack(2, []); await push.sync(); // entfernt → released
  await push.sync(); const last = bodies.at(-1);
  assert.equal(last.config.applied_version, 2); assert.deepEqual(last.released, [{ key: 'wl-a', epoch: 1 }]);
  desired = null; await push.sync(); assert.deepEqual(central.released(), []); assert.equal(central.state().appliedVersion, 2);
});

test('Übernahme: unveränderte lokale Definition wird zentral verwaltet, geänderte nicht', () => {
  const { repo, central } = env(); repo.save('wl-a', def()); repo.save('wl-b', def());
  repo.save('wl-b', def({ task: 'lokal geändert' }));
  assert.equal(central.handle(pack(1, [wl('wl-a')])).ok, true); assert.equal(repo.origin('wl-a'), 'central');
  assert.equal(central.handle(pack(2, [wl('wl-a'), wl('wl-b')])).error, 'local_conflict'); assert.equal(repo.origin('wl-b'), 'local');
});

test('publish_definition: sendet nur die Definition ohne veraltete Felder, nie Ergebnisse', async () => {
  const { PushClient } = await import('../src/push.mjs');
  const { db, repo, central } = env(); repo.save('wl-a', def({ recipients: ['age1' + 'q'.repeat(58)] })); const calls = [];
  const sched = { reason: null, snapshot: () => [], setGrant() {}, runNow() { return { ok: true }; }, pump() {}, cancel() {} }, outbox = { stats: () => ({ pending: 0, failed: 0, bytes: 0 }) };
  const cmd = { id: 'a'.repeat(26), agent_key: 'wl-a', kind: 'publish_definition', expires_at: new Date(T0 + 3600e3).toISOString() };
  const push = new PushClient({ api: async (p, b) => { calls.push([p, b]); return { status: 200, body: { api: 2, grant: { valid_until: new Date(T0 + 1e9).toISOString() }, commands: p.endsWith('/sync') ? [cmd] : [] } }; }, db, repo, sched, outbox, version: '1', now: () => T0, central });
  await push.sync();
  const d = calls.find(([p]) => p.endsWith('/definition'));
  assert.ok(d); assert.equal(d[1].agent_key, 'wl-a'); assert.equal('intervalMinutes' in d[1].definition, false); assert.equal(d[1].definition.review, true);
  assert.equal(JSON.stringify(d[1]).includes('ciphertext'), false);
  calls.length = 0; await push.sync(); assert.equal(calls.some(([p]) => p.endsWith('/definition')), false, 'Befehl wirkt nur einmal');
});

test('Oberfläche kennzeichnet zentral verwaltete Agenten und bietet dort weder Bearbeiten noch Löschen', async () => {
  const { agentsSection } = await import('../src/agents-ui.mjs');
  const { repo, central } = env(); central.handle(pack(1, [wl('wl-a')])); repo.save('lokal-1', def());
  const esc = (x) => String(x), f = (a, l) => `<form action="${a}">${l}</form>`;
  const html = agentsSection(repo, null, { csrf: 'c' }, f, esc);
  const row = (k) => html.split('<tr>').find((t) => t.includes(`<code>${k}</code>`));
  assert.match(row('wl-a'), /zentral verwaltet/); assert.doesNotMatch(row('wl-a'), /Bearbeiten|\/agents\/delete/); assert.match(row('wl-a'), /\/agents\/run/);
  assert.doesNotMatch(row('lokal-1'), /zentral verwaltet/); assert.match(row('lokal-1'), /Bearbeiten/); assert.match(row('lokal-1'), /\/agents\/delete/);
});

test('Providerprofil: Schlüssel nur aus lokaler Quelle, Endpunkt nur nach Freigabe, Isolation zwischen Profilen', async () => {
  const { toRunnerDefinition } = await import('../src/localdef.mjs');
  const secrets = { a_key: 'KEY-A', b_key: 'KEY-B' };
  const db = new Db(':memory:'), repo = new AgentRepo(db, () => T0);
  const central = new Central({ db, repo, connectionId: () => 7, secretValue: (r) => secrets[r] ?? null, secretPresent: (r) => !!secrets[r], now: () => T0 });
  const providers = [{ name: 'pa', provider: 'openai', model: 'm-a', endpoints: ['https://a.example.com/v1/chat'], secret_ref: 'a_key', max_cost_eur: 0.5 }, { name: 'pb', provider: 'openai', model: null, endpoints: [], secret_ref: 'b_key', max_cost_eur: null }, { name: 'pc', provider: 'openai', endpoints: [], secret_ref: 'c_key' }];
  const w = (k, prof, o = {}) => wl(k, { provider: 'openai', provider_profile: prof, ...o });
  assert.equal(central.handle(pack(1, [w('wl-a', 'pa'), w('wl-b', 'pb'), w('wl-c', 'pc')], { providers })).state, 'pending_approval', 'Endpunkt wartet auf Freigabe');
  const defA = { provider: 'openai', provider_profile: 'pa' };
  central.approve('endpoint', 'a.example.com');
  assert.equal(central.state().state, 'synced');
  const ra = central.resolveProfile(defA), rb = central.resolveProfile({ provider: 'openai', provider_profile: 'pb' });
  assert.deepEqual(ra.credentials, { key: 'KEY-A', endpoint: 'https://a.example.com/v1/chat' }); assert.deepEqual(rb.credentials, { key: 'KEY-B' });
  assert.ok(!JSON.stringify(rb).includes('KEY-A'), 'Workload B sieht das Secret von A nie');
  assert.throws(() => central.resolveProfile({ provider: 'openai', provider_profile: 'pc' }), (e) => e.code === 'secret_missing');
  assert.throws(() => central.resolveProfile({ provider: 'openai', provider_profile: 'nix' }), (e) => e.code === 'profile_missing');
  assert.throws(() => central.resolveProfile({ provider: 'anthropic', provider_profile: 'pa' }), (e) => e.code === 'profile_missing', 'Anbieter muss zum Profil passen');
  central.revoke('endpoint', 'a.example.com');
  assert.throws(() => central.resolveProfile(defA), (e) => e.code === 'endpoint_untrusted', 'Entzug wirkt sofort');
  assert.deepEqual(central.resolveProfile({ provider: 'mock' }), {}, 'ohne Profil bleibt alles wie bisher');
  const rd = toRunnerDefinition({ ...wl('x').definition, provider: 'openai', maxCostEur: 2 }, { model: 'm-a', maxCostEur: 0.5 });
  assert.equal(rd.model, 'm-a'); assert.equal(rd.budget.max_cost_cents_per_run, 50, 'Profil-Limit begrenzt den Lauf');
  assert.equal(JSON.stringify(central.capabilities()).includes('KEY-'), false, 'Meldung enthält nie Secret-Werte');
  assert.deepEqual(central.capabilities().secrets, { a_key: true, b_key: true, c_key: false });
});

test('Zentrale MCP-Wünsche werden gespeichert und angezeigt, auch solange das Paket auf Freigabe wartet', () => {
  const { central } = env();
  const pkg = pack(1, [wl('wl-a', { tools: ['srv/lesen'] })], { mcp: [{ name: 'srv', url: 'https://mcp.example.org/x', tools: ['lesen'], centrally_allowed: ['lesen'] }] });
  assert.equal(central.handle(pkg).state, 'pending_approval');
  assert.equal(central.state().mcp[0].name, 'srv', 'Wunsch sichtbar für die lokale Entscheidung');
});

test('Neue öffentliche Empfängerschlüssel warten auf lokale Freigabe (ADR-UX-005)', () => {
  const { repo, central } = env();
  const key = 'age1' + 'q'.repeat(58);
  const r = central.handle(pack(1, [wl('wl-a', { recipients: [key] })]));
  assert.equal(r.state, 'pending_approval'); assert.equal(repo.get('wl-a'), null);
  assert.deepEqual(central.state().gaps.map((g) => `${g.kind}:${g.value}`), [`recipient:${key}`]);
  assert.equal(central.approve("recipient", key).ok, true);
  assert.deepEqual(repo.get('wl-a').def.recipients, [key]);
  // geänderter Schlüssel (Rotation) braucht erneut Freigabe, der alte Stand bleibt aktiv
  const key2 = 'age1' + 'p'.repeat(58);
  assert.equal(central.handle(pack(2, [wl('wl-a', { recipients: [key2] }, { version: 2 })])).state, 'pending_approval');
  assert.deepEqual(repo.get('wl-a').def.recipients, [key]);
});

test('Benutzerliste gilt auch, solange ein Paket auf lokale Freigabe wartet (Zugang und Entzug)', () => {
  const { central } = env();
  const u = [{ oid: 'au-1', role: 'operator', sv: 1, name: 'A' }];
  const r = central.handle(pack(1, [wl('wl-a', { recipients: ['age1ql3z7hjy54pw3hyww5ayyfg7zqgvc7w3j2elw8zmrj2kg5sfn9aqmcac8p'] })], { users: u }));
  assert.equal(r.state, 'pending_approval');
  assert.deepEqual(central.state().users, u, 'neuer Benutzer ist trotz wartender Freigabe bekannt');
  central.handle(pack(2, [wl('wl-a', { recipients: ['age1ql3z7hjy54pw3hyww5ayyfg7zqgvc7w3j2elw8zmrj2kg5sfn9aqmcac8p'] }, { version: 2 })], { users: [] }));
  assert.deepEqual(central.state().users, [], 'Entzug wirkt ebenfalls sofort');
});

test('Secret-Referenzen: GOOGLE_API_KEY wörtlich als Umgebungsvariable, Altschema bleibt, keine Mehrdeutigkeit', () => {
  const env = { GOOGLE_API_KEY: 'g-wert', BLOGSITE_SECRET_OPENAI_MAIN: 'o-wert', OTHER: 'x' };
  assert.equal(defaultSecretPresent('GOOGLE_API_KEY', env, () => false), true);
  assert.equal(defaultSecretValue('GOOGLE_API_KEY', env), 'g-wert');
  assert.equal(defaultSecretPresent('openai-main', env, () => false), true, 'Altschema');
  assert.equal(defaultSecretValue('openai-main', env), 'o-wert');
  assert.equal(defaultSecretPresent('google_api_key', env, () => false), false, 'Kleinschreibung ist nicht die Variable GOOGLE_API_KEY');
  assert.equal(defaultSecretPresent('OTHER_KEY', env, () => false), false);
  assert.equal(defaultSecretPresent('ANTHROPIC_API_KEY', {}, () => false), false, 'fehlt: nur boolesch gemeldet');
  assert.equal(defaultSecretValue('../etc/passwd', {}), null, 'kein Pfad aus der Referenz');
});

import { discoverModels } from '../src/provider-models.mjs';
test('Modell-Discovery: Namen, Auth-Fehler, fehlender Schlüssel; Schlüssel nur im Header', async () => {
  let seen;
  const f = async (url, o) => { seen = { url, o }; return { status: 200, json: async () => ({ models: [{ name: 'models/gemini-x', supportedGenerationMethods: ['generateContent'] }, { name: 'models/emb', supportedGenerationMethods: ['embed'] }] }) }; };
  const r = await discoverModels({ provider: 'google', secretRef: 'GOOGLE_API_KEY' }, { secretValue: () => 'k-123', fetchImpl: f });
  assert.deepEqual(r, { code: 'ok', data: { n: 1, m: ['gemini-x'] } });
  assert.ok(!seen.url.includes('k-123')); assert.equal(seen.o.headers['x-goog-api-key'], 'k-123');
  assert.equal((await discoverModels({ provider: 'openai', secretRef: 'X_KEY' }, { secretValue: () => null })).code, 'no_secret');
  assert.equal((await discoverModels({ provider: 'openai', secretRef: 'X_KEY' }, { secretValue: () => 'k', fetchImpl: async () => ({ status: 401 }) })).code, 'unauthorized');
  assert.equal((await discoverModels({ provider: 'azure-foundry' }, {})).code, 'manual');
});

import { discoverFeed, parseFeed, findFeedLinks } from '../src/feed-discovery.mjs';
import { validateDefinition } from '../src/definition.mjs';
test('Feed-Discovery: direkter Feed, Link im HTML, SSRF-Sperre, kein Feed', async () => {
  const rss = '<?xml version="1.0"?><rss><channel><title>Blog &amp; Co</title><item><title><![CDATA[Erster]]></title></item><item><title>Zweiter</title></item></channel></rss>';
  assert.deepEqual(parseFeed(rss), { title: 'Blog & Co', count: 2, preview: [{ title: 'Erster' }, { title: 'Zweiter' }] });
  assert.equal(parseFeed('<html></html>'), null);
  const html = '<html><head><link rel="alternate" type="application/rss+xml" title="Feed" href="/feed.xml"><link rel="alternate" type="application/atom+xml" href="http://x/y"></head></html>';
  assert.deepEqual(findFeedLinks(html, 'https://example.org/'), [{ url: 'https://example.org/feed.xml', title: 'Feed' }]);
  const resolve = async () => [{ address: '93.184.216.34' }];
  const mk = (map) => async (url) => { const t = map[url]; return { status: t ? 200 : 404, headers: new Headers(), arrayBuffer: async () => Buffer.from(t ?? '') }; };
  const ok = await discoverFeed('https://example.org/', { resolve, fetchImpl: mk({ 'https://example.org/': html, 'https://example.org/feed.xml': rss }) });
  assert.equal(ok.code, 'ok'); assert.equal(ok.data.count, 2); assert.equal(ok.data.feeds[0].url, 'https://example.org/feed.xml');
  assert.equal((await discoverFeed('https://example.org/', { resolve, fetchImpl: mk({ 'https://example.org/': '<html></html>' }) })).code, 'no_feed');
  assert.equal((await discoverFeed('https://intern.example/', { resolve: async () => [{ address: '10.0.0.5' }], fetchImpl: mk({}) })).code, 'blocked');
  assert.equal((await discoverFeed('http://example.org/')).code, 'bad_url');
});
test('Websuche und Zustellart in der Definition: nur google, nur boolesch, delivery plain/encrypted', () => {
  const base = { name: 'n', task: 't', instructions: 'i', provider: 'google', review: true, recipients: [] };
  assert.equal(validateDefinition({ ...base, webSearch: true, delivery: 'plain' }).ok, true);
  assert.equal(validateDefinition({ ...base, webSearch: 'ja' }).ok, false);
  assert.equal(validateDefinition({ ...base, provider: 'openai', webSearch: true }).ok, false, 'Websuche nur mit google');
  assert.equal(validateDefinition({ ...base, provider: 'openai', webSearch: false }).ok, true);
  assert.equal(validateDefinition({ ...base, delivery: 'bogus' }).ok, false);
});
test('Komponententypen: Monitor braucht https-URL, MCP-Typ braucht Werkzeug', () => {
  const base = { name: 'n', task: 't', instructions: 'i', provider: 'mock', review: true };
  assert.equal(validateDefinition({ ...base, component: 'rss', monitor: { url: 'https://example.org/feed' } }).ok, true);
  assert.equal(validateDefinition({ ...base, component: 'rss' }).ok, false);
  assert.equal(validateDefinition({ ...base, component: 'rss', monitor: { url: 'http://example.org' } }).ok, false);
  assert.equal(validateDefinition({ ...base, component: 'mcp-workflow' }).ok, false);
  assert.equal(validateDefinition({ ...base, component: 'mcp-worker', tools: ['srv/tool'] }).ok, true);
  assert.equal(validateDefinition({ ...base, component: 'zzz' }).ok, false);
});

test('zentral gelöschte Komponente (nicht mehr im Paket) wird lokal entfernt und als freigegeben gemeldet; lokale bleiben', () => {
  const { repo, central, db } = env();
  repo.save('lokal-x', def());
  central.handle(pack(1, [wl('wl-a'), wl('wl-del')]));
  assert.deepEqual(repo.list().map((a) => a.id).sort(), ['lokal-x', 'wl-a', 'wl-del']);
  central.handle(pack(2, [wl('wl-a')]));
  assert.deepEqual(repo.list().map((a) => a.id).sort(), ['lokal-x', 'wl-a'], 'gelöscht, lokale bleibt');
  assert.deepEqual(central.released().map((r) => r.key), ['wl-del']);
  assert.equal(db.get("SELECT COUNT(*) AS n FROM agents WHERE key = 'wl-del'").n, 0);
});
