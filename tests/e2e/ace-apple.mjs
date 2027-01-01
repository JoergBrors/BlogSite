// ACE-03: isolierter Apple-Abnahmelauf über den echten Weg – MCP über HTTP (engineering_start mit Fixtures, Statusabfragen) und der echte Agent-Auftragscode
// (runEngineeringJob) gegen den echten Server-Protokollcode (AgentPush::engineering über eine PHP-Brücke; Transport-Authentifizierung ist nicht Teil dieses Tests).
// Alles synthetisch (nach der Vorlage apple-macos: acht Quellen plus ein Security-Releases-Feed mit HTML-Dokumenten). Eigener PHP-Server auf Port 8771.
// Im Fixture-Modus gibt es keine externen Abrufe; das wird zusätzlich durch gesperrtes fetch/http/dns im Testprozess belegt. Keine Aktivierung, keine Live-Abrufe.
import { spawn, spawnSync } from 'node:child_process';
import http from 'node:http';
import https from 'node:https';
import dns from 'node:dns';
import os from 'node:os';
import path from 'node:path';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../../', import.meta.url)), PORT = 8771, BASE = `http://127.0.0.1:${PORT}`;
const env = { ...process.env, APP_URL: BASE };
const ps = (args, input) => spawnSync('powershell', ['-NoProfile', '-File', 'tools/php.ps1', ...args], { cwd: ROOT, env, encoding: 'utf8', input, maxBuffer: 64 * 1024 * 1024 });
const helper = (...a) => ps(['tests/e2e/mcp-engineering.php', ...a]).stdout.trim();
const ace = (...a) => ps(['tests/e2e/ace-apple.php', ...a]).stdout.trim();
const results = []; let failed = 0;
const ok = (c, m, extra = {}) => { console.log((c ? 'PASS ' : 'FAIL ') + m); results.push({ name: m, status: c ? 'PASS' : 'FAIL', ...extra }); if (!c) failed++; };

// Netz im Testprozess sperren (außer dem lokalen Testserver): jeder Versuch wird gezählt
const blocked = []; const realReq = http.request; const allow = (o) => { const h = typeof o === 'string' ? new URL(o).hostname : (o?.hostname ?? o?.host ?? ''); const p = Number(typeof o === 'string' ? new URL(o).port : (o?.port ?? 80)); return h === '127.0.0.1' && p === PORT; };
http.request = (o, ...r) => { if (!allow(o)) { blocked.push(String(o?.host ?? o)); throw new Error('network_blocked'); } return realReq(o, ...r); };
https.request = (o) => { blocked.push(String(o?.host ?? o)); throw new Error('network_blocked'); };
globalThis.fetch = async (u) => { blocked.push(String(u)); throw new Error('network_blocked'); };
dns.lookup = (h, ...r) => { if (h !== '127.0.0.1') blocked.push('dns:' + h); return r[r.length - 1](new Error('network_blocked')); };
const send = (p, method, headers, body) => new Promise((res, rej) => { const q = http.request({ host: '127.0.0.1', port: PORT, path: p, method, headers: { connection: 'close', ...headers, ...(body ? { 'content-length': Buffer.byteLength(body) } : {}) } }, (r) => { let d = ''; r.setEncoding('utf8'); r.on('data', (c) => (d += c)); r.on('end', () => res({ status: r.statusCode, headers: r.headers, text: d })); }); q.on('error', rej); if (body) q.write(body); q.end(); });
let rid = 0; let token = '';
const rpc = async (method, params) => { const r = await send('/mcp', 'POST', { 'content-type': 'application/json', authorization: `Bearer ${token}` }, JSON.stringify({ jsonrpc: '2.0', id: ++rid, method, ...(params ? { params } : {}) })); let b = null; try { b = JSON.parse(r.text); } catch { /* */ } return { status: r.status, body: b }; };
const call = async (name, args = {}) => { const r = await rpc('tools/call', { name, arguments: args }); return { ...r, err: r.body?.error ?? null, isError: !!r.body?.result?.isError, data: r.body?.result?.structuredContent ?? null }; };

