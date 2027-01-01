// Adapter-Registry (ADR-PLATFORM-013): zentrales, per Discovery abfragbares Verzeichnis der tatsächlich vorhandenen Adapter.
// Reuse First: jeder Adapter verweist auf den produktiven Code (run ruft genau diese Funktionen auf, keine eigene HTTP-Implementierung)
// und auf Capability-IDs aus tools/capabilities/coverage-map.json. Nicht unterstützte Funktionen stehen ausdrücklich mit supported:false.
import { readFileSync } from 'node:fs';
import { fetchPolicy } from '../catalog/enrich/policy.mjs';
import { probeSource } from '../catalog/probe.mjs';
import { runSource } from '../catalog/engine.mjs';
import { runDryRun } from '../catalog/dryrun.mjs';
import { evaluate } from '../catalog/quality.mjs';
import { ENGINE_REV } from '../catalog/engineer.mjs';
import { TRANSPORT_REV } from '../gateway/transport.mjs';
import * as htmlTable from '../catalog/adapters/html-table.mjs';
import * as pdfMod from '../catalog/adapters/pdf.mjs';
import { extractHtmlLinks, selectLinks } from '../catalog/deeplink.mjs';

export const TEST_KINDS = Object.freeze(['fixture', 'contract', 'integration', 'live', 'parity', 'regression', 'fault']);
export const REGISTRY_VERSION = 1;

const pkg = (() => { try { return JSON.parse(readFileSync(new URL('../../package.json', import.meta.url), 'utf8')); } catch { return {}; } })();
export const AGENT_VERSION = String(pkg.version ?? '0');
/** Build-Commit nur aus Umgebung/build-info.json (sonst null = unbekannt, nie geraten). */
export const BUILD_COMMIT = (() => { let c = process.env.AGENT_BUILD_COMMIT ?? null; if (!c) { try { c = JSON.parse(readFileSync(new URL('../../build-info.json', import.meta.url), 'utf8')).commit ?? null; } catch { /* nicht vorhanden */ } } return c ? String(c).slice(0, 40) : null; })();

const host = (u) => new URL(u).hostname;
const CT = ['application/json', 'application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml', 'text/csv', 'text/html', 'text/plain'];
const catalogOf = (input) => ({ key: 'adapter-test', visibility: 'public', definition: { schemaVersion: 2, id: 'adapter-test', visibility: 'public', sources: (input.sources ?? []).map((s) => ({ enabled: true, ...s })), ...(input.enrichment ? { enrichment: input.enrichment } : {}) } });

