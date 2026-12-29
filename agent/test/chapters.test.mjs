import test from 'node:test';
import assert from 'node:assert/strict';
import { ProviderError } from '../../runner/src/runner.mjs';
import { ChapterStore, generateChaptered, parseOutline, CHAPTER_DEPTHS } from '../src/research/chapters.mjs';
import { buildContext, dedupe } from '../src/research/context.mjs';

const OUTLINE = JSON.stringify({ title: 'Commvault Sicherheitslage', summary: 'Kurz.', chapters: [{ id: 'cves', title: 'Schwachstellen', focus: 'CVE' }, { id: 'versionen', title: 'Versionen', focus: 'Builds' }, { id: 'bewertung', title: 'Bewertung', focus: 'Risiko' }] });
const cut = (usage = { inTokens: 100, outTokens: 50, costCents: 3 }) => Object.assign(new ProviderError('invalid_output', false, undefined, 'antwort_abgeschnitten:max_tokens'), { usage });

test('Gliederung wird streng geprüft', () => {
  assert.equal(parseOutline(OUTLINE).chapters.length, 3);
  for (const bad of ['kein json', '{}', JSON.stringify({ title: 'x', chapters: [{ id: 'a', title: 'A' }] }), JSON.stringify({ title: 'x', chapters: [{ id: 'A B', title: 'A' }, { id: 'b', title: 'B' }] }), JSON.stringify({ title: 'x', chapters: [{ id: 'a', title: 'A' }, { id: 'a', title: 'B' }] })]) assert.throws(() => parseOutline(bad), (e) => e.code === 'invalid_output');
  assert.deepEqual(CHAPTER_DEPTHS, ['detail', 'deep']);
});

test('Kapitelweise: Gliederung + je Kapitel ein Aufruf, deterministisch zusammengesetzt, Kosten summiert', async () => {
  const calls = []; const store = new ChapterStore();
  const call = async ({ append, maxTokens }) => { calls.push({ append, maxTokens }); if (/Gliederung/.test(append)) return { text: OUTLINE, costCents: 1 }; const t = /Kapitel „([^“]+)“/.exec(append)[1]; return { text: `## ${t}\nText zu ${t}.`, costCents: 2 }; };
  const r = await generateChaptered({ call, store, runKey: 'r1', baseTokens: 12000 });
  assert.equal(calls.length, 4); assert.equal(r.costCents, 1 + 3 * 2); assert.equal(r.reused, 0);
  assert.match(r.text, /^---\ntitle: "Commvault Sicherheitslage"\n---\nKurz\.\n\n## Schwachstellen\nText zu Schwachstellen\.\n\n## Versionen/);
  assert.equal(store.get('r1'), null, 'Zwischenstand nach Erfolg verworfen');
});

test('Abgeschnittenes Kapitel: nur dieses wird wiederholt (mit mehr Budget), fertige Kapitel bleiben; Verbrauch des Fehlversuchs am Fehler', async () => {
  const store = new ChapterStore(); const log = []; let failOnce = true;
  const call = async ({ append, maxTokens }) => {
    if (/Gliederung/.test(append)) { log.push('outline'); return { text: OUTLINE, costCents: 1 }; }
    const t = /Kapitel „([^“]+)“/.exec(append)[1]; log.push(`${t}@${maxTokens}`);
    if (t === 'Versionen' && failOnce) { failOnce = false; throw cut(); }
    return { text: `## ${t}\nx`, costCents: 2 };
  };
  await assert.rejects(generateChaptered({ call, store, runKey: 'r2', baseTokens: 12000 }), (e) => e.code === 'invalid_output' && e.retryable === true && /^kapitel_abgeschnitten:versionen$/.test(e.hint) && e.usage.costCents === 3);
  const r = await generateChaptered({ call, store, runKey: 'r2', baseTokens: 12000 });
  assert.deepEqual(log, ['outline', 'Schwachstellen@4000', 'Versionen@4000', 'Versionen@6000', 'Bewertung@4000'], 'Gliederung und fertiges Kapitel nicht erneut');
  assert.equal(r.reused, 1); assert.equal(r.costCents, 1 + 2 + 2 + 2, 'erfolgreiche Aufrufe (Gliederung 1 + drei Kapitel 2); der Fehlversuch (3) wurde schon über den Fehler gebucht');
});

test('Unbekannte Kosten werden nicht zu 0', async () => {
  const call = async ({ append }) => (/Gliederung/.test(append) ? { text: OUTLINE, costCents: 1 } : { text: '## K\nx' });
  const r = await generateChaptered({ call, store: new ChapterStore(), runKey: 'r3', baseTokens: 8000 });
  assert.equal(r.costCents, undefined);
});

test('Zwischenstände verfallen nach 2 Stunden', () => {
  let t = 0; const s = new ChapterStore(() => t); s.ensure('x'); t = 3 * 3_600_000; assert.equal(s.get('x'), null);
});

test('Kontext kompakt: gleiche Inhalte, weniger Zeichen, Dubletten entfernt, Quellen-IDs', () => {
  const mk = (n, src) => ({ id: n, title: `CVE-2026-${1000 + n} Pufferüberlauf in Produkt ${n}`, published_at: '2026-12-01T00:00:00Z', source: src, vendor: 'Acme', classification: 'kritisch', trust_level: 'high', url: `https://example.org/a/${n}`, summary: 'Entfernte Codeausführung möglich. '.repeat(4), facts: [{ predicate: 'cvss', value: '9.8' }], evidence: 2 });
  const items = [...Array.from({ length: 30 }, (_, n) => mk(n, n % 2 ? 'NVD Feed' : 'Hersteller Advisory')), mk(3, 'NVD Feed')];
  const a = buildContext(items, { maxChars: 1e6 }), b = buildContext(items, { maxChars: 1e6, format: 'compact' });
  assert.equal(b.format, 'compact'); assert.equal(b.duplicates, 1); assert.ok(b.chars < a.chars, `${b.chars} < ${a.chars}`);
  for (const i of items.slice(0, 30)) { assert.ok(b.text.includes(`CVE-2026-${1000 + i.id}`) && b.text.includes(i.url), 'CVE und URL bleiben'); }
  assert.match(b.text, /Quellen: s1=[^;]+; s2=/); assert.match(b.text, /\(\[s\d\]/); assert.equal(dedupe(items).length, 30);
  assert.equal(buildContext(items.slice(0, 5), { maxChars: 1e6 }).text, buildContext(items.slice(0, 5), { maxChars: 1e6, format: 'legacy' }).text, 'legacy unverändert');
});
