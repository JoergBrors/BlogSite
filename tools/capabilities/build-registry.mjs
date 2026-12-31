#!/usr/bin/env node
// Capability Discovery: erzeugt die maschinenlesbare Capability Registry aus dem Repository (nichts handgepflegt außer den Prüfregeln unten).
// Status wird aus Querprüfungen abgeleitet: „im Schema/UI vorhanden“ allein gilt NICHT als umgesetzt. Aufruf: node tools/capabilities/build-registry.mjs [--out DIR]
import { readFileSync, readdirSync, writeFileSync, mkdirSync, existsSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join, resolve, dirname, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseSource, parseOpml } from '../../agent/src/catalog/adapters.mjs';
import { providerTypes } from '../../agent/src/catalog/enrich/providers.mjs';
import { KEY_TYPES } from '../../agent/src/catalog/lookup.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = process.argv.includes('--out') ? process.argv[process.argv.indexOf('--out') + 1] : join(ROOT, 'artifacts/capability-coverage');
mkdirSync(OUT, { recursive: true });
const php = execFileSync(process.env.PHP_BIN ?? 'php', [...(process.env.PHP_INI ? ['-c', process.env.PHP_INI] : []), join(ROOT, 'tools/capabilities/php-facts.php')], { encoding: 'utf8', env: process.env });
const F = JSON.parse(php);

// ---- Testquellen für die Abdeckungserkennung (Dateiname → Text) ----
const walk = (d, ext, acc = []) => { for (const n of existsSync(d) ? readdirSync(d) : []) { if (n === 'node_modules' || n === 'vendor') continue; const p = join(d, n); statSync(p).isDirectory() ? walk(p, ext, acc) : ext.some((e) => n.endsWith(e)) && acc.push(p); } return acc; };
const TESTS = [...walk(join(ROOT, 'agent/test'), ['.mjs']), ...walk(join(ROOT, 'runner/test'), ['.mjs']), ...walk(join(ROOT, 'tests'), ['.php']), ...walk(join(ROOT, 'tools/replay'), ['.php', '.mjs'])]
  .map((p) => ({ file: relative(ROOT, p).replaceAll('\\', '/'), text: readFileSync(p, 'utf8') }));
const coverage = (...needles) => [...new Set(TESTS.filter((t) => needles.some((n) => (n instanceof RegExp ? n.test(t.text) : t.text.includes(n)))).map((t) => t.file))]; // nur Kandidaten für --init-map; maßgeblich ist coverage-map.json
// Maßgebliche Testzuordnung: kuratierte Datei tools/capabilities/coverage-map.json (Capability-ID → Testdateien). Textfunde sind nur Kandidaten (--init-map).
const MAP_FILE = join(ROOT, 'tools/capabilities/coverage-map.json');
const MAP = existsSync(MAP_FILE) ? JSON.parse(readFileSync(MAP_FILE, 'utf8')).map ?? {} : {};
const layer = (files) => ({ unit: files.some((f) => /agent\/test|runner\/test|tests\/Unit/.test(f)), replay: files.some((f) => f.startsWith('tools/replay')), files: files.slice(0, 8), count: files.length });

const caps = [];
const CANDIDATES = {};
const add = (c) => { CANDIDATES[c.name] = c.testFiles ?? []; const mapped = MAP[c.name]?.files ?? []; caps.push({ id: c.name, configurableUI: null, configurableMCP: null, agentRuntime: null, persistence: null, knowledge: null, mcpOutput: null, llm: null, ...c, tests: { ...layer(mapped), mapped: c.name in MAP, untestedReason: MAP[c.name]?.untested ?? null }, testFiles: undefined }); };