/** @typedef {{fetchImpl:Function, resolve:Function, sleep:Function, now:number}} Ctx */
export const ADAPTERS = [
  { id: 'http.transport', type: 'transport', module: 'gateway/ssrf.mjs + fetch-governor.mjs + transport.mjs', rev: TRANSPORT_REV, supported: true,
    capabilities: ['source.type.json', 'source.type.rss', 'source.type.csv', 'source.type.html'], testKinds: ['fixture', 'contract', 'fault', 'regression', 'parity', 'live'],
    configSchema: { url: 'https-URL', allowedContentTypes: 'string[]', maxBytes: 'integer', timeoutSeconds: 'integer' }, dependencies: [],
    async run({ input }, ctx) { const http = { allowedHosts: [host(input.url)], allowedContentTypes: input.allowedContentTypes ?? CT, maxBytes: input.maxBytes ?? 500_000, timeoutSeconds: input.timeoutSeconds ?? 5, maxRedirects: input.maxRedirects ?? 2 };
      const r = await fetchPolicy(input.url, http, { fetchImpl: ctx.fetchImpl, resolve: ctx.resolve, retries: input.retries ?? 0, sleep: ctx.sleep, purpose: 'probe' });
      return { actual: { code: r.code, status: r.status ?? null, bytes: r.bytes ?? 0, transport: r.transport?.code ?? null, stage: r.transport?.stage ?? null, retryable: r.transport?.retryable ?? null, attempts: r.transport?.attempts ?? r.attempts ?? 1 }, cause: r.transport?.causes ?? [], hint: r.transport?.hint ?? null, measures: { ms: r.ms ?? null, status: r.status ?? null, bytes: r.bytes ?? 0 } }; } },
  { id: 'source.probe', type: 'source', module: 'catalog/probe.mjs', rev: '1', supported: true, capabilities: ['mcp.tool.source_probe', 'source.type.json', 'source.type.rss'], testKinds: ['fixture', 'contract', 'fault', 'parity', 'regression', 'live'],
    configSchema: { url: 'https-URL' }, dependencies: ['http.transport'],
    async run({ input }, ctx) { const r = await probeSource(input.url, { fetchImpl: ctx.fetchImpl, resolve: ctx.resolve }); return { actual: { code: r.code, verdict: r.verdict, runtimeType: r.runtimeType ?? null, itemsPath: r.itemsPath ?? null, status: r.status ?? null }, measures: { ms: r.ms ?? null, status: r.status ?? null } }; } },
  { id: 'source.fetch', type: 'source', module: 'catalog/engine.mjs (runSource)', rev: '1', supported: true, capabilities: ['source.type.json', 'source.type.rss', 'source.type.atom', 'source.type.csv'], testKinds: ['fixture', 'contract', 'fault', 'parity', 'regression', 'live'],
    configSchema: { source: 'Catalog-Quelle (id, type, url, rules)' }, dependencies: ['http.transport'],
    async run({ input }, ctx) { const r = await runSource(input.source, { fetchOpts: { fetchImpl: ctx.fetchImpl, resolve: ctx.resolve }, retries: input.retries ?? 0, sleep: ctx.sleep }); return { actual: { code: r.code, total: r.total, kept: r.records.length, invalid: r.invalid, transport: r.transport?.code ?? null }, cause: r.transport?.causes ?? [], hint: r.transport?.hint ?? null, measures: { ms: r.ms ?? null } }; } },
  { id: 'source.dryrun', type: 'pipeline', module: 'catalog/dryrun.mjs', rev: ENGINE_REV, supported: true, capabilities: ['mcp.tool.engineering_start', 'source.type.json'], testKinds: ['fixture', 'contract', 'fault', 'parity', 'regression', 'live'],
    configSchema: { sources: 'Catalog-Quellen[]', enrichment: 'optional' }, dependencies: ['http.transport', 'source.fetch'],
    async run({ input }, ctx) { const d = await runDryRun(catalogOf(input), { mode: 'live', allowLive: true, fetchImpl: ctx.fetchImpl, resolve: ctx.resolve, limits: { maxRequests: input.maxRequests ?? 50 } }); // derselbe Live-Pfad wie in Produktion, nur mit eingespeistem Transport (kein Netz)
      const s = d.sources ?? []; return { actual: { code: d.code, sources: Object.fromEntries(s.map((x) => [x.id, { code: x.code, kept: x.kept, transport: x.transport?.code ?? null }])), externalRequests: d.usage?.externalRequests ?? null, bytes: d.usage?.bytes ?? 0 }, measures: { requests: d.usage?.externalRequests ?? 0, bytes: d.usage?.bytes ?? 0 } }; } },
  { id: 'quality.engine', type: 'evaluation', module: 'catalog/quality.mjs', rev: ENGINE_REV, supported: true, capabilities: ['mcp.tool.quality_report_get'], testKinds: ['fixture', 'contract', 'regression'],
    configSchema: { sources: 'Catalog-Quellen[]', now: 'ISO-Zeit' }, dependencies: ['source.dryrun'],
    async run({ input }, ctx) { const cat = catalogOf(input); const d = await runDryRun(cat, { mode: 'live', allowLive: true, fetchImpl: ctx.fetchImpl, resolve: ctx.resolve }); const q = evaluate(d, cat.definition, undefined, { now: ctx.now });
      return { actual: { verdict: q.verdict, blocking: q.blocking, failed: q.summary.failed, warned: q.summary.warned, sources: Object.fromEntries(q.sources.map((s) => [s.id, { verdict: s.verdict, causes: [...new Set(s.checks.filter((c) => c.cause).map((c) => c.cause))] }])) }, measures: {} }; } },
  { id: 'enrichment.article_url', type: 'enrichment', module: 'catalog/enrich/providers.mjs', rev: '1', supported: true, runnerBinding: 'planned', capabilities: ['enrichment.provider.article_url'], testKinds: [],
    configSchema: {}, dependencies: ['http.transport'], note: 'Adapter vorhanden und über eigene Testdateien abgedeckt; Runner-Anbindung folgt (keine Suite).' },
  { id: 'enrichment.legacy_lookup', type: 'lookup', module: 'catalog/lookup.mjs', rev: '1', supported: true, runnerBinding: 'planned', capabilities: ['enrichment.provider.legacy_lookup'], testKinds: [], configSchema: {}, dependencies: ['http.transport'], note: 'Runner-Anbindung folgt.' },
  { id: 'llm.providers', type: 'ai_provider', module: 'provider-models.mjs, batch/openai.mjs, azure.mjs', rev: '1', supported: true, runnerBinding: 'planned', capabilities: ['llm.adapter.openai', 'llm.adapter.anthropic', 'llm.adapter.azure'], testKinds: [], configSchema: {}, dependencies: [], costBearing: true, note: 'Kostenpflichtig: nie ohne ausdrückliche Freigabe getestet; keine Suite im Kern.' },
  // ADR-CATALOG-031 (M4–M6): reine Extraktions-Adapter (kein Netz, keine KI); Eingaben als Daten (html, pdfBase64), Ergebnis nur Zähler/Struktur zum Vergleichen
  { id: 'html.table', type: 'extraction', module: 'catalog/adapters/html-table.mjs', rev: htmlTable.VERSION, supported: true, capabilities: ['extract.html_table'], testKinds: ['fixture', 'contract', 'regression'],
    configSchema: { html: 'string', spec: '{select, columns[{name, from, type, required, values}], locale, skipRowIf, maxRows}' }, dependencies: [],
    async run({ input }) { const r = htmlTable.extractTable(String(input.html ?? ''), input.spec ?? { columns: [] }); return { actual: { code: r.status, status: r.status, counts: r.counts, header: r.table?.header ?? [], first: r.rows[0]?.values ?? null, last: r.rows.at(-1)?.values ?? null, rejected: r.rejected.map((x) => ({ row: x.row, reason: x.reason })), issues: r.issues }, measures: { bytes: String(input.html ?? '').length } }; } },
  { id: 'pdf.text', type: 'extraction', module: 'catalog/adapters/pdf.mjs', rev: pdfMod.VERSION, supported: true, capabilities: ['extract.pdf_text'], testKinds: ['fixture', 'contract', 'fault', 'regression'],
    configSchema: { pdfBase64: 'base64', limits: 'optional: maxBytes, maxStreamBytes, maxRunMs' }, dependencies: [], note: 'Eigener Minimal-Parser; gescannte/verschlüsselte PDFs ⇒ eindeutiger Status, kein OCR.',
    async run({ input }) { const b = Buffer.from(String(input.pdfBase64 ?? ''), 'base64'); const r = pdfMod.parsePdf(b, input.limits ?? {}); return { actual: { code: r.status, status: r.status, pages: r.pages.length, title: r.meta.title, firstLine: r.text.split('\n')[0] ?? '', chars: r.text.length, warnings: r.warnings }, measures: { bytes: b.length } }; } },
  { id: 'pdf.table', type: 'extraction', module: 'catalog/adapters/pdf.mjs', rev: pdfMod.VERSION, supported: true, capabilities: ['extract.pdf_table'], testKinds: ['fixture', 'contract', 'regression'],
    configSchema: { pdfBase64: 'base64', headerStart: 'string', page: 'integer' }, dependencies: ['pdf.text'], note: 'Tabellen best effort aus Textpositionen; nicht ausgerichtete Zeilen werden verworfen, nie geraten.',
    async run({ input }) { const b = Buffer.from(String(input.pdfBase64 ?? ''), 'base64'); const p = pdfMod.parsePdf(b); const pg = p.pages[(input.page ?? 1) - 1]; const t = pg ? pdfMod.pdfTable(pg, { headerStart: input.headerStart ?? null }) : { status: p.status, header: [], rows: [], rejected: [] }; return { actual: { code: t.status, status: t.status, header: t.header, rows: t.rows.length, first: t.rows[0] ?? null, rejected: t.rejected.length }, measures: { bytes: b.length } }; } },
  { id: 'reference.links', type: 'extraction', module: 'catalog/deeplink.mjs', rev: '2', supported: true, capabilities: ['extract.reference_links'], testKinds: ['fixture', 'contract', 'regression'],
    configSchema: { html: 'string', pageUrl: 'https-URL', policy: 'Link-Richtlinie' }, dependencies: [],
    async run({ input }) { const c = extractHtmlLinks(String(input.html ?? ''), input.pageUrl); const s = selectLinks(input.policy ?? { enabled: false }, c); return { actual: { code: 'ok', candidates: c.length, eligible: s.eligible.length, first: s.eligible[0] ?? null, skipped: s.skipped }, measures: { bytes: String(input.html ?? '').length } }; } },
  { id: 'document.ocr', type: 'document', module: null, rev: null, supported: false, capabilities: [], testKinds: [], configSchema: {}, dependencies: [], note: 'OCR für gescannte PDFs wird nicht unterstützt (nur deaktivierter Platzhalter; kein Text wird erfunden).' },
];

