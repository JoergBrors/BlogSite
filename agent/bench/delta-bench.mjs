// Messung Teil-Update (ADR-AI-011): Größe des Artikelblocks im Kontext, Vollupdate gegen Teil-Update, bei einem zweiten Lauf mit etwa 10 % neuen Einträgen.
// Alles SCHÄTZUNG (≈4 Zeichen/Token) auf synthetischen Fixtures; keine Modellaufrufe. Echte Einsparungen zeigen erst echte Läufe (research.delta im Debug-Protokoll).
// Aufruf: node agent/bench/delta-bench.mjs [--md]
import { planDelta, splitArticle } from '../src/research/knowledge.mjs';
import { estimateTokens } from '../src/research/context.mjs';

const vendors = ['Commvault', 'Microsoft', 'Apple', 'Veeam', 'Fortinet', 'Cisco', 'Vmware', 'Oracle'];
const item = (n, v) => ({ title: `CVE-2026-${10000 + n} Schwachstelle in ${v} Produkt ${n % 7}`, vendor: v, summary: `Betroffen ist ${v} Produkt ${n % 7}.` });
function article(chapters, words) {
  const body = Array.from({ length: chapters }, (_, k) => {
    const v = vendors[k % vendors.length];
    const text = Array.from({ length: words }, (_, i) => `Absatz ${i + 1} zu ${v}: ${item(k * 100 + i, v).title}, ${v} empfiehlt Updates und Härtung.`).join(' ');
    return `## ${v} Meldungen ${k + 1}\n\n${text}`;
  }).join('\n\n');
  return `---\ntitle: "Radar"\narea: recherche\nai_generated: true\n---\n# Radar\n\nEinleitung.\n\n${body}\n\n## Fazit\n\nZusammenfassung der Lage.\n`;
}
const FIXTURES = { 'mittel (6 Kapitel, ~17.000 Zeichen)': article(6, 35), 'groß (12 Kapitel, ~50.000 Zeichen)': article(12, 45) };
export function run() {
  return Object.entries(FIXTURES).map(([name, md]) => {
    const split = splitArticle(md); const perChapter = Math.max(1, Math.round(split.chapters.length * 0.1)); // ~10 % neue Einträge ⇒ meist 1–2 Kapitel
    const items = Array.from({ length: perChapter }, (_, k) => item(k * 100 + 3, vendors[(k * 2) % vendors.length]));
    const p = planDelta(md, items);
    if (!p.ok) return { name, chars: md.length, ok: false, reason: p.reason };
    const full = md.length, part = p.block.length;
    return { name, ok: true, articleChars: full, partChars: part, tokensFull: estimateTokens(full), tokensPart: estimateTokens(part), sentChapters: p.send.size, chapters: p.chapters, savedInputPct: Math.round((1 - part / full) * 100), outputNote: 'Ausgabe: nur betroffene Kapitel statt ganzer Artikel (Größenordnung wie Eingabe)' };
  });
}
if (process.argv[1]?.endsWith('delta-bench.mjs')) {
  const rows = run();
  if (process.argv.includes('--md')) {
    console.log('| Fixture | Artikel (Token ≈) | Teilansicht (Token ≈) | Kapitel gesendet | Einsparung Eingabe |\n|---|---|---|---|---|');
    for (const r of rows) console.log(r.ok ? `| ${r.name} | ${r.tokensFull} | ${r.tokensPart} | ${r.sentChapters} von ${r.chapters} | ${r.savedInputPct} % |` : `| ${r.name} | – | – | – | Vollupdate (${r.reason}) |`);
  } else console.log(JSON.stringify(rows, null, 2));
}
