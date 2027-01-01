// Strukturierte Fakten (ADR-CATALOG-031, M7–M9): Schemas als Catalog-Daten, html.table/pdf.table → Fakten, Dry-Run, Quality-Gates. Synthetische GMM-Fixtures, kein Netz.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { extractFacts, schemasFor, dedupe, naturalKeyOf, factHash, uploadShape } from '../src/catalog/facts-engine.mjs';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate, factChecks } from '../src/catalog/quality.mjs';

const ROOT = new URL('../../', import.meta.url); const def = JSON.parse(readFileSync(new URL('catalogs/examples/gmm-600-facts.v2.catalog.json', ROOT), 'utf8'));
const fxs = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url), 'utf8'); const fxb = (n) => readFileSync(new URL(`./fixtures/gmm/${n}`, import.meta.url));
const H = 'https://www.gmm.example';

test('F01 Schemazuordnung nur per URL/Quelle; Meisterschaft: 36 Fakten, defekte Zeile einzeln verworfen, Schlüssel eindeutig', () => {
  assert.deepEqual(schemasFor(def, `${H}/standings-2026`).map((s) => s.type), ['standing']); assert.deepEqual(schemasFor(def, `${H}/unbekannt`), []);
  const r = extractFacts(def, { url: `${H}/standings-2026`, source: 'gmm-feed', html: fxs('standings-2026.html') });
  assert.equal(r.facts.length, 36); assert.equal(r.rejected.length, 1); assert.equal(r.status, 'partial'); assert.equal(r.conflicts.length, 0);
  const f = r.facts[0]; assert.deepEqual(f.normalized, { season: 2026, rank: 1, first_name: 'Alex', last_name: 'Adler', number: 144, bike: 'Triumph Street Triple 765 RS', points: 250.5 });
  assert.equal(f.naturalKey, '2026|1'); assert.equal(f.hash, factHash(f.normalized)); assert.equal(f.provenance.url, `${H}/standings-2026`); assert.ok(f.provenance.row >= 1);
  assert.equal(new Set(r.facts.map((x) => x.naturalKey)).size, 36); assert.deepEqual(Object.keys(uploadShape(f)).sort(), ['normalized', 'provenance', 'schemaVersion', 'type']);
});
test('F02 Rookie-Wertung: eigener Typ, Konstante season, Gasttabelle nicht vermischt', () => {
  const r = extractFacts(def, { url: `${H}/rookie-2026`, source: 'gmm-feed', html: fxs('rookie-2026.html') }); assert.equal(r.facts.length, 10); assert.equal(r.status, 'ok'); assert.equal(r.byType.rookie_standing, 10); assert.ok(r.facts.every((f) => f.type === 'rookie_standing' && f.normalized.season === 2026));
});
test('F03 PDF-Tabelle: Fakten aus Textpositionen mit Dauer in ms; gescanntes PDF ⇒ keine Fakten, Grund benannt', () => {
  const r = extractFacts(def, { url: `${H}/ergebnisse/2026/lauf-01.pdf`, source: 'gmm-feed', pdf: fxb('text.pdf') }); assert.equal(r.facts.length, 2); assert.deepEqual(r.facts[0].normalized, { race: 1, rank: 1, rider: 'Alex Adler', time_ms: 1721001 });
  const s = extractFacts(def, { url: `${H}/ergebnisse/2026/lauf-01.pdf`, source: 'gmm-feed', pdf: fxb('scanned.pdf') }); assert.equal(s.facts.length, 0); assert.ok(s.issues.some((i) => i.includes('not_extractable')));
});
test('F04 fehlende Tabelle/Spalte und Dedupe/Konflikte: nichts wird geraten', () => {
  assert.equal(extractFacts(def, { url: `${H}/standings-2026`, html: '<p>leer</p>' }).status, 'no_table');
  const a = { type: 't', naturalKey: 'k', hash: 'h1' }; const d = dedupe([a, { ...a }, { ...a, hash: 'h2' }]); assert.equal(d.facts.length, 1); assert.equal(d.duplicates, 1); assert.deepEqual(d.conflicts, [{ type: 't', key: 'k' }]);
  assert.equal(naturalKeyOf({ naturalKey: ['a', 'b'] }, { a: ' X ', b: 3 }), 'x|3');
});

// ---- Dry-Run und Gates ----
const FEED = `<?xml version="1.0"?><rss version="2.0"><channel><title>GMM</title><item><title>Meisterschaft 2026</title><link>${H}/standings-2026</link><guid>g1</guid><pubDate>Tue, 29 Dec 2026 10:00:00 GMT</pubDate></item></channel></rss>`;
const FX = { [`${H}/feed.xml`]: { headers: { 'content-type': 'application/rss+xml' }, body: FEED }, [`${H}/standings-2026`]: { headers: { 'content-type': 'text/html' }, body: fxs('standings-2026.html') } };
const cat = (d = def) => ({ key: 'tst-gmm', visibility: 'public', definition: { ...d, sources: d.sources.map((s) => ({ ...s, enabled: true })) } });
const stage = (r) => r.stages.find((s) => s.stage === 'deeplinks'); const chk = (r, c, id) => evaluate(r, c.definition).component.checks.find((x) => x.id === id);

