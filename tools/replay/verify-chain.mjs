// Stufen 10–12 (Teil): KnowledgeQuery-Ausgabe (aus verify-keycloak.php) -> buildContext (legacy und compact) -> prüft erwartete Werte aus den Original-Fixtures.
import { readFileSync } from 'node:fs';
import { buildContext } from '../../agent/src/research/context.mjs';
const A = 'artifacts/blogsite-production-replay/';
const v = JSON.parse(readFileSync(A + 'verify-keycloak.json', 'utf8')); const exp = JSON.parse(readFileSync(A + 'fixtures/expected-values.json', 'utf8')).keycloak;
const items = v._knowledge.items; const rows = [];
for (const [cve, e] of Object.entries(exp)) {
  const it = items.filter((i) => JSON.stringify(i).includes(cve));
  for (const format of ['legacy', 'compact']) {
    const text = buildContext(it, { format }).text;
    const cvss = e.cvss[0].score; const epss = e.epss.value.replace(/0+$/, '');
    const checks = { itemFound: it.length > 0, cve: text.includes(cve), cvss: new RegExp(`cvss\\D{0,3}${String(cvss).replace('.', '\\.')}`, 'i').test(text) || text.includes(String(cvss)), epss: text.includes(epss) || text.includes(Number(e.epss.value).toString()), epssDate: text.includes(e.epss.date), rhSeverity: text.toLowerCase().includes(e.redhatSeverity.toLowerCase()), provenance: /nvd|redhat|cveorg|first/i.test(text) };
    rows.push({ id: cve, format, items: it.length, ...checks });
  }
}
console.table(rows); writeFileSyncSafe();
function writeFileSyncSafe() { import('node:fs').then((fs) => fs.writeFileSync(A + 'chain-keycloak.json', JSON.stringify(rows, null, 1))); }
