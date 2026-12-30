// ADR-AI-011: Kapitelwissen und Delta – Zerlegen/Zusammensetzen, Zuordnung, Entscheidung, Einsetzen, Rückfall.
import test from 'node:test';
import assert from 'node:assert/strict';
import { splitArticle, joinArticle, assignItems, decideDelta, planDelta, mergeDelta, finishDelta, guardIds, deltaVersion, DELTA_MIN_CHARS, DELTA_FULL_EVERY } from '../src/research/knowledge.mjs';

const para = (t, n = 700) => `${t} `.repeat(Math.ceil(n / (t.length + 1))).trim();
const ARTICLE = `---\ntitle: "Radar"\narea: recherche\nai_generated: true\n---\n# Radar\n\nEinleitung zum Radar mit Überblick.\n\n## Änderungen seit dem letzten Stand\n\n${para('Letzte Änderung zu Azure.')}\n\n## Commvault Schwachstellen\n\n${para('CVE-2026-1111 betrifft Commvault Backup und wurde gepatcht.')} Siehe CVE-2026-2222.\n\n\`\`\`\n## kein Kapitel im Codeblock\n\`\`\`\n\n## Azure Neuigkeiten\n\n${para('Azure Backup erhält neue Funktionen für Tresore.')}\n\n## Cloud Storage\n\n${para('Objektspeicher und Replikation werden günstiger.', 900)}\n\n## Fazit\n\n${para('Insgesamt ruhige Lage mit wenigen kritischen Meldungen.', 400)}\n`;
const big = ARTICLE + '\n' + '';

test('Zerlegen und Zusammensetzen ist verlustfrei (bis auf Leerzeilen am Ende)', () => {
  const s = splitArticle(ARTICLE);
  assert.equal(s.chapters.length, 5);
  assert.deepEqual(s.chapters.map((c) => c.title), ['Änderungen seit dem letzten Stand', 'Commvault Schwachstellen', 'Azure Neuigkeiten', 'Cloud Storage', 'Fazit']);
  assert.equal(s.chapters[4].closing, true);
  assert.equal(joinArticle(s).trim(), ARTICLE.trim());
  assert.match(s.chapters[1].text, /kein Kapitel im Codeblock/); // Codeblock-Überschrift trennt nicht
  assert.equal(new Set(s.chapters.map((c) => c.id)).size, 5);
});

test('zu wenig Struktur und Hinweisblock', () => {
  assert.equal(splitArticle('# T\n\nnur Text\n\n## Eins\n\nx'), null);
  const withNotice = ARTICLE + '\n---\n**Quellen- und Lizenzhinweise**\n\n- Quelle A\n';
  assert.equal(joinArticle(splitArticle(withNotice)).includes('Lizenzhinweise'), false);
});

test('Zuordnung per Kennung und Stichwort; Unzugeordnetes wird gezählt', () => {
  const s = splitArticle(ARTICLE);
  const a = assignItems(s, [{ title: 'Commvault patcht CVE-2026-1111', vendor: 'Commvault' }, { title: 'Azure Backup Tresore', vendor: 'Microsoft' }, { title: 'Völlig anderes Thema Quantenrechner' }]);
  const byId = (id) => s.chapters.findIndex((c) => c.id === id);
  assert.deepEqual([...a.affected].map(byId).sort(), [1, 2]);
  assert.equal(a.unassigned.length, 1);
});

test('decideDelta: aus, klein, Version, Takt, Zeitraum', () => {
  const prev = 'x'.repeat(DELTA_MIN_CHARS);
  const ok = { rs: { contextDelta: 'auto' }, previous: prev, prevState: { deltaVer: 'v1', deltaRuns: 2 }, version: 'v1' };
  assert.equal(decideDelta(ok).delta, true);
  assert.equal(decideDelta({ ...ok, rs: { contextDelta: 'off' } }).reason, 'off');
  assert.equal(decideDelta({ ...ok, rs: {} }).delta, false);
  assert.equal(decideDelta({ ...ok, previous: '' }).reason, 'kein_vorheriger_artikel');
  assert.equal(decideDelta({ ...ok, previous: 'x'.repeat(100) }).reason, 'artikel_zu_klein');
  assert.equal(decideDelta({ ...ok, version: 'v2' }).reason, 'version_geaendert');
  assert.equal(decideDelta({ ...ok, prevState: { deltaVer: 'v1', deltaRuns: DELTA_FULL_EVERY - 1 } }).reason, 'takt_vollupdate');
  assert.equal(decideDelta({ ...ok, periodIsSinceLast: false }).reason, 'fester_zeitraum');
  assert.equal(decideDelta({ ...ok, chaptered: true }).reason, 'kapitelweise_erzeugung');
  assert.notEqual(deltaVersion({ provider: 'a' }), deltaVersion({ provider: 'b' }));
});

const plan = () => planDelta(ARTICLE, [{ title: 'Commvault patcht CVE-2026-1111 erneut', vendor: 'Commvault' }]);

