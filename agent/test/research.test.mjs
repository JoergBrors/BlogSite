import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planResearch, markDone, ruleReport, normalizeResearch, withNotices } from '../src/research/orchestrator.mjs';
import { validateDefinition } from '../src/definition.mjs';

const mkState = () => { const m = new Map(); return { get: (k) => m.get(k) ?? null, set: (k, v) => m.set(k, v) }; };
const items = [{ id: 1, title: 'CVE-2026-1 Patch', published_at: '2026-05-01T00:00:00Z', facts: [{ predicate: 'cve', value: 'CVE-2026-1' }], evidence_count: 2 }];
const api = (list) => async (_p, body) => { api.calls.push(body); return { status: 200, body: { items: list } }; };

test('no_ai erzeugt Regelbericht ohne KI, ai_generated false', async () => {
  api.calls = []; const def = { name: 'r1', catalogs: ['sec.cat'], research: { depth: 'quick', period: '7d', mode: 'no_ai', budgetEur: 1 } };
  const p = await planResearch({ def, api: api(items), state: mkState(), now: Date.parse('2026-05-02T00:00:00Z') });
  assert.equal(p.mode, 'rules'); assert.match(p.text, /ai_generated: false/); assert.match(p.text, /CVE-2026-1/); assert.equal(api.calls[0].limit, 10);
});
test('unveränderte Daten: Wiederverwendung statt KI', async () => {
  api.calls = []; const st = mkState(); const def = { name: 'r2', catalogs: ['sec.cat'], research: { mode: 'live' } };
  const a = await planResearch({ def, api: api(items), state: st, now: 1 }); assert.equal(a.mode, 'ai');
  markDone({ state: st, def, hash: a.hash, text: 'bericht', now: 2 });
  const b = await planResearch({ def, api: api(items), state: st, now: 3 }); assert.equal(b.mode, 'reuse'); assert.equal(b.reason, 'gleicher_hash'); assert.equal(b.text, 'bericht');
  const c = await planResearch({ def, api: api([{ ...items[0], title: 'Neu' }]), state: st, now: 4 }); assert.equal(c.mode, 'ai');
});
test('keine Einträge: keine KI', async () => {
  const p = await planResearch({ def: { name: 'r3', catalogs: ['a.bc'], research: { mode: 'live' } }, api: api([]), state: mkState(), now: 1 });
  assert.equal(p.mode, 'reuse'); assert.equal(p.reason, 'keine_neuen_eintraege');
});
test('Normalisierung verwirft Unbekanntes; Definition validiert research', () => {
  assert.equal(normalizeResearch({ depth: 'x', mode: 'y' }).depth, 'standard');
  const base = { name: 'x', task: 'Aufgabe', instructions: 'Anweisung', component: 'research', catalogs: ['sec.cat'], provider: 'mock', review: true };
  assert.equal(validateDefinition({ ...base, research: { depth: 'deep', period: '7d', mode: 'no_ai', budgetEur: 1 } }).ok, true);
  assert.equal(validateDefinition({ ...base, research: { depth: 'boom', period: '7d', mode: 'no_ai', budgetEur: 1 } }).ok, false);
});

import { buildContext, estimateTokens } from '../src/research/context.mjs';
test('Context Builder begrenzt auf das Budget und schätzt Token (Schätzung)', () => {
  const many = Array.from({ length: 50 }, (_, i) => ({ id: i, title: 'Eintrag ' + 'x'.repeat(100), published_at: '2026-01-01' }));
  const c = buildContext(many, { maxChars: 1000 });
  assert.ok(c.items.length < 50 && c.items.length > 0 && c.dropped === 50 - c.items.length && c.chars <= 1000);
  assert.equal(c.tokensEst, estimateTokens(c.chars));
});

test('Feldnamen der API (url, evidence, entity) landen im Kontext und im Regelbericht', () => {
  const it = [{ id: 1, title: 'T', url: 'https://x.example/a', published_at: '2026-01-01', evidence: 3, facts: [{ entity: 'Prod', predicate: 'cve', value: 'CVE-1' }] }];
  const c = buildContext(it); assert.match(c.text, /https:\/\/x\.example\/a/); assert.match(c.text, /Belege: 3/); assert.match(c.text, /Prod:cve=CVE-1/);
  assert.match(ruleReport(it, { title: 'R', depth: 'quick' }), /x\.example\/a/);
});

