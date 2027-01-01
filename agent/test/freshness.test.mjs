// Quellenspezifische Freshness-Strategien, Schweregrade und GMM-600-Regression (synthetisch, offline).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { runDryRun } from '../src/catalog/dryrun.mjs';
import { evaluate, toFindings } from '../src/catalog/quality.mjs';

const NOW = Date.parse('2027-01-01T12:00:00Z');
const URL_ = 'https://www.example.org/wp-json/x';
const json = (items) => ({ [URL_]: { headers: { 'content-type': 'application/json' }, body: JSON.stringify(items) } });
const src = (fr, map = {}) => ({ id: 's', type: 'json', url: URL_, enabled: true, ...(fr ? { freshness: fr } : {}), rules: { map: { external_id: 'id', title: 'title', canonical_url: 'link', published_at: 'date', updated_at: 'mod', ...map } } });
const fresh = async (fr, items, map) => { const cat = { key: 'tst', visibility: 'public', definition: { schemaVersion: 2, id: 'tst', visibility: 'public', sources: [src(fr, map)] } }; const d = await runDryRun(cat, { fixtures: json(items) }); const q = evaluate(d, cat.definition, undefined, { now: NOW }); return { q, c: q.sources[0].checks.find((x) => x.id === 'freshness_days') }; };
const day = (n) => new Date(NOW - n * 86_400_000).toISOString();
const rec = (o = {}) => ({ id: 'A', title: 'T', link: 'https://www.example.org/a', date: day(241), mod: day(241), ...o });

test('Standard unverändert: ohne Konfiguration 30 Tage, Fehler (fail) wie bisher', async () => {
  const { c, q } = await fresh(null, [rec()]);
  assert.equal(c.verdict, 'fail'); assert.equal(c.threshold, 30); assert.equal(q.verdict, 'fail');
});

test('Schweregrad warning: überschrittene Grenze ist Warnung (warn), blockiert nicht, Gesamturteil warn', async () => {
  const { c, q } = await fresh({ kind: 'news', maxAgeDays: 30, severity: 'warning' }, [rec()]);
  assert.equal(c.verdict, 'warn'); assert.equal(c.severity, 'warning'); assert.ok(!c.critical);
  assert.equal(q.blocking.length, 0); assert.equal(q.verdict, 'warn'); assert.equal(q.summary.failed, 0); assert.equal(q.summary.warned, 1);
  const f = toFindings(q).find((x) => x.id === 's:freshness_days'); assert.equal(f.verdict, 'warn'); assert.equal(f.severity, 'warning');
});

test('Schweregrad critical blockiert; error bleibt fail', async () => {
  const crit = await fresh({ kind: 'news', maxAgeDays: 30, severity: 'critical' }, [rec()]);
  assert.equal(crit.c.verdict, 'fail'); assert.equal(crit.c.critical, true); assert.ok(crit.q.blocking.includes('s:freshness_days'));
  assert.equal((await fresh({ kind: 'news', maxAgeDays: 30, severity: 'error' }, [rec()])).c.verdict, 'fail');
});

test('Historische Daten: keine Altersgrenze (not_applicable), keine pauschale 30-Tage-Prüfung', async () => {
  const { c } = await fresh({ kind: 'historical' }, [rec({ date: day(941), mod: day(941) })]);
  assert.equal(c.verdict, 'not_applicable'); assert.match(c.why, /Keine Altersgrenze/);
  assert.equal((await fresh({ basis: 'none' }, [rec({ date: day(941) })])).c.verdict, 'not_applicable');
});

test('Bezug Änderungsdatum: jüngere Änderung hält eine alte Veröffentlichung aktuell', async () => {
  const items = [rec({ date: day(900), mod: day(10) })];
  assert.equal((await fresh({ kind: 'news', maxAgeDays: 30, basis: 'published' }, items)).c.verdict, 'fail');
  assert.equal((await fresh({ kind: 'news', maxAgeDays: 30, basis: 'updated' }, items)).c.verdict, 'pass');
});

test('Erfolgreiche Abfrage gilt nie automatisch als inhaltliche Aktualisierung (nur basis=verified, ausdrücklich)', async () => {
  const items = [rec()];
  assert.equal((await fresh({ kind: 'news', maxAgeDays: 30 }, items)).c.verdict, 'fail', 'Standard nutzt Veröffentlichungsdatum, nicht den Abrufzeitpunkt');
  const v = await fresh({ kind: 'news', maxAgeDays: 30, basis: 'verified' }, items); assert.equal(v.c.verdict, 'pass'); assert.match(v.c.why, /keine Aussage|sagt nichts über den Inhalt/);
});

test('Saisonbezug: neuester Eintrag muss seit Saisonbeginn entstanden sein', async () => {
  const inSeason = await fresh({ kind: 'events', basis: 'season', season: { from: '03-01' } }, [rec({ date: '2026-09-15T00:00:00Z' })]); // Saison 2026 läuft seit 01.03.2026
  assert.equal(inSeason.c.verdict, 'pass');
  const stale = await fresh({ kind: 'events', basis: 'season', season: { from: '03-01' } }, [rec({ date: '2025-09-15T00:00:00Z' })]);
  assert.equal(stale.c.verdict, 'fail');
});

test('Gültigkeitsbezug (effective_at): gültiges Reglement scheitert nicht am alten Veröffentlichungsdatum', async () => {
  const items = [rec({ date: day(941), eff: day(400) })];
  const ok = await fresh({ kind: 'reglements', basis: 'validity' }, items, { effective_at: 'eff' }); assert.equal(ok.c.verdict, 'pass');
  const limited = await fresh({ kind: 'reglements', basis: 'validity', validityDays: 365 }, items, { effective_at: 'eff' }); assert.equal(limited.c.verdict, 'fail');
  const none = await fresh({ kind: 'reglements', basis: 'validity' }, [rec()], {}); assert.equal(none.c.verdict, 'unknown', 'ohne effective_at nicht geraten');
});

test('GMM-600 Regression: News 241 Tage (Warnung) und historische Ergebnisse 941 Tage (ohne Grenze) blockieren nicht', async () => {
  const U1 = 'https://www.german-moto-masters.de/wp-json/wp/v2/posts'; const U2 = 'https://www.german-moto-masters.de/wp-json/wp/v2/pages';
  const body = (d) => ({ headers: { 'content-type': 'application/json' }, body: JSON.stringify([{ id: 1, link: 'https://www.german-moto-masters.de/p1', title: 'T', date: d, mod: d }]) });
  const m = { map: { external_id: 'id', title: 'title', canonical_url: 'link', published_at: 'date', updated_at: 'mod' } };
  const def = { schemaVersion: 2, id: 'tst-gmm', visibility: 'public', sources: [
    { id: 'gmm-news', type: 'json', url: U1, enabled: true, freshness: { kind: 'news', maxAgeDays: 30, severity: 'warning' }, rules: m },
    { id: 'gmm-results', type: 'json', url: U2, enabled: true, freshness: { kind: 'historical' }, rules: m }] };
  const d = await runDryRun({ key: 'tst-gmm', visibility: 'public', definition: def }, { fixtures: { [U1]: body(day(241.2)), [U2]: body(day(941.3)) } });
  const q = evaluate(d, def, undefined, { now: NOW });
  const fc = (id) => q.sources.find((s) => s.id === id).checks.find((c) => c.id === 'freshness_days');
  assert.equal(fc('gmm-news').verdict, 'warn'); assert.equal(fc('gmm-results').verdict, 'not_applicable');
  assert.equal(q.blocking.length, 0); assert.equal(q.summary.failed, 0, 'keine Blocker durch Aktualität');
});