const dependents = (a) => a.dependencies ?? [];
/** Health je Adapter (statisch, ohne Netz): verfügbar, wenn unterstützt und alle Abhängigkeiten verfügbar sind. */
export function health(id) {
  const a = ADAPTERS.find((x) => x.id === id); if (!a) return { status: 'unknown', reason: 'adapter_unknown' };
  if (!a.supported) return { status: 'unsupported', reason: a.note ?? 'nicht unterstützt' };
  const bad = dependents(a).filter((d) => health(d).status !== 'ready'); if (bad.length) return { status: 'degraded', reason: `Abhängigkeit nicht bereit: ${bad.join(', ')}` };
  return { status: 'ready', runnerBinding: a.runnerBinding ?? 'available' };
}
const publicView = (a) => ({ id: a.id, type: a.type, version: a.rev ?? null, agentVersion: AGENT_VERSION, build: BUILD_COMMIT, module: a.module, supported: a.supported, capabilities: a.capabilities, configSchema: a.configSchema, dependencies: a.dependencies, testKinds: a.testKinds, runnerBinding: a.runnerBinding ?? (a.supported && a.testKinds.length ? 'available' : 'none'), health: health(a.id), ...(a.note ? { note: a.note } : {}), ...(a.costBearing ? { costBearing: true } : {}) });
export const listAdapters = () => ADAPTERS.map(publicView);
export const getAdapter = (id) => { const a = ADAPTERS.find((x) => x.id === id); return a ? publicView(a) : null; };
export const adapterImpl = (id) => ADAPTERS.find((x) => x.id === id) ?? null;
export const runtimeInfo = () => ({ registryVersion: REGISTRY_VERSION, agentVersion: AGENT_VERSION, build: BUILD_COMMIT, engineRev: ENGINE_REV, transportRev: TRANSPORT_REV, node: process.version, testKinds: TEST_KINDS, adapters: ADAPTERS.length, supportedAdapters: ADAPTERS.filter((a) => a.supported).length });

/** Version des Adapters für einen Regel-/Providertyp (`enrichment.<typ>`); unbekannt ⇒ null (nie geraten). Genutzt vom Anreicherungs-Lebenszyklus. */
export const adapterVersionOf = (type) => { const a = ADAPTERS.find((x) => x.id === `enrichment.${type}`); return a?.supported ? (a.rev ?? null) : null; };