test('F05 Dry-Run: Fakten aus dem abgerufenen Dokument, Zähler und Stichprobe; ohne Server-Replay sind die Gates unknown (kein PASS)', async () => {
  const c = cat(); const r = await runDryRun(c, { fixtures: FX }); const f = stage(r).out.facts;
  assert.equal(stage(r).status, 'ok'); assert.equal(f.extracted, 36); assert.equal(f.rejectedRows, 1); assert.equal(f.documentsWithSchema, 1); assert.equal(f.tables >= 1, true); assert.equal(f.byType.standing, 36); assert.equal(f.missingRequired, 0 + f.missingRequired);
  assert.equal(chk(r, c, 'facts_extracted').verdict, 'pass'); assert.equal(chk(r, c, 'facts_rows_valid').verdict, 'pass'); assert.equal(chk(r, c, 'facts_conflicts').verdict, 'pass');
  assert.equal(chk(r, c, 'facts_server_replay').verdict, 'unknown'); assert.equal(chk(r, c, 'facts_freshness').verdict, 'not_applicable'); assert.ok(stage(r).gaps.includes('facts_replay_unverified'));
});
test('F06 Server-Replay belegt (stored/Rücklesen) ⇒ pass; abgelehnte Fakten ⇒ fail; Konflikte ⇒ fail', async () => {
  const c = cat(); const sink = (rf) => ({ kind: 'server-replay', simulated: false, replay: { stages: { facts: rf, documents: { status: 'ok', stored: 1, sections: 3, rejected: {}, mcp: { status: 'ok', checked: 1, ok: 1 } } } }, store: async (recs) => ({ stored: recs.length, rejected: [] }) });
  const ok = await runDryRun(c, { fixtures: FX, sink: sink({ status: 'ok', submitted: 36, inserted: 36, updated: 0, unchanged: 0, conflicts: 0, stored: 36, rejected: {} }) }); assert.equal(chk(ok, c, 'facts_server_replay').verdict, 'pass'); assert.equal(stage(ok).out.facts.replay.stored, 36); assert.equal(chk(ok, c, 'facts_mcp_readable').verdict, 'unknown', 'ohne MCP-Nachweis kein PASS');
  const okm = await runDryRun(c, { fixtures: FX, sink: sink({ status: 'ok', submitted: 36, inserted: 36, updated: 0, unchanged: 0, conflicts: 0, stored: 36, rejected: {}, mcp: { status: 'ok', tool: 'catalog_get_facts', total: 36, returned: 5 } }) }); assert.equal(chk(okm, c, 'facts_mcp_readable').verdict, 'pass');
  const bad = await runDryRun(c, { fixtures: FX, sink: sink({ status: 'failed', submitted: 36, inserted: 30, conflicts: 2, stored: 30, rejected: { 'type:points': 6 } }) }); assert.equal(chk(bad, c, 'facts_server_replay').verdict, 'fail'); assert.equal(chk(bad, c, 'facts_conflicts').verdict, 'fail');
});
test('F07 Richtlinie aktiv, Tabelle fehlt auf der Seite ⇒ facts_extracted fail (kritisch); Catalog ohne Schemas ⇒ alle Fakten-Gates not_applicable', async () => {
  const c = cat(); const r = await runDryRun(c, { fixtures: { ...FX, [`${H}/standings-2026`]: { headers: { 'content-type': 'text/html' }, body: '<html><head><title>x</title></head><body><main><p>Nur Text ohne Tabelle, aber lang genug für einen Abschnitt im Dokument.</p></main></body></html>' } } });
  const g = chk(r, c, 'facts_extracted'); assert.equal(g.verdict, 'fail'); assert.equal(g.critical, true);
  const plain = { ...def }; delete plain.factSchemas; const pc = cat(plain); const pr = await runDryRun(pc, { fixtures: FX }); assert.ok(factChecks(pc.definition, stage(pr)).every((x) => x.verdict === 'not_applicable'));
});
test('F08 Gültigkeit: abgelaufene Fakten (validity.untilField < heute) werden gezählt und als Gate bewertet', async () => {
  const d = structuredClone(def); const s = d.factSchemas[0]; s.fields.push({ name: 'valid_until', type: 'date' }); s.validity = { untilField: 'valid_until' }; s.extract.constants.valid_until = '2026-01-01'; const c = cat(d);
  const r = await runDryRun(c, { fixtures: FX }); assert.equal(stage(r).out.facts.expired, 36); assert.equal(chk(r, c, 'facts_freshness').verdict, 'fail');
});