test('planDelta sendet Betroffenes und Schlusskapitel vollständig, Rest als Index', () => {
  const p = plan(); assert.equal(p.ok, true);
  assert.deepEqual([...p.send].map((id) => id.split('-')[0]), ['k2', 'k5']);
  assert.match(p.block, /<<<KAPITEL k2-/);
  assert.match(p.block, /\[k3-azure-neuigkeiten\] Azure Neuigkeiten – /);
  assert.ok(p.saved > 0 && p.block.length < ARTICLE.length);
  assert.equal(planDelta(ARTICLE, [{ title: 'Quantenrechner Durchbruch' }]).reason, 'zuordnung_unsicher');
});

test('mergeDelta setzt nur die betroffenen Kapitel ein und erhält Kennungen', () => {
  const p = plan(); const [c2, c5] = [...p.send];
  const k2 = p.split.chapters.find((c) => c.id === c2).text.replace('wurde gepatcht', 'wurde erneut gepatcht');
  const k5 = p.split.chapters.find((c) => c.id === c5).text + ' Neu: Commvault bleibt im Blick.';
  const m = mergeDelta(p, `=== KAPITEL ${c2} ===\n${k2}\n\n=== KAPITEL ${c5} ===\n${k5}\n`);
  assert.equal(m.ok, true); assert.match(m.text, /erneut gepatcht/); assert.match(m.text, /Azure Backup erhält/);
  assert.deepEqual(guardIds(m.text), guardIds(ARTICLE));
  assert.equal(splitArticle(m.text).chapters.length, 5);
});

test('mergeDelta: jede Abweichung verlangt ein Vollupdate', () => {
  const p = plan(); const [c2, c5] = [...p.send]; const t = (id) => p.split.chapters.find((c) => c.id === id).text;
  const both = `=== KAPITEL ${c2} ===\n${t(c2)}\n=== KAPITEL ${c5} ===\n${t(c5)}\n`;
  assert.equal(mergeDelta(p, both).ok, true);
  assert.equal(mergeDelta(p, 'ganzer Artikel ohne Marker').reason, 'format');
  assert.equal(mergeDelta(p, `Vorwort\n${both}`).reason, 'format');
  assert.equal(mergeDelta(p, `=== KAPITEL ${c2} ===\n${t(c2)}\n`).reason, 'kapitel_fehlt');
  assert.equal(mergeDelta(p, both + `=== KAPITEL k3-azure-neuigkeiten ===\n## Azure Neuigkeiten\nx\n`).reason, 'unerwartetes_kapitel');
  assert.equal(mergeDelta(p, `=== KAPITEL ${c2} ===\n${t(c2)}\n=== KAPITEL ${c2} ===\n${t(c2)}\n`).reason, 'unerwartetes_kapitel');
  assert.equal(mergeDelta(p, `=== KAPITEL ${c2} ===\nohne Überschrift\n=== KAPITEL ${c5} ===\n${t(c5)}\n`).reason, 'unerwartetes_kapitel');
  const lost = t(c2).replaceAll('CVE-2026-1111', 'eine Lücke').replaceAll('CVE-2026-2222', 'noch eine');
  assert.equal(mergeDelta(p, `=== KAPITEL ${c2} ===\n${lost}\n=== KAPITEL ${c5} ===\n${t(c5)}\n`).reason, 'kennung_verloren');
  assert.equal(mergeDelta(p, `=== KAPITEL ${c2} ===\n## Commvault Schwachstellen\nCVE-2026-1111 CVE-2026-2222\n=== KAPITEL ${c5} ===\n${t(c5)}\n`).reason, 'kapitel_zu_kurz');
});

test('finishDelta: gültig ohne zweiten Aufruf, ungültig genau ein Vollupdate mit Kostensumme', async () => {
  const p = { delta: plan() }; const [c2, c5] = [...p.delta.send]; const t = (id) => p.delta.split.chapters.find((c) => c.id === id).text;
  let calls = 0; const runFull = async () => { calls++; return { text: 'VOLLER ARTIKEL', costCents: 7 }; };
  const good = await finishDelta({ plan: p, out: { text: `=== KAPITEL ${c2} ===\n${t(c2)}\n=== KAPITEL ${c5} ===\n${t(c5)}\n`, costCents: 3 }, runFull });
  assert.equal(good.fallback, null); assert.equal(calls, 0); assert.equal(good.out.deltaUsed, true);
  const bad = await finishDelta({ plan: p, out: { text: 'kaputt', costCents: 3 }, runFull });
  assert.deepEqual([bad.fallback, calls, bad.out.text, bad.out.costCents], ['format', 1, 'VOLLER ARTIKEL', 10]);
  const unk = await finishDelta({ plan: p, out: { text: 'kaputt' }, runFull });
  assert.equal(unk.out.costCents, undefined); // unbekannte Kosten bleiben unbekannt
});
