// Kostenmatrix: Aufbau, Quellenbezug, Plausibilität und Schätzung (nur Nachschlagen, keine Netzwerkzugriffe).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadMatrix, findModel, estimateCostUsd } from '../src/pricing.mjs';

const M = loadMatrix();
const nums = (o, path = '') => Object.entries(o ?? {}).flatMap(([k, v]) => (typeof v === 'number' ? [[path + k, v]] : v && typeof v === 'object' && !Array.isArray(v) ? nums(v, path + k + '.') : []));

test('Kopf: Version, Währung, Datum, Haftungshinweis und Methode sind vorhanden', () => {
  assert.equal(M.schemaVersion, 1); assert.equal(M.currency, 'USD'); assert.match(M.retrievedAt, /^\d{4}-\d{2}-\d{2}$/);
  assert.match(M.disclaimer, /keine Rechnung/); assert.match(M.method, /confidence/);
  assert.deepEqual(Object.keys(M.providers).sort(), ['anthropic', 'azure', 'google', 'openai']);
});

test('Quellen: jede Quelle hat https-Adresse; jedes Modell verweist auf eine vorhandene Quelle und hat eine gültige confidence', () => {
  const ids = new Set(M.sources.map((s) => s.id));
  for (const s of M.sources) { assert.match(s.url, /^https:\/\//); assert.match(s.retrievedAt, /^\d{4}-\d{2}-\d{2}$/); }
  for (const [prov, p] of Object.entries(M.providers)) {
    const seen = new Set();
    for (const m of p.models) {
      assert.ok(ids.has(m.source), `${prov}/${m.id}: Quelle ${m.source}`);
      assert.ok(['page', 'summary', 'api'].includes(m.confidence), `${prov}/${m.id}: confidence`);
      assert.ok(!seen.has(m.id), `${prov}/${m.id}: doppelt`); seen.add(m.id);
      assert.ok(m.prices || m.priceText, `${prov}/${m.id}: weder prices noch priceText`);
    }
  }
});

test('Zahlen: alle Preise endlich und nicht negativ; Ausgabe ≥ Eingabe bei Textmodellen; Batch nie teurer als Standard', () => {
  for (const [prov, p] of Object.entries(M.providers)) {
    for (const m of p.models) {
      for (const [k, v] of nums(m.prices)) assert.ok(Number.isFinite(v) && v >= 0, `${prov}/${m.id}: ${k}`);
      const s = m.prices?.standard; const b = m.prices?.batch;
      if (s && Number.isFinite(s.input) && Number.isFinite(s.output) && m.modality !== 'embedding') assert.ok(s.output >= s.input, `${prov}/${m.id}: Ausgabe < Eingabe`);
      if (s && b) assert.ok(b.input <= s.input && b.output <= s.output, `${prov}/${m.id}: Batch teurer als Standard`);
    }
    for (const t of p.tools) assert.ok(t.usd === null || (Number.isFinite(t.usd) && t.usd >= 0), `${prov}/${t.id}`);
  }
});

test('Stichproben gegen die gelesenen Seiten (Schutz vor versehentlicher Änderung)', () => {
  assert.deepEqual(findModel('openai', 'gpt-6.2-sol').prices.standard, { input: 2, output: 10, cachedInput: 0.1 });
  assert.equal(findModel('openai', 'GPT-5.6-SOL').prices.batch.output, 15);
  assert.equal(findModel('anthropic', 'claude-sonnet-5-5').prices.standard.output, 10);
  assert.equal(findModel('anthropic', 'claude-haiku-5-5').prices.longContext.thresholdInputTokens, 100000);
  assert.equal(findModel('google', 'gemini-3.1-pro-preview').prices.standard.output, 12);
  assert.equal(findModel('google', 'gemini-3.8-flash').prices.changes[0].from, '2027-01-01');
  assert.equal(findModel('azure', 'gpt-5.6-sol').prices.standard.output, 20); // weicht von OpenAI direkt (30) ab
  assert.equal(M.providers.openai.tools.find((t) => t.id === 'web_search').usd, 10);
  assert.equal(M.providers.anthropic.tools.find((t) => t.id === 'web_search').usd, 10);
  assert.equal(M.providers.google.tools.find((t) => t.id === 'grounding_search_gemini_3_plus').usd, 14);
});

test('Schätzung: rechnet je 1 Mio. Token, kennzeichnet sich als Schätzung, Cache und Long-Context', () => {
  const e = estimateCostUsd({ provider: 'openai', model: 'gpt-6.2-sol', inputTokens: 200_000, outputTokens: 100_000, cachedInputTokens: 100_000 });
  assert.equal(e.estimated, true); assert.equal(e.longContext, false); assert.equal(e.source, 'openai-pricing');
  assert.ok(Math.abs(e.usd - (0.1 * 2 + 0.1 * 0.1 + 0.1 * 10)) < 1e-9);
  const b = estimateCostUsd({ provider: 'openai', model: 'gpt-6.2-sol', inputTokens: 200_000, outputTokens: 0, tier: 'batch' });
  assert.ok(Math.abs(b.usd - 0.2) < 1e-9);
  const lc = estimateCostUsd({ provider: 'openai', model: 'gpt-6.2-sol', inputTokens: 300_000, outputTokens: 1000 });
  assert.equal(lc.longContext, true); assert.ok(Math.abs(lc.usd - (0.3 * 4 + 0.001 * 15)) < 1e-9);
  const h = estimateCostUsd({ provider: 'anthropic', model: 'claude-haiku-5-5', inputTokens: 200_000, outputTokens: 1000 });
  assert.equal(h.longContext, true); assert.ok(Math.abs(h.usd - (0.2 * 0.5 + 0.001 * 2.5)) < 1e-9);
});

test('Unbekanntes bleibt unbekannt (null, nie 0): Modell, Anbieter, Stufe, fehlende Preise, ungültige Mengen', () => {
  const ok = { provider: 'openai', model: 'gpt-6.2-sol', inputTokens: 10, outputTokens: 10 };
  assert.ok(estimateCostUsd(ok));
  assert.equal(estimateCostUsd({ ...ok, model: 'gibt-es-nicht' }), null);
  assert.equal(estimateCostUsd({ ...ok, provider: 'mistral' }), null);
  assert.equal(estimateCostUsd({ ...ok, tier: 'turbo' }), null);
  assert.equal(estimateCostUsd({ ...ok, tier: 'flex' }), null, 'gpt-6.2-sol unterstützt kein Flex');
  assert.equal(estimateCostUsd({ ...ok, inputTokens: -1 }), null);
  assert.equal(estimateCostUsd({ ...ok, cachedInputTokens: 99 }), null);
  assert.equal(estimateCostUsd({ provider: 'google', model: 'gemini-live-1', inputTokens: 1, outputTokens: 1 }), null, 'nur priceText, keine Zahlen');
  assert.equal(estimateCostUsd({ provider: 'openai', model: 'gpt-5.5-pro', inputTokens: 100, outputTokens: 1, cachedInputTokens: 10 }), null, 'Cache-Preis „-“: keine Schätzung');
});

// ---- Verteilung der Kostenmatrix (ADR-AI-007) ----
import { mkdtempSync, writeFileSync as wf, readFileSync as rf, existsSync as ex } from 'node:fs';
import { tmpdir } from 'node:os';
import { join as pj } from 'node:path';
import { createHash } from 'node:crypto';
import { validateMatrix, setPricingDir, syncPricing, overlayChecksum, matrixInfo, resetOverlay } from '../src/pricing.mjs';

const BUNDLED = JSON.parse(rf(new URL('../pricing/cost-matrix.json', import.meta.url), 'utf8'));
const withDate = (d) => JSON.stringify({ ...BUNDLED, retrievedAt: d });
const sha = (t) => createHash('sha256').update(t).digest('hex');
const server = (pricing, status = 200) => async () => ({ status, body: { pricing } });
const fresh = () => { const d = mkdtempSync(pj(tmpdir(), 'pm-')); setPricingDir(d); return d; };

test('validateMatrix: mitgelieferte Datei ist gültig, Fehler werden gefunden', () => {
  assert.equal(validateMatrix(JSON.stringify(BUNDLED)).ok, true);
  const bad = (f) => { const d = structuredClone(BUNDLED); f(d); return validateMatrix(JSON.stringify(d)); };
  assert.equal(bad((d) => { d.schemaVersion = 2; }).ok, false);
  assert.equal(bad((d) => { d.retrievedAt = '2026-13-40'; }).ok, false);
  assert.equal(bad((d) => { d.sources[0].url = 'http://x.org'; }).ok, false);
  assert.equal(bad((d) => { d.providers.openai.models[0].source = 'gibts-nicht'; }).ok, false);
  assert.equal(bad((d) => { d.providers.openai.models[0].prices.standard.input = -1; }).ok, false);
  assert.equal(bad((d) => { d.providers.openai.models[0].prices.standard.output = 'viel'; }).ok, false);
  assert.equal(bad((d) => { d.providers.openai.models[1].id = d.providers.openai.models[0].id; }).ok, false);
  for (const t of ['', 'kein json', '[]', '"x"', ' '.repeat(2_000_000)]) assert.equal(validateMatrix(t).ok, false);
});

test('Sync: ohne Zentralstand gilt die mitgelieferte Matrix', async () => {
  fresh();
  assert.equal((await syncPricing(server(null))).code, 'none');
  assert.equal(matrixInfo().source, 'bundled');
  assert.equal(overlayChecksum(), '');
});

test('Sync: neuere Zentralmatrix wird geprüft, abgelegt und verwendet, danach unverändert', async () => {
  const dir = fresh();
  const text = withDate('2099-01-01'); const checksum = sha(text);
  assert.deepEqual(await syncPricing(server({ checksum, version: 3, retrievedAt: '2099-01-01', json: text })), { code: 'updated', checksum });
  assert.equal(matrixInfo().source, 'central');
  assert.equal(matrixInfo().retrievedAt, '2099-01-01');
  assert.equal(rf(pj(dir, 'pricing', 'cost-matrix.json'), 'utf8'), text);
  assert.equal(overlayChecksum(), checksum);
  let sent; const api = async (p, b) => { sent = b; return { status: 200, body: { pricing: { unchanged: true, checksum, version: 3 } } }; };
  assert.equal((await syncPricing(api)).code, 'unchanged');
  assert.equal(sent.op, 'pricing'); assert.equal(sent.have, checksum, 'Agent meldet seinen Stand');
  // nach Neustart (Modulzustand zurückgesetzt) bleibt der Stand erhalten
  setPricingDir(dir);
  assert.equal(matrixInfo().source, 'central');
});

test('Sync: ältere Zentralmatrix verdrängt die mitgelieferte nicht; gleiches Datum: Zentralstand gilt', async () => {
  fresh();
  const old = withDate('2001-01-01');
  assert.equal((await syncPricing(server({ checksum: sha(old), json: old }))).code, 'updated');
  assert.equal(matrixInfo().source, 'bundled');
  const same = withDate(BUNDLED.retrievedAt);
  assert.equal((await syncPricing(server({ checksum: sha(same), json: same }))).code, 'updated');
  assert.equal(matrixInfo().source, 'central');
  resetOverlay();
  assert.equal(matrixInfo().source, 'bundled');
});

test('Sync: manipulierte, ungültige oder fehlerhafte Antworten ändern nichts', async () => {
  const dir = fresh();
  const text = withDate('2099-01-01');
  assert.equal((await syncPricing(server({ checksum: sha('anderes'), json: text }))).code, 'rejected', 'Prüfsumme passt nicht');
  const broken = '{"schemaVersion":1}';
  assert.equal((await syncPricing(server({ checksum: sha(broken), json: broken }))).code, 'rejected', 'Struktur ungültig');
  assert.equal((await syncPricing(server({ checksum: 'zz', json: text }))).code, 'rejected');
  assert.equal((await syncPricing(server({ checksum: sha(text) }))).code, 'rejected', 'ohne Inhalt');
  assert.equal((await syncPricing(server({}, 500))).code, 'error');
  assert.equal((await syncPricing(async () => { throw new Error('offline'); })).code, 'error');
  assert.equal(ex(pj(dir, 'pricing', 'cost-matrix.json')), false);
  assert.equal(matrixInfo().source, 'bundled');
});

test('Beschädigte oder von Hand veränderte Überlagerung wird ignoriert', async () => {
  const dir = fresh();
  const text = withDate('2099-01-01');
  await syncPricing(server({ checksum: sha(text), json: text }));
  wf(pj(dir, 'pricing', 'cost-matrix.json'), '{kaputt');
  setPricingDir(dir);
  assert.equal(matrixInfo().source, 'bundled');
  assert.ok(findModel('openai', BUNDLED.providers.openai.models[0].id), 'Nachschlagen funktioniert weiter');
});
