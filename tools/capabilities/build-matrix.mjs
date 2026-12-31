#!/usr/bin/env node
// Gesamtmatrix: verbindet die Capability Registry (build-registry.mjs), die letzten Testergebnisse je Gruppe (run-groups.mjs) und die dokumentierten Befunde.
// Ausgabe: artifacts/capability-coverage/capability-matrix.{json,md}. Aufruf: node tools/capabilities/build-matrix.mjs [--docs]  (--docs schreibt zusätzlich docs/CAPABILITY-MATRIX.md)
// Ergebnisse stammen nur aus tatsächlichen Läufen (test-results.json); ohne Lauf steht „nicht ausgeführt“. SKIP/BLOCKED/MANUAL zählen nie als bestanden.
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GROUPS } from './groups.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'); const A = join(ROOT, 'artifacts/capability-coverage');
const rd = (f) => (existsSync(join(A, f)) ? JSON.parse(readFileSync(join(A, f), 'utf8')) : null);
const reg = rd('capability-registry.json'); const res = rd('test-results.json'); const chains = rd('chain-results.json');
if (!reg) { console.error('capability-registry.json fehlt: erst node tools/capabilities/build-registry.mjs'); process.exit(2); }

// Welche Capability-Kategorie wird von welcher Testgruppe gedeckt (feste, dokumentierte Zuordnung)
const CAT_GROUP = { 'Discovery-Quelltyp': ['discovery', 'parser', 'http'], 'Enrichment-Provider': ['provider', 'mapping'], 'Master-Profil': ['master'], 'MCP-Werkzeug': ['mcp'], 'LLM-Adapter': ['llm'], 'Filteroperator': ['parser'], 'Deep-Link-Dokumenttyp': ['deeplink'], 'Lookup-Kennung': ['provider'], 'Datenbank': ['migration'], 'Administratoroberfläche': ['e2e'] };
const groupStatus = (id) => res?.groups?.[id]?.status ?? 'nicht ausgeführt';
const FINDINGS = rd('findings.json')?.findings ?? [];

const rows = reg.capabilities.map((c) => {
  const gs = CAT_GROUP[c.category] ?? []; const st = gs.map(groupStatus);
  const result = !gs.length ? 'nicht zugeordnet' : st.every((x) => x.startsWith('PASS')) ? (st.some((x) => x.includes('SKIP')) ? 'PASS (mit SKIP)' : 'PASS') : st.includes('FAIL') ? 'FAIL' : st.includes('BLOCKED') ? 'BLOCKED' : st.includes('MANUAL') ? 'MANUAL' : 'nicht ausgeführt';
  const hasTest = (c.tests?.files?.length ?? 0) > 0;
  return { capability: c.name, category: c.category, status: c.status, tests: c.tests?.files ?? [], testHit: hasTest, replay: !!c.tests?.replay, groups: gs, result: c.status === 'vollständig' || c.status === 'teilweise' ? (hasTest ? result : 'ohne Testtreffer') : `Status ${c.status}: ${result}` };
});
const count = (f) => rows.filter(f).length;
const summary = { capabilities: rows.length, byStatus: Object.fromEntries([...new Set(rows.map((r) => r.status))].map((s) => [s, count((r) => r.status === s)])), withTestHit: count((r) => r.testHit), withoutTestHit: count((r) => !r.testHit), withReplay: count((r) => r.replay),
  groups: GROUPS.map((g) => ({ id: g.id, name: g.name, status: groupStatus(g.id), pass: res?.groups?.[g.id]?.pass ?? null, fail: res?.groups?.[g.id]?.fail ?? null, skip: res?.groups?.[g.id]?.skip ?? null })), chains: chains?.results?.map((r) => ({ chain: r.chain, name: r.name, status: r.status, pass: r.pass, fail: r.fail, blockedChecks: r.blockedChecks })) ?? [], registryCommit: reg.commit, resultsCommit: res?.commit ?? null };
writeFileSync(join(A, 'capability-matrix.json'), JSON.stringify({ generated: new Date().toISOString(), summary, rows, findings: FINDINGS }, null, 1));

const esc = (s) => String(s).replaceAll('|', '/');
const md = [`# Capability-Gesamtmatrix`, '', `Erzeugt aus Registry (Commit ${reg.commit}) und letzten Testläufen (${res?.commit ?? 'keine'}). **Ergebnisse stammen nur aus tatsächlich ausgeführten Läufen; SKIP, BLOCKED und MANUAL zählen nie als bestanden.** Die „Testtreffer“-Spalte ist eine Textsuche (Hinweis, kein Beweis).`, '',
  `## Zusammenfassung`, '', `- Capabilities: **${summary.capabilities}** (${Object.entries(summary.byStatus).map(([k, v]) => `${k}: ${v}`).join(', ')})`, `- mit Testtreffer: ${summary.withTestHit}, ohne: ${summary.withoutTestHit}, mit Replay-Bezug: ${summary.withReplay}`, '',
  '## Testgruppen (Dauerkommandos)', '', '| Gruppe | Status | bestanden | fehlgeschlagen | übersprungen |', '|---|---|---|---|---|', ...summary.groups.map((g) => `| ${g.name} (\`${g.id}\`) | ${g.status} | ${g.pass ?? '–'} | ${g.fail ?? '–'} | ${g.skip ?? '–'} |`), '',
  ...(summary.chains.length ? ['## Regelketten (Replay)', '', '| Kette | Status | Prüfungen bestanden | fehlgeschlagen | blockiert |', '|---|---|---|---|---|', ...summary.chains.map((c) => `| ${c.chain} ${c.name} | ${c.status} | ${c.pass} | ${c.fail} | ${c.blockedChecks ?? '–'} |`), ''] : []),
  '## Matrix je Capability', '', '| Capability | Kategorie | Umsetzungsstand | Testgruppen | Testdateien (Auszug) | Ergebnis |', '|---|---|---|---|---|---|', ...rows.map((r) => `| ${esc(r.capability)} | ${esc(r.category)} | ${r.status} | ${r.groups.join(', ') || '–'} | ${r.tests.slice(0, 2).map((t) => t.split('/').pop()).join(', ') || '–'} | ${esc(r.result)} |`), ''];
writeFileSync(join(A, 'capability-matrix.md'), md.join('\n'));
if (process.argv.includes('--docs')) writeFileSync(join(ROOT, 'docs/CAPABILITY-MATRIX.md'), md.join('\n'));
console.log(`Matrix: ${rows.length} Capabilities, ${summary.groups.filter((g) => g.status.startsWith('PASS')).length}/${summary.groups.length} Gruppen bestanden`);