// --- synthetische Daten ---------------------------------------------------------------------------------------------------------------------------------------
const item = (t, link, guid, d = 'Tue, 29 Dec 2026 10:00:00 GMT') => `<item><title>${t}</title><link>${link}</link><guid>${guid}</guid><pubDate>${d}</pubDate></item>`;
const rss = (...i) => ({ status: 200, headers: { 'content-type': 'application/rss+xml' }, body: `<?xml version="1.0"?><rss version="2.0"><channel><title>T</title>${i.join('')}</channel></rss>` });
const page = (title, body) => ({ status: 200, headers: { 'content-type': 'text/html' }, body: `<html><head><title>${title}</title></head><body><main><h1>${title}</h1>${body}</main></body></html>` });
const SEC = (n) => `https://support.apple.com/en-us/${n}`;
const SOURCES = [
  ['apple-dev-news', 'https://developer.apple.com/news/rss/news.rss', rss(item('Xcode 16.3 released', 'https://developer.apple.com/news/1', 'n1'), item('App Store update', 'https://developer.apple.com/news/2', 'n2'))],
  ['apple-dev-releases', 'https://developer.apple.com/news/releases/rss/releases.rss', rss(item('macOS Sequoia 15.2 (24C101)', 'https://developer.apple.com/news/r1', 'r1'), item('iOS 18.2 (22C152)', 'https://developer.apple.com/news/r2', 'r2'))],
  ['apple-newsroom', 'https://www.apple.com/newsroom/rss-feed.rss', rss(item('Apple announces new security features', 'https://www.apple.com/newsroom/p1', 'p1'))],
  ['sofa-macos', 'https://sofafeed.macadmins.io/v2/macos_data_feed.json', { status: 200, headers: { 'content-type': 'application/json' }, body: JSON.stringify({ OSVersions: [{ id: 'macos-15.2', name: 'macOS 15.2', url: SEC(125000), published: '2026-12-20T00:00:00Z' }, { id: 'macos-14.7', name: 'macOS 14.7', url: SEC(125001), published: '2026-12-21T00:00:00Z' }] }) }],
  ['derflounder', 'https://derflounder.wordpress.com/feed/', rss(item('Installing macOS 15.2 with CVE-2099-1001 fixed', 'https://derflounder.wordpress.com/2026/12/1', 'd1'))],
  ['eclectic-light', 'https://eclecticlight.co/feed/', rss(item('What changed in macOS 15.2', 'https://eclecticlight.co/2026/12/1', 'e1'))],
  ['mr-macintosh', 'https://mrmacintosh.com/feed/', rss(item('macOS 15.2 full installer', 'https://mrmacintosh.com/1', 'm1'))],
  ['macrumors', 'https://feeds.macrumors.com/MacRumors-All', rss(item('macOS Sequoia 15.2 now available', 'https://www.macrumors.com/1', 'mr1'))],
  ['apple-security-releases', 'https://support.apple.com/en-us/rss/securityupdates.rss', rss(item('About the security content of macOS Sequoia 15.2', SEC(125000), 's1'), item('About the security content of iOS 18.2', SEC(125002), 's2'))],
];
const DOCS = { [SEC(125000)]: page('About the security content of macOS Sequoia 15.2', '<p>Impact: An app may gain root. CVE-2099-1001 CVE-2099-1002</p>'), [SEC(125001)]: page('About the security content of macOS Sonoma 14.7', '<p>CVE-2099-1003</p>'), [SEC(125002)]: page('About the security content of iOS 18.2', '<p>CVE-2099-1004</p>') };
const FIXTURES = Object.fromEntries([...SOURCES.map(([, u, f]) => [u, f]), ...Object.entries(DOCS), ['https://developer.apple.com/news/r1', page('macOS 15.2', 'CVE-2099-1001')], ['https://developer.apple.com/news/r2', page('iOS 18.2', 'CVE-2099-1004')]]);
const RULE = { id: 'art', name: 'Apple-Sicherheitsdokument', type: 'article_url', enabled: true, sourceIds: [], dependsOn: [], input: { field: 'canonical_url' }, http: { method: 'GET', allowedHosts: ['support.apple.com', 'developer.apple.com'], allowedContentTypes: ['text/html'], maxBytes: 500000, timeoutSeconds: 20, maxRedirects: 2 }, limits: { maxPerRun: 30, cacheDays: 7, minIntervalMs: 0 }, extract: { title: true, articleBody: true, references: true, identifiers: ['cve'] }, output: { target: 'enrichment.article', includeProvenance: true, persistRawBody: false } };

