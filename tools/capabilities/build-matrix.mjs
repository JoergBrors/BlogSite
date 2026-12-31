#!/usr/bin/env node
// Gesamtmatrix: Registry (Implementierung, Integration) + Testzuordnung (coverage-map.json) + tatsächliche Gruppenergebnisse (Verifikation) + Finding Registry.
// Ausgabe: artifacts/capability-coverage/capability-matrix.{json,md}; --docs schreibt zusätzlich docs/CAPABILITY-MATRIX.md.
// Grundsatz (F-37): Weder Dateiexistenz noch Texttreffer sind ein Ergebnis. Verifikation = zugeordnete Testdatei liegt in einer Gruppe, deren aktuelles Ergebnis PASS ist UND zum jetzigen Stand
// (Commit, Arbeitsbaum, Fixture-Version) gehört; sonst STALE. Die Gruppe „full“ ist nur eine Gesamtprüfung und wird NICHT zur Zuordnung addiert (überlappende Tests).
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { GROUPS } from './groups.mjs';
import { freshness } from './evaluate.mjs';
import { provenanceNow } from './provenance.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'); const A = join(ROOT, 'artifacts/capability-coverage');
const rd = (f, base = A) => (existsSync(join(base, f)) ? JSON.parse(readFileSync(join(base, f), 'utf8')) : null);
const reg = rd('capability-registry.json'), res = rd('test-results.json'), chains = rd('chain-results.json'), FIND = rd('tools/capabilities/findings.json', ROOT)?.findings ?? [];
if (!reg) { console.error('capability-registry.json fehlt: erst node tools/capabilities/build-registry.mjs'); process.exit(2); }
const now = provenanceNow();

// Datei → Gruppen (nur thematische Gruppen; „full“, „e2e“ und „evaluation“ ausgenommen)
const fileGroups = new Map();
const pkgList = (cwd) => String(JSON.parse(readFileSync(join(ROOT, cwd, 'package.json'), 'utf8')).scripts.test).replace(/^node --test\s+/, '').split(/\s+/).map((f) => `${cwd}/${f}`);
for (const g of GROUPS.filter((x) => !['full', 'e2e', 'evaluation'].includes(x.id))) for (const c of g.cmds) {
  const files = c.kind === 'node' ? (c.all ? pkgList(c.cwd) : c.files.map((f) => `${c.cwd}/${f}`)) : c.kind === 'phpunit' ? (c.files ?? []) : [];
  for (const f of files) fileGroups.set(f, [...new Set([...(fileGroups.get(f) ?? []), g.id])]);
}
const groupState = (id) => { const e = res?.groups?.[id]; if (!e) return 'NOT_RUN'; if (freshness(e, now).stale) return 'STALE'; return e.status; };
const CLASS = (f) => (f.startsWith('tools/replay') ? 'replay' : f.startsWith('tests/e2e') ? 'browser' : /^(agent|runner)\/test|^tests\/(Unit|Integration)/.test(f) ? 'unit/integration' : 'sonstige');

const rows = reg.capabilities.map((c) => {
  const files = c.tests.files.length ? (JSON.parse(readFileSync(join(ROOT, 'tools/capabilities/coverage-map.json'), 'utf8')).map[c.id]?.files ?? c.tests.files) : [];
  const gids = [...new Set(files.flatMap((f) => fileGroups.get(f) ?? (f.startsWith('tools/replay') ? ['replay'] : [])))];
  const states = gids.map((g) => ({ group: g, state: groupState(g) }));
  const pick = (...ss) => ss.find((s) => states.some((x) => x.state === s));
  const verification = !files.length ? 'UNTESTED' : !states.length ? 'NOT_RUN' : pick('FAIL') ?? pick('STALE') ?? pick('BLOCKED') ?? pick('NOT_RUN') ?? (states.some((x) => x.state === 'PASS') ? 'PASS' : pick('SKIP', 'READY', 'MANUAL') ?? 'NOT_RUN');
  const classes = [...new Set(files.map(CLASS))];
  const implemented = c.status === 'vollständig' ? 'implemented' : c.status === 'teilweise' ? 'partial' : c.status === 'geplant' ? 'planned' : 'not_implemented';
  const layers = { schema: c.evidence?.schemaAllows ?? c.evidence?.schema ?? c.evidence?.schemaRuleType ?? null, ui: c.configurableUI, runtime: c.agentRuntime, persistence: c.persistence, knowledge: c.knowledge, mcp: c.mcpOutput ?? c.configurableMCP, llm: c.llm };
  const open = FIND.filter((f) => f.capability === c.id && f.status === 'open').map((f) => f.id);
  return { id: c.id, category: c.category, implementation: implemented, integration: layers, integrationNote: 'Schichtangaben stammen aus Registry-Querprüfungen (Probe/Schema); nur „verification“ stammt aus Testergebnissen', verification, verificationGroups: states, evidenceClasses: { unit_integration: classes.includes('unit/integration'), replay: classes.includes('replay') || gids.includes('replay'), browser: classes.includes('browser') && groupState('e2e') === 'PASS', live: false }, tests: files, openFindings: open, untestedReason: c.tests.untestedReason };
});
const cnt = (f) => rows.filter(f).length; const byV = Object.fromEntries([...new Set(rows.map((r) => r.verification))].map((v) => [v, cnt((r) => r.verification === v)]));
const groupRows = GROUPS.map((g) => { const e = res?.groups?.[g.id]; return { id: g.id, name: g.name, status: e ? groupState(g.id) : 'NOT_RUN', recordedStatus: e?.status ?? null, pass: e?.pass ?? null, fail: e?.fail ?? null, skip: e?.skip ?? null, blocked: e?.blocked ?? null, reasons: e?.reasons ?? [], runId: e?.runId ?? null, commit: e?.provenance?.commit ?? null, workingTree: e?.provenance?.workingTree ?? null, fixtureVersion: e?.provenance?.fixtureVersion ?? null }; });
const summary = { capabilities: rows.length, implementation: Object.fromEntries([...new Set(rows.map((r) => r.implementation))].map((s) => [s, cnt((r) => r.implementation === s)])), verification: byV, evidence: { unit_integration: cnt((r) => r.evidenceClasses.unit_integration), replay: cnt((r) => r.evidenceClasses.replay), browser: cnt((r) => r.evidenceClasses.browser), live: 0 }, groups: groupRows,
  chains: chains?.results?.map((r) => ({ chain: r.chain, name: r.name, status: r.status, pass: r.pass, fail: r.fail, blockedChecks: r.blockedChecks })) ?? [], current: now, findings: { total: FIND.length, open: FIND.filter((f) => f.status === 'open').length, fixed: FIND.filter((f) => f.status === 'fixed').length } };
