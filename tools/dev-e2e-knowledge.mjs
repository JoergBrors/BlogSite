#!/usr/bin/env node
// Offline-Ende-zu-Ende-Lauf der Wissenskette (ADR-CATALOG-031, M14) mit synthetischen GMM-Fixtures.
// Kein Netz, kein Server, keine Datenbank, keine Ports (nichts berührt den Dev-Server auf 8765), keine KI-Aufrufe.
// Stufen: Dry-Run (Feed → Deep Link → HTML-Tabelle → Fakten) → Quality-Gates → Lebenszyklus (Konfigurationsänderung ⇒ stale_config).
// Exit 0 nur, wenn alle Prüfungen PASS sind. Was ohne Server/DB nicht belegbar ist, wird als SKIPPED ausgewiesen (nie als PASS).
import { readFileSync } from 'node:fs';
import { runDryRun } from '../agent/src/catalog/dryrun.mjs';
import { evaluate } from '../agent/src/catalog/quality.mjs';
import { currentParts, changedParts, staleReason } from '../agent/src/catalog/enrich/lifecycle.mjs';

const ROOT = new URL('../', import.meta.url); const H = 'https://www.gmm.example';
const fx = (n) => readFileSync(new URL(`agent/test/fixtures/gmm/${n}`, ROOT), 'utf8');
const def = JSON.parse(readFileSync(new URL('catalogs/examples/gmm-600-facts.v2.catalog.json', ROOT), 'utf8'));
const FEED = `<?xml version="1.0"?><rss version="2.0"><channel><title>GMM</title><item><title>Meisterschaft 2026</title><link>${H}/standings-2026</link><guid>g1</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>`;
const FX = { [`${H}/feed.xml`]: { headers: { 'content-type': 'application/rss+xml' }, body: FEED }, [`${H}/standings-2026`]: { headers: { 'content-type': 'text/html' }, body: fx('standings-2026.html') } };
const cat = { key: 'dev-gmm-e2e', visibility: 'public', definition: { ...def, sources: def.sources.map((s) => ({ ...s, enabled: true })) } };

const rows = []; const rec = (id, status, detail) => { rows.push({ id, status, detail }); };
const t0 = Date.now();
const r = await runDryRun(cat, { fixtures: FX, sink: { kind: 'memory', simulated: true, store: async (recs) => ({ stored: recs.length, rejected: [] }) } });
const dl = r.stages.find((s) => s.stage === 'deeplinks'); const f = dl?.out?.facts;
const bad = r.stages.filter((s) => s.status === 'failed').map((s) => s.stage); rec('E01 Dry-Run ausgeführt, keine fehlgeschlagene Stufe', r.stages.length > 0 && !bad.length ? 'PASS' : 'FAIL', `${r.stages.length} Stufen, fehlgeschlagen: ${bad.join(',') || 'keine'}`);
rec('E02 Deep-Link-Dokument abgerufen', (f?.documents ?? 0) >= 1 ? 'PASS' : 'FAIL', `${f?.documents ?? 0} Dokument(e) mit Tabelle`);
rec('E03 Fakten extrahiert (36 Zeilen, 1 defekt verworfen)', f?.byType?.standing === 36 && f.rejectedRows === 1 ? 'PASS' : 'FAIL', JSON.stringify({ standing: f?.byType?.standing, rejected: f?.rejectedRows }));
const q = evaluate(r, cat.definition).component.checks; const g = (id) => q.find((c) => c.id === id)?.verdict;
rec('E04 Gate facts_extracted', g('facts_extracted') === 'pass' ? 'PASS' : 'FAIL', String(g('facts_extracted')));
rec('E05 Gate facts_server_replay ohne Server', g('facts_server_replay') === 'unknown' ? 'PASS' : 'FAIL', 'ohne Replay bleibt es unknown (nie PASS ohne Nachweis)');
rec('E06 Gate facts_mcp_readable ohne Server', g('facts_mcp_readable') === 'unknown' ? 'PASS' : 'FAIL', 'ohne MCP-Abruf bleibt es unknown');
const rule = { id: 'r1', type: 'http.json', http: { allowedHosts: ['www.gmm.example'] } };
const a = currentParts(rule, def); const row = { configHash: a.rule, evalHash: a.eval, parts: JSON.stringify({ rule: a.rule, linkPolicy: a.linkPolicy, factSchema: a.factSchema, adapter: a.adapter }), evaluatedMs: Date.now(), attemptMs: Date.now(), status: 'ok' };
rec('E07 Lebenszyklus: unveränderte Konfiguration ⇒ aktuell', staleReason(row, a) === null ? 'PASS' : 'FAIL', String(staleReason(row, a)));
const b = currentParts(rule, { ...def, linkPolicy: { ...def.linkPolicy, exactPaths: ['/neu'] } });
rec('E08 Lebenszyklus: Link-Richtlinie geändert ⇒ stale_config (nur linkPolicy)', staleReason(row, b) === 'stale_config' && changedParts(row, b).join() === 'linkPolicy' ? 'PASS' : 'FAIL', changedParts(row, b).join());
for (const x of ['Server-Replay und Speicherung (MariaDB)', 'MCP-Abruf catalog_get_facts über JSON-RPC', 'Cockpit-Seiten im Browser', 'Live-Abruf der GMM-Seiten']) rec(`SKIPPED ${x}`, 'SKIPPED', 'nicht Teil des Offline-Laufs; Nachweis siehe docs/KNOWLEDGE-RUNBOOK-DEV.md');

for (const x of rows) console.log(`${x.status.padEnd(7)} ${x.id} – ${x.detail}`);
const fail = rows.filter((x) => x.status === 'FAIL').length;
console.log(`\n${rows.filter((x) => x.status === 'PASS').length} PASS, ${fail} FAIL, ${rows.filter((x) => x.status === 'SKIPPED').length} SKIPPED in ${Date.now() - t0} ms`);
process.exit(fail ? 1 : 0);