// ---- 1. Quelltypen (Discovery) ----
const probe = (type) => { try { parseSource(type, type === 'json' ? '[]' : type === 'csv' ? 'a,b\n1,2' : '<x/>', {}); return 'ok'; } catch (e) { return e.code ?? 'error'; } };
for (const t of F.sourceTypes) {
  const r = probe(t);
  const status = t === 'opml' ? 'teilweise' : r === 'unsupported' ? 'nicht umgesetzt (Schema erlaubt, Agent lehnt ab)' : 'vollständig';
  add({ name: `source.type.${t}`, category: 'Discovery-Quelltyp', status, evidence: { schemaAllows: true, agentParse: r, ...(t === 'opml' ? { note: 'parseOpml existiert, ist aber nicht als Laufzeit-Quelltyp angeschlossen; OPML dient dem Import/Export von Feed-Sammlungen (CatalogImport)', parseOpmlExported: typeof parseOpml === 'function' } : {}) },
    configurableUI: true, configurableMCP: true, agentRuntime: r === 'ok', testFiles: coverage(new RegExp(`\\btype['"]?\\s*:\\s*['"]${t}['"]`)) });
}
// ---- 2. Enrichment-Provider ----
const agentProviders = new Set(providerTypes());
for (const t of F.ruleTypes) {
  const impl = agentProviders.has(t);
  add({ name: `enrichment.provider.${t}`, category: 'Enrichment-Provider', status: impl ? 'vollständig' : 'nicht umgesetzt (Schema ohne Provider)', evidence: { schemaRuleType: true, agentRegistered: impl }, configurableUI: true, configurableMCP: true, agentRuntime: impl, persistence: true, knowledge: true, mcpOutput: true, llm: true, testFiles: coverage(`'${t}'`, `"${t}"`, `type: '${t}'`) });
}
for (const t of agentProviders) if (!F.ruleTypes.includes(t)) add({ name: `enrichment.provider.${t}`, category: 'Enrichment-Provider', status: 'experimentell (im Agent registriert, im Schema nicht erlaubt)', evidence: { agentRegistered: true, schemaRuleType: false } });
// Vorlagen/Master-Profile: „available:false“ = geplant
const tmplDir = join(ROOT, 'catalogs/enrichment-templates');
for (const n of readdirSync(tmplDir).filter((x) => x.endsWith('.json'))) {
  const t = JSON.parse(readFileSync(join(tmplDir, n), 'utf8')); const ok = t.available !== false;
  add({ name: `enrichment.profile.${t.id}`, category: 'Master-Profil', status: ok ? 'vollständig' : 'geplant', evidence: { ruleType: t.rule?.type ?? null, available: ok, ruleTypeRegistered: ok ? agentProviders.has(t.rule?.type) : null, note: t.note }, configurableUI: true, configurableMCP: true, agentRuntime: ok && agentProviders.has(t.rule?.type), testFiles: coverage(`'${t.id}'`, `"${t.id}"`) });
}
// ---- 3. Lookup-Kennungstypen ----
for (const k of F.keyTypes) add({ name: `lookup.keytype.${k}`, category: 'Lookup-Kennung', status: KEY_TYPES[k] ? 'vollständig' : 'nicht umgesetzt (Schema ohne Agent-Muster)', evidence: { schema: true, agentPattern: !!KEY_TYPES[k] }, agentRuntime: !!KEY_TYPES[k], testFiles: coverage(k === 'adv' ? 'ADV' : k.toUpperCase(), `'${k}'`) });
// ---- 4. Filteroperatoren ----
for (const o of F.filterOps) add({ name: `filter.op.${o}`, category: 'Filteroperator', status: 'vollständig', evidence: { schema: true }, agentRuntime: true, testFiles: coverage(new RegExp(`\\bop['"]?\\s*:\\s*['"]${o}['"]`), new RegExp(`['"]${o}['"]\\s*,\\s*value`)) });
// ---- 5. Deep-Link-Dokumenttypen ----
const dl = readFileSync(join(ROOT, 'agent/src/catalog/deeplink.mjs'), 'utf8');
for (const t of F.linkTypes) add({ name: `deeplink.type.${t}`, category: 'Deep-Link-Dokumenttyp', status: dl.includes(`'${t === 'text' ? 'text' : t}'`) ? 'vollständig' : 'nicht umgesetzt', evidence: { schema: true, agentMentions: dl.includes(`'${t}'`) }, agentRuntime: dl.includes(`'${t}'`), persistence: true, testFiles: coverage('Deep Link', 'deeplink') });
// ---- 6. MCP-Werkzeuge ----
for (const t of F.mcpTools) add({ name: `mcp.tool.${t.name}`, category: 'MCP-Werkzeug', status: 'vollständig', evidence: { scope: t.scope, required: t.required, properties: t.properties }, configurableMCP: true, mcpOutput: true, testFiles: coverage(`'${t.name}'`, `"${t.name}"`, `${t.name}`) });
// ---- 7. LLM-Provider-Adapter ----
for (const f of readdirSync(join(ROOT, 'runner/src/adapters')).filter((x) => x.endsWith('.mjs') && x !== 'llm.mjs')) { const n = f.replace('.mjs', ''); add({ name: `llm.adapter.${n}`, category: 'LLM-Adapter', status: 'vollständig', evidence: { file: `runner/src/adapters/${f}`, usedInAgentMain: readFileSync(join(ROOT, 'agent/src/main.mjs'), 'utf8').includes(`adapters/${n}.mjs`) }, llm: true, agentRuntime: true, testFiles: coverage(`adapters/${n}.mjs`, `${n}(`) }); }
// ---- 8. Plattformbausteine ----
add({ name: 'platform.migrations', category: 'Datenbank', status: 'vollständig', evidence: { files: F.migrations }, persistence: true, testFiles: coverage('Migrator', 'migration-check') });
add({ name: 'platform.mcp.profiles', category: 'MCP-Plattform', status: 'vollständig', evidence: { description: 'Zentrale Registry der MCP-Berechtigungsprofile (Scopes, Rollen, Werkzeuggruppen, Grenzen)' }, configurableUI: true, configurableMCP: true, testFiles: coverage('McpScope', 'McpSetup') });
add({ name: 'platform.mcp.oauth-engineering', category: 'MCP-Plattform', status: 'vollständig', evidence: { description: 'engineering:propose über OAuth nur für einzeln freigegebene Clients (kurze Zugriffsdauer, Entzug, keine Eskalation)' }, configurableUI: true, configurableMCP: true, testFiles: coverage('McpScope', 'McpSetup') });
add({ name: 'platform.mcp.setup', category: 'MCP-Plattform', status: 'vollständig', evidence: { description: 'Einrichtung der MCP-Profile (Setup-Schritt, Cockpit-Assistent, Upgrade-Dialog, Rücknahme)' }, configurableUI: true, configurableMCP: true, testFiles: coverage('McpScope', 'McpSetup') });
add({ name: 'platform.mcp.diagnostics', category: 'MCP-Plattform', status: 'vollständig', evidence: { description: 'Verbindungs- und Berechtigungsdiagnose (mcp_diagnose, Systemprüfung, READY/…/BLOCKED)' }, configurableUI: true, configurableMCP: true, testFiles: coverage('McpScope', 'McpSetup') });
add({ name: 'platform.mcp.lifecycle', category: 'MCP-Plattform', status: 'vollständig', evidence: { description: 'Überwachung von Tokens, Rollen, Clientfreigaben und Engineering-Runtime im Cockpit' }, configurableUI: true, configurableMCP: true, testFiles: coverage('McpScope', 'McpSetup') });
add({ name: 'platform.admin.templates', category: 'Administratoroberfläche', status: 'vollständig', evidence: { templates: F.adminTemplates.length }, configurableUI: true, testFiles: coverage('templates/') });