const { sourceId } = await import(new URL('../../agent/src/catalog/engineer.mjs', import.meta.url));
RULE.sourceIds = [sourceId('https://support.apple.com/en-us/rss/securityupdates.rss'), sourceId('https://sofafeed.macadmins.io/v2/macos_data_feed.json')]; // nur Quellen, deren Datensätze auf Apple-Sicherheitsdokumente verweisen
const server = spawn('powershell', ['-NoProfile', '-File', 'tools/php.ps1', '-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/router.php'], { cwd: ROOT, env, stdio: 'ignore' });
let conn = 0; let runId = '';
try {
  for (let i = 0; i < 40; i++) { try { await send('/', 'GET', {}); break; } catch { await new Promise((r) => setTimeout(r, 250)); } }
  helper('grants-save'); helper('grants', 'on'); helper('user', 'tst-e2e-eng', 'BlogSite.Admin');
  token = helper('token', 'tst-e2e-eng', 'engineering:propose,articles:read');
  conn = Number(ace('setup')); ok(conn > 0 && /^bsm_/.test(token), 'Testumgebung: Token (engineering:propose) und Testverbindung angelegt');
  const before = JSON.parse(ace('counts', 'tst-ace-apple'));

  // 1) MCP: Start mit Fixtures aller neun Quellen und der HTML-Dokumente (regressiert den P0-Fehler „fixtures.unbekanntes Feld https://…“)
  const st = await call('engineering_start', { goal: 'Apple macOS Security Releases (isolierter Abnahmelauf)', catalogId: 'tst-ace-apple', urls: SOURCES.map(([, u]) => u), fixtures: FIXTURES, enrichmentRules: [RULE], alternatives: { 'apple-dev-news': ['https://developer.apple.com/news/releases/rss/releases.rss'] }, idempotencyKey: 'ace-apple-1' });
  ok(st.status === 200 && !st.isError && st.data?.dispatched === true && st.data?.mode === 'fixture', `MCP engineering_start akzeptiert ${Object.keys(FIXTURES).length} Fixtures (URL-Schlüssel) und weist zu (Modus fixture)`, { detail: st.data });
  runId = st.data?.id ?? '';
  const bad = await call('engineering_start', { goal: 'Negativfall Fixtures', catalogId: 'tst-ace-apple', fixtures: { 'https://a.example/x': { body: 'x', url: 'u' } } });
  ok((bad.isError || bad.err) && /unbekanntes Feld url/.test(JSON.stringify(bad.data ?? bad.err)), 'MCP: unbekannte Felder innerhalb der Fixture-Map werden weiterhin abgelehnt');
  const bad2 = await call('engineering_start', { goal: 'Negativfall Schlüssel', catalogId: 'tst-ace-apple', fixtures: { 'file:///etc/passwd': { body: 'x' } } });
  ok(bad2.isError || !!bad2.err, 'MCP: Fixture-Schlüssel ohne http(s) werden abgelehnt');

  // 2) Agent: echter Auftragscode gegen den echten Server-Protokollcode
  const { runEngineeringJob } = await import(new URL('../../agent/src/catalog/engineering-job.mjs', import.meta.url));
  const api = async (_ep, body) => { const r = ps(['tests/e2e/ace-apple.php', 'bridge', String(conn)], JSON.stringify(body)); try { return JSON.parse(r.stdout); } catch { return { status: 0, body: {} }; } };
  const dataDir = mkdtempSync(path.join(os.tmpdir(), 'ace-apple-'));
  const job = await runEngineeringJob({ api, runId, version: '0.2.7', dataDir, heartbeatMs: 0, log: () => {} });
  ok(job.status === 'finished' && job.state === 'done', `Agent-Auftrag abgeschlossen (Status ${job.status}, Zustand ${job.state ?? '–'})`, { detail: job });

  // 3) Ergebnis ausschließlich über MCP lesen; Stufen aus dem gespeicherten Dry-Run-Bericht (vom Agent übertragen)
  const ov = await call('engineering_overview', { runId }); const q = await call('quality_report_get', { runId, detail: 'full' }); const dg = await call('draft_get', { runId, detail: 'full' });
  mkdirSync(path.join(ROOT, 'out'), { recursive: true });
  const dm = JSON.parse(ace('metrics', runId, 'dryrun')); const metrics = JSON.parse(dm.metrics); const qm = JSON.parse(ace('metrics', runId, 'quality'));
  writeFileSync(path.join(ROOT, 'out', 'ace-apple-overview.json'), JSON.stringify({ job, overview: ov.data, quality: q.data, draft: dg.data, dryrun: { verdict: dm.verdict, metrics } }, null, 1));
  const stage = Object.fromEntries((metrics.stages ?? []).map((x) => [x.stage, x.status]));
  const CHAIN = ['discovery', 'parsing', 'mapping', 'filtering', 'normalization', 'deduplication', 'lookup', 'enrichment', 'persistence', 'knowledge', 'mcp', 'llm_context'];
  ok(CHAIN.every((k) => k in stage), 'Prüfkette: alle zwölf Stufen Quelle → Probe → Mapping → … → MCP → Recherchekontext im Bericht');
  ok(['discovery', 'parsing', 'mapping', 'filtering', 'normalization', 'deduplication', 'enrichment', 'persistence', 'knowledge', 'mcp', 'llm_context'].every((k) => stage[k] === 'ok'), 'Stufen tatsächlich ausgeführt (ok): ' + CHAIN.map((k) => `${k}=${stage[k]}`).join(' '));
  ok(stage.lookup === 'skipped', 'Stufe lookup: nicht ausgeführt (keine Lookup-Regel im Catalog) – ausdrücklich NICHT als bestanden gewertet');
  ok((metrics.simulatedStages ?? []).length === 0 && metrics.isolation?.sink === 'server-replay' && dm.simulated === 0, 'Keine simulierte Stufe: Persistenz, Knowledge und MCP liefen über den echten Server-Replay (nicht simuliert)');
  ok(metrics.isolation?.writes === 0 && JSON.stringify(metrics.isolation?.methods) === '["GET"]', 'Dry-Run: keine Schreibzugriffe, nur GET');
  const byUrl = Object.keys(metrics.usage?.byUrl ?? {}); const allowed = Object.keys(FIXTURES);
  ok(byUrl.length >= 12 && byUrl.every((u) => allowed.includes(u)), `Abrufe nur aus Fixtures (${byUrl.length} Adressen: neun Quellen und ${byUrl.length - 9} HTML-Dokumente)`);
  ok(SOURCES.every(([, u]) => byUrl.includes(u)), 'Alle neun Quellen wurden im Dry-Run abgerufen (aus Fixtures)');
  const cfg = dg.data?.config ?? {}; const rule = cfg.enrichment?.rules?.[0];
  ok((cfg.sources ?? []).length === 9 && cfg.sources.every((x) => x.enabled === false) && cfg.schemaVersion === 2, 'Entwurf: neun Quellen, alle deaktiviert, Schema 2');
  ok(rule?.id === 'art' && rule.enabled === true && JSON.stringify([...rule.http.allowedHosts].sort()) === '["developer.apple.com","support.apple.com"]', 'Anreicherungsregel (Apple-Sicherheitsdokumente) im Entwurf, Hosts auf Apple begrenzt');
  const reps = Object.fromEntries((q.data?.reports ?? []).map((r) => [r.kind, r]));
  ok(reps.dryrun && reps.quality && reps.dryrun.currentConfig && reps.quality.currentConfig, 'Berichte dryrun und quality liegen vor und sind an die aktuelle Entwurfsversion (Hash) gebunden');
  ok(dm.config_hash === dm.draft_hash && qm.config_hash === dm.draft_hash && dm.version === dg.data?.version, `Berichts-Hash = Entwurfs-Hash (Version ${dm.version})`);
  ok(dm.origin === 'agent' && qm.origin === 'agent' && qm.simulated === 0, 'Berichte stammen vom Agent und wurden an den Server übertragen (Herkunft agent, nicht simuliert)');
  const unknownIn = (r) => (r.findings ?? []).filter((x) => x.verdict !== 'pass' && x.verdict !== 'not_applicable').length;
  ok((q.data?.reports ?? []).every((r) => r.verdict !== 'pass' || unknownIn(r) === 0), 'Kein Bericht mit PASS, solange Befunde nicht bestanden sind (unbekannt bleibt unbekannt)', { verdicts: Object.fromEntries((q.data?.reports ?? []).map((r) => [r.kind, r.verdict])) });
  ok(JSON.stringify(q.data?.missing) === '["config"]' && /nicht nachgewiesen/.test(q.data?.note ?? ''), 'Fehlender Konfigurationsbericht wird als „nicht nachgewiesen“ gemeldet, nicht als bestanden');
  ok(JSON.stringify(ov.data?.missingReports) === '[]' && ov.data?.submittable === true, 'Überblick: Agent-Berichte (dryrun, quality) vollständig; Einreichbarkeit hängt nicht an einem Bericht mit PASS');

  // 3b) ACE-04..08 über dieselben MCP-Antworten
  const us = ov.data?.run?.used ?? {}; const bud = ov.data?.run?.budget ?? {};
  ok(us.requests === 0 && us.fixtureHits > 0 && us.wallMs > 0 && us.cycles >= 1 && us.iterations >= 0 && us.requests <= bud.maxRequests, `ACE-04: Verbrauch getrennt – ${us.requests} externe Requests, ${us.fixtureHits} Fixture-Zugriffe, Laufzeit ${us.wallMs} ms, ${us.cycles} Prüfdurchläufe, ${us.iterations} Nachbesserungsrunden`, { us });
  ok(metrics.dataSource?.mode === 'fixture' && metrics.dataSource.externalRequests === 0 && metrics.dataSource.fixtureHits > 0 && metrics.usage.externalRequests === 0, 'ACE-04: Fixture-Modus ausgewiesen (keine externen Requests, Fixture-Zugriffe getrennt)');
  ok((metrics.simulation?.simulatedStages ?? []).length === 0 && (metrics.simulation?.executedStages ?? []).length >= 10 && metrics.simulation.skippedStages.includes('lookup'), 'Fixture-Modus und Simulation getrennt: Datenquelle Fixtures, aber keine simulierte Stufe; ausgeführte und übersprungene Stufen benannt');
  ok(ov.data?.run?.state === 'done' && ov.data?.agent?.progress?.status === 'done' && ov.data.agent.progress.final === true, 'ACE-05: abgeschlossener Auftrag zeigt Fortschritt „done“, nie „running“', { state: ov.data?.run?.state, progress: ov.data?.agent?.progress });
  const lk = (reps0) => reps0.dryrun?.findings?.find((x) => x.id === 'stage:lookup');
  const reps0 = Object.fromEntries((q.data?.reports ?? []).map((r) => [r.kind, r]));
  ok(lk(reps0)?.verdict === 'not_applicable' && /Lookup/.test(lk(reps0).detail), 'ACE-06: Lookup-Stufe ohne Lookup-Regel ist NOT_APPLICABLE (mit Begründung), nicht UNKNOWN');
  const qf = (id) => reps0.quality?.findings?.find((x) => x.id === id);
  ok(qf('component:mcp_availability')?.verdict === 'pass' && /\d+\/\d+/.test(qf('component:mcp_availability').detail ?? '') && qf('component:server_replay_consistent')?.verdict === 'pass', 'ACE-06: MCP-Verfügbarkeit und Server-Replay-Konsistenz über den echten Pfad nachgewiesen');
  const sc = qf('component:source_consistency'); ok(['pass', 'not_applicable'].includes(sc?.verdict) && (sc.verdict !== 'not_applicable' || /nichts zu vergleichen/.test(sc.detail)), `ACE-06: Quellenkonsistenz ${sc?.verdict}: ${sc?.detail}`);
  const pq = reps0.quality; ok(pq.counts.total > 20 && pq.counts.sourceTotal === pq.counts.total && pq.counts.truncatedAtSource === false && pq.findingsPage.total === pq.counts.total, `ACE-07: Bericht nennt Gesamtzahl (${pq.counts.total}), Abschneide-Kennzeichen (keines) und Seitenangaben`);
  ok(pq.findings.some((x) => typeof x.value === 'number' && typeof x.threshold === 'number' && x.op) && pq.findings.some((x) => (x.evidence ?? []).length > 0) && !!pq.thresholds?.source, 'ACE-07: Befunde mit Messwert, Grenzwert, Vergleich und konkreten Belegen; Grenzwerte im Bericht');
  const pg = await call('quality_report_get', { runId, detail: 'standard', kind: 'quality', limit: 5, offset: 5 }); const pr = pg.data?.reports?.[0];
  ok(pr?.findingsPage?.returned === 5 && pr.findingsPage.offset === 5 && pr.findingsPage.hasMore === true && pr.findings.length === 5, 'ACE-07: Pagination (limit/offset/hasMore) über MCP');
  const asg = q.data?.assessment;
  ok(asg && typeof asg.submittable === 'boolean' && typeof asg.reviewComplete === 'boolean' && ['not_ready', 'conditional', 'ready'].includes(asg.activationReadiness) && asg.requiresAdmin === true, 'ACE-08: Einreichbarkeit, Prüfvollständigkeit und Aktivierungsbereitschaft getrennt ausgewiesen', { asg });
  ok(asg.submittable === true && asg.reviewComplete === false && asg.reviewGaps.includes('missing:config') && asg.activationReadiness === 'conditional', 'ACE-08: fehlender Konfigurationsbericht ⇒ einreichbar, aber Prüfung unvollständig und nur bedingt aktivierungsbereit (nie uneingeschränkt)', { asg });

  // 4) Bindung an die Entwurfsversion: neue Version ⇒ alte Berichte gelten nicht; serverseitige Validierung erzeugt den Konfigurationsbericht
  const V = Number(dg.data?.version); const N = V + 1;
  const v3cfg = { ...cfg, name: 'Apple macOS (Abnahme v3)' };
  const sv = await call('draft_save', { runId, kind: 'catalog', target: 'tst-ace-apple', json: JSON.stringify(v3cfg) });
  ok(!sv.isError && !sv.err && sv.data?.version === N, `draft_save: neue Entwurfsversion ${N}`);
  const q3 = await call('quality_report_get', { runId, version: N });
  ok((q3.data?.reports ?? []).length === 0 && JSON.stringify(q3.data?.missing) === '["config","dryrun","quality"]', 'Neue Version: keine Berichte übernommen (dryrun und quality fehlen bis zu neuem Test)');
  const q2 = await call('quality_report_get', { runId, version: V }); ok((q2.data?.reports ?? []).length >= 2 && q2.data.reports.every((r) => r.currentConfig), 'Alte Version: Berichte bleiben unverändert erhalten (unveränderlich)');
  const vd = await call('draft_validate', { runId, version: N }); const q3b = await call('quality_report_get', { runId, version: N });
  ok(!vd.isError && (q3b.data?.reports ?? []).some((r) => r.kind === 'config') && q3b.data.missing.includes('dryrun'), 'draft_validate: Konfigurationsbericht für die neue Version (Herkunft Server); Dry-Run und Qualität weiterhin offen');
  const df = await call('draft_diff', { runId, fromVersion: V, toVersion: N });
  ok(df.data?.entries?.length === 1 && df.data.entries[0].path === 'name' && df.data.summary.total === 1, 'draft_diff alt → neu: genau die Namensänderung mit Feldpfad und Vorher/Nachher');

  // 5) erneuter Test einer vorhandenen Entwurfsversion über dispatch (Fortsetzen) mit Fixtures – kein Netz
  const rd = await call('engineering_dispatch', { runId, version: V, fixtures: FIXTURES, alternatives: { 'apple-dev-news': ['https://developer.apple.com/news/releases/rss/releases.rss'] } });
  ok(!rd.isError && !rd.err, 'engineering_dispatch akzeptiert Fixtures ebenfalls (erneuter Test der vorhandenen Entwurfsversion)', { detail: rd.data ?? rd.err });

  const after = JSON.parse(ace('counts', 'tst-ace-apple'));
  ok(JSON.stringify(before) === JSON.stringify(after), 'Isolation: keine Zeile in Catalog-/Knowledge-Tabellen verändert, kein aktiver Test-Catalog', { before, after });
  const act = await call('draft_submit', { runId, version: N }); ok(act.isError || !!act.err || act.data?.status !== 'active', 'Keine Aktivierung über MCP: höchstens Einreichen, Aktivierung nur im Cockpit');
  ok(blocked.length === 0, `Fixture-Modus: keine externen Abrufe (gesperrte Versuche: ${blocked.length})`, { blocked });
} catch (e) { console.log('FAIL Ausnahme: ' + e.message); failed++; } finally {
  ace('cleanup'); helper('cleanup'); helper('grants-restore'); server.kill();
}
writeFileSync(path.join(ROOT, 'out', 'ace-apple-result.json'), JSON.stringify({ generated: new Date().toISOString(), results }, null, 1));
console.log(`ace-apple: ${results.filter((r) => r.status === 'PASS').length} PASS, ${failed} FAIL`);
process.exit(failed ? 1 : 0);