import { stats } from '../src/research/context.mjs';
test('Kontext enthält Zusammenfassung, Quelle, Einstufung und gezählte Kennzahlen (Regression: Details fehlten)', () => {
  const it = [{ id: 1, title: 'Wireshark 5.0.1', source: 'sans-isc', summary: '<p>Fixes 17 vulnerabilities &amp; 8 bugs.</p>', published_at: '2026-12-27', classification: 'advisory', trust_level: 'community', facts: [{ predicate: 'cve', value: 'CVE-2026-9999' }] },
    { id: 2, title: 'CERT-Bund WID-1', source: 'cert-bund', summary: 'Hoch: RCE', published_at: '2026-12-24' }];
  const c = buildContext(it, { since: '2026-12-26T00:00:00Z', now: '2026-12-27T10:00:00Z' });
  assert.match(c.text, /Zusammenfassung: Fixes 17 vulnerabilities/); assert.doesNotMatch(c.text, /<p>|&amp;/);
  assert.match(c.text, /sans-isc.*community/); assert.match(c.header, /2 Einträge aus 2 Quellen/); assert.match(c.header, /CVE-2026-9/);
  assert.match(stats([], {}), /0 Einträge/);
});

test('Aktualisierungsmodus gibt den bisherigen Artikel als Arbeitsstand mit; ohne Haken nicht', async () => {
  const st = mkState(); const on = { name: 'r4', catalogs: ['sec.cat'], research: { mode: 'live', update: true } }; const off = { name: 'r5', catalogs: ['sec.cat'], research: { mode: 'live' } };
  for (const d of [on, off]) { const a = await planResearch({ def: d, api: api(items), state: st, now: 1 }); markDone({ state: st, def: d, hash: 'alt', text: 'ARTIKEL V1', now: 2 }); }
  const a = await planResearch({ def: on, api: api(items), state: st, now: 3 }); assert.equal(a.mode, 'ai'); assert.equal(a.previous, 'ARTIKEL V1');
  const b = await planResearch({ def: off, api: api(items), state: st, now: 3 }); assert.equal(b.mode, 'ai'); assert.equal(b.previous, undefined);
  assert.equal(normalizeResearch({ update: true, asResearch: true }).asResearch, true);
});

test('Kontext warnt bei dünner Datenlage, aber nicht ohne Schwelle', () => {
  const one = [{ id: 1, title: 'Wireshark 5.0.1', published_at: '2026-12-27T09:00:00Z', source: 'sans-isc' }];
  assert.match(buildContext(one, { lowItems: 10 }).header, /nur 1 Eintrag.*dünne Datenlage/);
  assert.doesNotMatch(buildContext(one, { lowItems: 0 }).header, /Datenbasis/);
});

test('applyPrevious hängt den bisherigen Artikel an vorhandene Datenblöcke an (Regression: catalog_docs war noch nicht gesetzt)', async () => {
  const { applyPrevious } = await import('../src/research/context.mjs');
  const rdef = { catalog_docs: [{ url: 'wissensbasis:x', text: 'Daten' }], instructions_text: 'Basis' };
  applyPrevious(rdef, { previous: 'ARTIKEL V1', previousAt: '2026-12-27T15:00:00Z' }, 'security-check');
  assert.equal(rdef.catalog_docs.length, 2); assert.match(rdef.catalog_docs[1].text, /ARTIKEL V1/); assert.match(rdef.instructions_text, /# Aktualisierung/);
  const none = { catalog_docs: [], instructions_text: 'B' }; applyPrevious(none, {}, 'x'); assert.equal(none.catalog_docs.length, 0); assert.equal(none.instructions_text, 'B');
});

test('webSearch: Standard aus, nur boolean, nur mit openai/google/anthropic', () => {
  assert.equal(normalizeResearch({}).webSearch, false); assert.equal(normalizeResearch({ webSearch: true }).webSearch, true);
  const base = { name: 'x', task: 'Aufgabe', instructions: 'Anweisung', component: 'research', catalogs: ['sec.cat'], review: true };
  const r = { depth: 'deep', period: '7d', mode: 'live', budgetEur: 1 };
  assert.equal(validateDefinition({ ...base, provider: 'openai', research: { ...r, webSearch: true } }).ok, true);
  for (const p of ['google', 'anthropic']) assert.equal(validateDefinition({ ...base, provider: p, research: { ...r, webSearch: true } }).ok, true);
  assert.equal(validateDefinition({ ...base, provider: 'mock', research: { ...r, webSearch: true } }).ok, false);
  assert.equal(validateDefinition({ ...base, provider: 'openai', research: { ...r, webSearch: 'ja' } }).ok, false);
});

test('Kontext nennt CVE-Kennungen aus external_id und markiert CISA-KEV; Kopf zählt erkannte Kennungen', () => {
  const items = [{ source: 'cisa-kev', display: { badge: 'CISA KEV: aktiv ausgenutzt' }, external_id: 'CVE-2026-1111', title: 'Apple AirDrop Vulnerability', published_at: '2026-12-23' }, { source: 'cert-bund', external_id: 'WID-SEC-2026-1', title: 'PaperCut: Schwachstelle', summary: 'betrifft CVE-2026-2222 und cve-2026-2222', published_at: '2026-12-24' }, { source: 'x', title: 'ohne', published_at: '2026-12-25' }];
  const c = buildContext(items);
  assert.match(c.text, /CVE-2026-1111 – Apple AirDrop Vulnerability \[CISA KEV: aktiv ausgenutzt\]/);
  assert.match(c.text, /CVE-2026-2222 – PaperCut/); assert.equal((c.text.match(/CVE-2026-2222/g) ?? []).length, 3, 'einmal je Zeile, Zusammenfassung, Kopf – ohne Duplikat in der Kennungsliste');
  assert.match(c.header, /erkannte CVE-Kennungen: 2 \(CVE-2026-1111, CVE-2026-2222\)/);
});

test('Kontext macht EPSS-Werte lesbar (Prozent statt nackter Zahl)', () => {
  const c = buildContext([{ source: 'epss-top', display: { hideClassification: true, summary: 'EPSS (Wahrscheinlichkeit der Ausnutzung in 30 Tagen): {summary:percent}, Perzentil {classification:percent}' }, external_id: 'CVE-2026-9999', title: 'CVE-2026-9999', summary: '0.973000000', classification: '0.998', published_at: '2026-12-27' }]);
  assert.match(c.text, /\] CVE-2026-9999 \(epss-top\)/); assert.match(c.text, /EPSS \(Wahrscheinlichkeit der Ausnutzung in 30 Tagen\): 97,3 %, Perzentil 99,8 %/);
  assert.ok(!/epss-top, ?,/.test(c.text));
});