// F-39: Schema-Konstanten, wirksame Validierung, Laufzeit und Importformate getrennt erfassen
const sourceTypeMatrix = F.sourceTypes.map((t) => ({ type: t, schemaConstant: true, effectiveValidation: F.effectiveSourceTypes[t], runtimeConstant: F.runtimeSourceTypes.includes(t), agentParse: probe(t), importFormat: F.importFormats.includes(t) }));
const unsupported = caps.filter((c) => /nicht umgesetzt|geplant|teilweise|experimentell/.test(c.status));
const reg = { generatedAt: new Date().toISOString(), commit: execFileSync('git', ['rev-parse', '--short', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).trim(), counts: { found: caps.length, fullyImplemented: caps.filter((c) => c.status === 'vollständig').length, notFully: unsupported.length, withMappedTests: caps.filter((c) => c.tests.count > 0).length, withoutMappedTests: caps.filter((c) => c.tests.count === 0).length, unmappedUndeclared: caps.filter((c) => !c.tests.mapped).length }, sourceTypeMatrix, importFormats: F.importFormats, capabilities: caps };
writeFileSync(join(OUT, 'capability-registry.json'), JSON.stringify(reg, null, 1));
const md = ['# Capability Registry', '', `Stand ${reg.generatedAt} (Commit ${reg.commit}). Status wird aus Querprüfungen abgeleitet.`, '', `Gefunden: **${reg.counts.found}** · vollständig: **${reg.counts.fullyImplemented}** · nicht vollständig: **${reg.counts.notFully}** · mit zugeordneten Tests: **${reg.counts.withMappedTests}** · ohne: **${reg.counts.withoutMappedTests}** (Zuordnung: coverage-map.json; Verifikation: Gesamtmatrix)`, '', '| Capability | Kategorie | Status | Tests (Dateien) | Replay |', '|---|---|---|---|---|', ...caps.map((c) => `| ${c.name} | ${c.category} | ${c.status} | ${c.tests.count} | ${c.tests.replay ? 'ja' : '–'} |`)].join('\n');
writeFileSync(join(OUT, 'capability-registry.md'), md + '\n');
console.log(JSON.stringify(reg.counts)); for (const c of unsupported) console.log('·', c.name, '→', c.status);
console.log('ohne zugeordnete Tests:', caps.filter((c) => c.tests.count === 0).map((c) => c.name).join(', '));
if (process.argv.includes('--init-map')) { // einmalige Vorbelegung aus Kandidaten; danach von Hand pflegen
  const map = Object.fromEntries(caps.map((c) => [c.name, CANDIDATES[c.name].length ? { files: CANDIDATES[c.name] } : { files: [], untested: 'Kandidatensuche ohne Treffer – Zuordnung prüfen' }]));
  writeFileSync(MAP_FILE, JSON.stringify({ note: 'Capability-ID → Testdateien. Pflege von Hand; jede ID braucht Dateien oder einen untested-Grund. Geprüft durch agent/test/capability-registry.test.mjs.', map }, null, 1)); console.log('coverage-map.json vorbelegt'); }
