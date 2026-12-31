// Schlussbericht: fasst Registry, Testergebnisse und Findings zusammen (nur lesend, kein Netz).
import { readFileSync, writeFileSync } from 'node:fs';
import { execSync } from 'node:child_process';
const D = 'artifacts/capability-coverage/';
const rd = (f) => JSON.parse(readFileSync(D + f, 'utf8'));
const m = rd('capability-matrix.json'), t = rd('test-results.json');
const doc = readFileSync('docs/CAPABILITIES.md', 'utf8');
const findings = [...doc.matchAll(/^- \*\*(F-\d+) \(([^)]*)\)[:.]?\*\*:?\s*(.*)$/gm)]
  .map((x) => ({ id: x[1], status: x[2].startsWith('behoben') ? 'behoben' : 'offen', note: x[2], text: x[3].slice(0, 200) }));
const groups = Object.values(t.groups).map(({ id, name, status, pass, fail, skip }) => ({ id, name, status, pass, fail, skip }));
const sum = (k) => groups.filter((g) => g.id !== 'full' && g.id !== 'replay').reduce((a, g) => a + (g[k] || 0), 0);
const out = {
  generated: new Date().toISOString(),
  commit: execSync('git rev-parse --short HEAD').toString().trim(),
  capabilities: m.summary.capabilities, byStatus: m.summary.byStatus,
  withTestHit: m.summary.withTestHit, withoutTestHit: m.summary.withoutTestHit, withReplay: m.summary.withReplay,
  groups, groupTestsPass: sum('pass'), groupTestsFail: sum('fail'),
  fullRegression: t.groups.full, replay: t.groups.replay,
  notPassed: groups.filter((g) => !['PASS', 'PASS (mit SKIP)'].includes(g.status)).map((g) => g.id + ': ' + g.status),
  findings,
  limits: ['Keine Live-Integration getestet (keine echten Provider-, MCP-Client-, OAuth-Läufe)', 'Cloud/Staging BLOCKED', 'Local E2E (Playwright) MANUAL', 'Testabdeckung der Registry ist ein Textabgleich', 'Dynamisches Rendering nicht unterstützt', 'Keine Veröffentlichung, kein Deploy, keine Produktivschreibzugriffe'],
};
writeFileSync(D + 'final-report.json', JSON.stringify(out, null, 2));
const md = ['# Schlussbericht Capability Coverage', '', `Stand: ${out.generated} · Commit ${out.commit}`, '',
  `- Capabilities: **${out.capabilities}** (${Object.entries(out.byStatus).map(([k, v]) => `${v} ${k}`).join(', ')})`,
  `- Mit Testtreffer: ${out.withTestHit}, ohne: ${out.withoutTestHit}, mit Replay: ${out.withReplay}`,
  `- Full Regression: ${out.fullRegression.pass} bestanden, ${out.fullRegression.fail} fehlgeschlagen`,
  `- Production Replay: ${out.replay.pass} bestanden, ${out.replay.fail} fehlgeschlagen`,
  `- Nicht bestanden gezählt: ${out.notPassed.join('; ') || 'keine'}`, '', '## Gruppen', '', '| Gruppe | Status | PASS | FAIL | SKIP |', '|---|---|---|---|---|',
  ...groups.map((g) => `| ${g.name} | ${g.status} | ${g.pass} | ${g.fail} | ${g.skip} |`), '', '## Findings (aus docs/CAPABILITIES.md)', '',
  ...findings.map((f) => `- ${f.id} (${f.note})`), '', 'Weitere frühere Findings (u. a. F-01, F-02, F-13, F-14, F-16, F-18, F-21) stehen in den Abschnitten von docs/CAPABILITIES.md.', '',
  '## Grenzen', '', ...out.limits.map((l) => '- ' + l), ''].join('\n');
writeFileSync(D + 'final-report.md', md);
console.log('Bericht:', out.capabilities, 'Capabilities,', findings.length, 'Findings');