test('Kontext zeigt Anreicherung per Kennung (Kennzahlen je Quelle, Beschreibung einmal)', () => {
  const it = { source: 'cisa-kev', external_id: 'CVE-2026-1111', title: 'X', published_at: '2026-12-23', enrich: [{ id: 'CVE-2026-1111', source: 'nvd-detail', summary: 'Beschreibung vom NVD', attributes: { cvss: '9.8', severity: 'CRITICAL' } }, { id: 'CVE-2026-1111', source: 'epss-lookup', summary: '', attributes: { epss: '0.91', percentile: '0.99' } }] };
  const c = buildContext([it]);
  assert.match(c.text, /Anreicherung: CVE-2026-1111 nvd-detail: cvss=9\.8, severity=CRITICAL \| CVE-2026-1111 epss-lookup: epss=0\.91, percentile=0\.99 – Beschreibung vom NVD/);
});

test('Quellenhinweise: aus Catalog-Metadaten angehängt, nicht doppelt, auch im Regelbericht; Ausfall der Abfrage stört nicht', async () => {
  const note = { text: 'This product uses the NVD API but is not endorsed or certified by the NVD.', terms: 'https://nvd.nist.gov/developers/terms-of-use' };
  const out = withNotices('# Bericht\n\nText', [note, { text: 'x<script>', terms: 'javascript:alert(1)' }]);
  assert.match(out, /Quellen- und Lizenzhinweise/); assert.ok(out.includes(note.text) && out.includes('(Nutzungsbedingungen: https://nvd.nist.gov/developers/terms-of-use)'));
  assert.ok(!out.includes('javascript:'), 'nur https-Adressen');
  assert.equal(withNotices(out, [note]), out, 'kein Doppel'); assert.equal(withNotices('T', []), 'T');
  const apiN = async (_p, b) => (b.op === 'attributions' ? { status: 200, body: { attributions: [note] } } : { status: 200, body: { items } });
  const def = { name: 'r9', catalogs: ['sec.cat'], research: { depth: 'quick', period: '7d', mode: 'no_ai', budgetEur: 1 } };
  const p = await planResearch({ def, api: apiN, state: mkState(), now: Date.parse('2026-05-02T00:00:00Z') });
  assert.ok(p.text.includes(note.text));
  const apiF = async (_p, b) => { if (b.op === 'attributions') throw new Error('x'); return { status: 200, body: { items } }; };
  assert.equal((await planResearch({ def, api: apiF, state: mkState(), now: Date.parse('2026-05-02T00:00:00Z') })).mode, 'rules');
  const ai = await planResearch({ def: { ...def, research: { ...def.research, mode: 'live' } }, api: apiN, state: mkState(), now: Date.parse('2026-05-02T00:00:00Z') });
  assert.deepEqual(ai.attributions, [note]);
});