writeFileSync(join(A, 'capability-matrix.json'), JSON.stringify({ generated: new Date().toISOString(), summary, rows, findings: FIND }, null, 1));

const esc = (s) => String(s).replaceAll('|', '/');
const md = ['# Capability-Gesamtmatrix', '', `Stand: Commit \`${now.commit}\`, Arbeitsbaum \`${now.workingTree}\`, Fixture-Version \`${now.fixtureVersion}\`. **Nur PASS zählt als bestanden. FAIL, SKIP, BLOCKED, MANUAL, READY, STALE und NOT_RUN werden getrennt ausgewiesen.** Ergebnisse, die nicht zu diesem Stand gehören, stehen als STALE.`, '',
  '## Zusammenfassung', '', `- Capabilities: **${summary.capabilities}** · Implementierung: ${Object.entries(summary.implementation).map(([k, v]) => `${k} ${v}`).join(', ')}`, `- Verifikation (aus Gruppenergebnissen): ${Object.entries(byV).map(([k, v]) => `${k} ${v}`).join(', ')}`, `- Nachweisarten (Capabilities mit …): Unit/Integration ${summary.evidence.unit_integration}, Replay ${summary.evidence.replay}, Browser ${summary.evidence.browser}, Live 0`, `- Findings: ${summary.findings.total} (offen ${summary.findings.open}, behoben ${summary.findings.fixed})`, '',
  '## Testgruppen', '', '| Gruppe | Status | PASS | FAIL | SKIP | BLOCKED | Lauf-ID | Hinweis |', '|---|---|---|---|---|---|---|---|', ...groupRows.map((g) => `| ${g.name} (\`${g.id}\`) | ${g.status}${g.status !== g.recordedStatus && g.recordedStatus ? ` (war ${g.recordedStatus})` : ''} | ${g.pass ?? '–'} | ${g.fail ?? '–'} | ${g.skip ?? '–'} | ${g.blocked ?? '–'} | ${g.runId ? g.runId.slice(0, 8) : '–'} | ${esc(g.reasons.join('; ').slice(0, 120))} |`), '',
  'Hinweis: „Full Regression“ und „Production Replay“ überlappen thematische Gruppen; ihre Zähler dürfen **nicht** mit den Gruppenzählern addiert werden.', '',
  ...(summary.chains.length ? ['## Regelketten (Replay)', '', '| Kette | Status | PASS | FAIL | blockierte Prüfungen |', '|---|---|---|---|---|', ...summary.chains.map((c) => `| ${c.chain} ${c.name} | ${c.status} | ${c.pass} | ${c.fail} | ${c.blockedChecks ?? '–'} |`), ''] : []),
  '## Capabilities', '', '| Capability | Implementierung | Verifikation | Nachweis | offene Findings |', '|---|---|---|---|---|', ...rows.map((r) => `| ${esc(r.id)} | ${r.implementation} | ${r.verification}${r.untestedReason ? ' (' + esc(r.untestedReason.slice(0, 50)) + ')' : ''} | ${Object.entries(r.evidenceClasses).filter(([, v]) => v).map(([k]) => k).join(', ') || '–'} | ${r.openFindings.join(', ') || '–'} |`), ''];
writeFileSync(join(A, 'capability-matrix.md'), md.join('\n'));
if (process.argv.includes('--docs')) writeFileSync(join(ROOT, 'docs/CAPABILITY-MATRIX.md'), md.join('\n'));
console.log(`Matrix: ${rows.length} Capabilities; Verifikation ${JSON.stringify(byV)}`);
