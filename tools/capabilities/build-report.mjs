// Abnahmebericht (JSON + Markdown): nur lesend, kein Netz. Quellen: capability-matrix.json (Verifikation je Capability),
// test-results.json (Gruppen mit Provenance), findings.json (Register). Full Regression und Replay werden getrennt ausgewiesen (nie summiert).
import { readFileSync, writeFileSync } from 'node:fs';
import { execSync } from 'node:child_process';
import { provenanceNow } from './provenance.mjs';
import { freshness } from './evaluate.mjs';
const D = 'artifacts/capability-coverage/';
const rd = (f) => JSON.parse(readFileSync(D + f, 'utf8'));
const m = rd('capability-matrix.json'), t = rd('test-results.json');
const FIND = JSON.parse(readFileSync('tools/capabilities/findings.json', 'utf8')).findings;
const now = provenanceNow();
const groups = m.summary.groups.map((g) => ({ id: g.id, name: g.name, status: g.status, recorded: g.recordedStatus, pass: g.pass, fail: g.fail, skip: g.skip, blocked: g.blocked, reasons: g.reasons, runId: g.runId, commit: g.commit, workingTree: g.workingTree, fixtureVersion: g.fixtureVersion }));
const partial = groups.filter((g) => !['full', 'replay', 'e2e', 'evaluation'].includes(g.id));
const sep = (id) => groups.find((g) => g.id === id) ?? null;
const bySt = (a) => a.reduce((r, g) => ((r[g.status] = (r[g.status] || 0) + 1), r), {});
const out = {
  generated: new Date().toISOString(), runId: t.runId, current: now,
  commit: execSync('git rev-parse HEAD').toString().trim(),
  capabilities: m.summary.capabilities, implementation: m.summary.implementation, verification: m.summary.verification, evidence: m.summary.evidence,
  groups, groupStatus: bySt(groups),
  fullRegression: sep('full'), productionReplay: sep('replay'), localE2E: sep('e2e'),
  note: 'Full Regression und Production Replay überlappen sich und werden nie summiert.',
  findings: { total: FIND.length, open: FIND.filter((f) => f.status === 'open').length, fixed: FIND.filter((f) => f.status === 'fixed').length, byPriorityOpen: FIND.filter((f) => f.status === 'open').reduce((r, f) => ((r[f.priority] = (r[f.priority] || 0) + 1), r), {}), open: FIND.filter((f) => f.status === 'open').map(({ id, title, priority, decision }) => ({ id, title, priority, decision })) },
  notPassed: groups.filter((g) => g.status !== 'PASS').map((g) => `${g.id}: ${g.status}`),
  limits: ['Keine Live-Integration getestet (keine echten Provider-, MCP-Client-, OAuth-Läufe)', 'Cloud/Staging BLOCKED (Voraussetzungen fehlen)', 'Local E2E (Playwright) wird nie automatisch gestartet: MANUAL/BLOCKED zählt nicht als bestanden', 'Registry-Zuordnung kuratiert (coverage-map.json); Verifikation nur aus frischen Gruppenläufen'],
};
// Engineering (ADR-CATALOG-030): Statuswerte getrennt; SIMULATED zählt nie als bestanden (Stufen der Dry-Runs mit Speicher-Senke)
const opt = (f) => { try { return rd(f); } catch { return null; } };
const eAcc = opt('engineering-acceptance.json'), eMcp = opt('mcp-engineering-e2e.json'), eUi = opt('freigaben-e2e.json');
const eg = ['engineering', 'engineering-e2e'].map((id) => sep(id)).filter(Boolean);
const simStages = (eAcc?.results ?? []).reduce((n, r) => n + Object.values(r.stages ?? {}).filter((x) => x === 'simulated').length, 0);
const stageTotals = (eAcc?.results ?? []).reduce((a, r) => { for (const v of Object.values(r.stages ?? {})) a[v] = (a[v] || 0) + 1; return a; }, {});
const ms = sep('mcp-scope'); const mcpScopeE2E = opt('mcp-scope-e2e.json');
out.mcpScope = ms ? { status: ms.status, pass: ms.pass, fail: ms.fail, skip: ms.skip, blocked: ms.blocked, commit: ms.commit, browserE2E: mcpScopeE2E ? { checks: mcpScopeE2E.checks.length, pass: mcpScopeE2E.checks.filter((c) => c.status === 'PASS').length, synthetic: true, live: false } : null, note: 'Profile, OAuth-Freigabe, Setup, Diagnose und Cockpit gegen eine lokale Dev-Datenbank und einen eigenen PHP-Server; kein echter MCP-Client (Claude/ChatGPT), kein echtes Entra-Tenant, kein Live-Deployment.' } : null;
out.engineering = {
  groups: eg.map((g) => ({ id: g.id, status: g.status, pass: g.pass, fail: g.fail, skip: g.skip, blocked: g.blocked, commit: g.commit })),
  states: { PASS: eg.reduce((n, g) => n + (g.pass ?? 0), 0), FAIL: eg.reduce((n, g) => n + (g.fail ?? 0), 0), BLOCKED: eg.reduce((n, g) => n + (g.blocked ?? 0), 0), SKIP: eg.reduce((n, g) => n + (g.skip ?? 0), 0), MANUAL: groups.filter((g) => g.id === 'e2e' && g.status === 'MANUAL').length, STALE: eg.filter((g) => g.status === 'STALE').length, SIMULATED: simStages },
  acceptanceCases: (eAcc?.results ?? []).map((r) => ({ case: r.case, status: r.status, verdict: r.verdict, synthetic: true, simulatedStages: Object.entries(r.stages ?? {}).filter(([, v]) => v === 'simulated').map(([k]) => k) })),
  dryRunStageTotals: stageTotals, mcpTransportE2E: eMcp ? { synthetic: eMcp.synthetic, live: eMcp.live, checks: eMcp.checks.length, failed: eMcp.checks.filter((c) => c.status !== 'PASS').length } : null,
  cockpitBrowserE2E: eUi ? { synthetic: eUi.synthetic, live: eUi.live, browser: eUi.browser, checks: eUi.checks.length, failed: eUi.checks.filter((c) => c.status !== 'PASS').length } : null,
  note: 'Alle Engineering-Daten sind synthetisch (keine Live-Abrufe). Stufen persistence/knowledge/mcp sind im Agent-Dry-Run mit Speicher-Senke SIMULATED; der reale Server-Replay (EngineeringReplayTest) belegt sie gegen den echten Server-Code mit Rollback.',
};
const acc = out.notPassed.length === 0 && !out.findings.open ? 'ABNAHME' : (groups.some((g) => g.status === 'FAIL') ? 'NICHT ABNAHMEFÄHIG (FAIL)' : 'BEDINGT: nicht ausgeführte/blockierte Nachweise und offene Findings bleiben');
out.recommendation = acc;
writeFileSync(D + 'final-report.json', JSON.stringify(out, null, 2));
const row = (g) => `| ${g.name} | ${g.status} | ${g.pass ?? '–'} | ${g.fail ?? '–'} | ${g.skip ?? '–'} | ${g.blocked ?? '–'} | ${(g.commit ?? '–').slice(0, 9)} | ${g.workingTree ?? '–'} |`;
const md = ['# Abnahmebericht Capability Coverage', '', `Stand ${out.generated} · Commit \`${out.commit}\` · Arbeitsbaum ${now.workingTree} · Lauf ${out.runId} · Fixtures ${now.fixtureVersion ?? 'unbekannt'}`, '',
  `**Empfehlung:** ${acc}`, '', `- Capabilities: **${out.capabilities}** · Implementierung: ${Object.entries(out.implementation).map(([k, v]) => `${v} ${k}`).join(', ')}`,
  `- Verifikation: ${Object.entries(out.verification).map(([k, v]) => `${v} ${k}`).join(', ')}`,
  `- Evidenzklassen: Unit/Integration ${out.evidence.unit_integration}, Replay ${out.evidence.replay}, Browser ${out.evidence.browser}, Live ${out.evidence.live}`,
  `- Gruppenstatus: ${Object.entries(out.groupStatus).map(([k, v]) => `${v} ${k}`).join(', ')}`, `- ${out.note}`, '',
  '## Gruppen', '', '| Gruppe | Status | PASS | FAIL | SKIP | BLOCKED | Commit | Arbeitsbaum |', '|---|---|---|---|---|---|---|---|', ...groups.map(row), '',
  '## Full Regression (getrennt)', '', out.fullRegression ? row(out.fullRegression) : 'nicht ausgeführt', '', '## Production Replay (getrennt)', '', out.productionReplay ? row(out.productionReplay) : 'nicht ausgeführt', '',
  '## Autonomous Catalog Engineering', '', ...(out.engineering.groups.length ? [`Status: ${Object.entries(out.engineering.states).map(([k, v]) => `${k} ${v}`).join(' · ')}`, '', ...out.engineering.groups.map((g) => `- ${g.id}: ${g.status} (${g.pass} PASS, ${g.fail} FAIL, ${g.skip} SKIP, ${g.blocked} BLOCKED, Commit ${(g.commit ?? '–').slice(0, 9)})`), `- Abnahmefälle (synthetisch): ${out.engineering.acceptanceCases.map((c) => `${c.case}=${c.status}${c.simulatedStages.length ? ' [simuliert: ' + c.simulatedStages.join(',') + ']' : ''}`).join('; ') || 'keine'}`, `- Lokaler MCP-Transport (Auth/Scope): ${out.engineering.mcpTransportE2E ? out.engineering.mcpTransportE2E.checks + ' Prüfungen, ' + out.engineering.mcpTransportE2E.failed + ' fehlgeschlagen' : 'nicht ausgeführt'}`, `- Cockpit im Browser (Playwright/Edge): ${out.engineering.cockpitBrowserE2E ? out.engineering.cockpitBrowserE2E.checks + ' Prüfungen, ' + out.engineering.cockpitBrowserE2E.failed + ' fehlgeschlagen' : 'nicht ausgeführt'}`, `- ${out.engineering.note}`] : ['nicht ausgeführt']), '', '## Findings', '', `Gesamt ${out.findings.total} · behoben ${out.findings.fixed} · offen ${out.findings.open}`, '', ...out.findings.open.map((f) => `- ${f.id} (${f.priority}): ${f.title} – ${f.decision ?? 'Entscheidung offen'}`), '',
  '## MCP Scope Management', '', ...(out.mcpScope ? [`${out.mcpScope.status}: ${out.mcpScope.pass} PASS, ${out.mcpScope.fail} FAIL, ${out.mcpScope.skip} SKIP, ${out.mcpScope.blocked} BLOCKED (Commit ${(out.mcpScope.commit ?? '–').slice(0, 9)})`, out.mcpScope.note] : ['nicht ausgeführt']), '',
  '## Nicht bestanden gezählt', '', ...(out.notPassed.length ? out.notPassed.map((x) => '- ' + x) : ['- keine']), '', '## Grenzen', '', ...out.limits.map((l) => '- ' + l), ''].join('\n');
writeFileSync(D + 'final-report.md', md);
console.log('Bericht:', acc);
