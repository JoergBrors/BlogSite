// Baseline-Messung (ADR-AI-009): Kontextgröße je Fixture, bisherige Form gegen kompakte Form. Alles SCHÄTZUNG (≈4 Zeichen/Token); keine Modellaufrufe.
// Aufruf: node agent/bench/research-bench.mjs [--md]
import { buildContext } from '../src/research/context.mjs';

const vendors = ['Commvault', 'Microsoft', 'Apple', 'Veeam', 'Fortinet'];
const mk = (n, o = {}) => ({
  id: n, title: `CVE-2026-${10000 + n} ${['Pufferüberlauf', 'Authentifizierungsumgehung', 'Rechteausweitung', 'Informationsoffenlegung'][n % 4]} in ${vendors[n % 5]} Produkt ${n % 7}`,
  published_at: `2026-12-${String(1 + (n % 28)).padStart(2, '0')}T08:00:00Z`, source: ['NVD Feed', 'Hersteller Advisory', 'CISA KEV', 'Security Blog'][n % 4], vendor: vendors[n % 5], classification: ['kritisch', 'hoch', 'mittel'][n % 3], trust_level: 'high',
  url: `https://example.org/advisories/${vendors[n % 5].toLowerCase()}/${n}`, summary: 'Ein Angreifer kann durch manipulierte Anfragen Code mit erhöhten Rechten ausführen. Betroffen sind mehrere Builds; ein Update steht bereit. '.repeat(3),
  facts: [{ predicate: 'cvss', value: (5 + (n % 50) / 10).toFixed(1) }, { predicate: 'affected', value: `${n % 7}.${n % 11}` }], evidence: 1 + (n % 3), ...o,
});
const FIXTURES = {
  'Commvault Level 400 (60 Einträge)': { items: Array.from({ length: 60 }, (_, n) => mk(n, { vendor: 'Commvault' })), maxChars: 90_000, summaryChars: 1200 },
  'Security Radar (400 CVE-Zeilen, 10 % Dubletten)': { items: [...Array.from({ length: 360 }, (_, n) => mk(n)), ...Array.from({ length: 40 }, (_, n) => mk(n * 3))], maxChars: 90_000, summaryChars: 300 },
  'macOS Briefing (25 Einträge)': { items: Array.from({ length: 25 }, (_, n) => mk(n, { vendor: 'Apple', source: 'Apple Security Releases' })), maxChars: 90_000, summaryChars: 600 },
};
export function run() {
  return Object.entries(FIXTURES).map(([name, f]) => {
    const a = buildContext(f.items, f), b = buildContext(f.items, { ...f, format: 'compact' });
    return { name, items: f.items.length, legacy: { chars: a.chars, tokens: a.tokensEst, kept: a.items.length, dropped: a.dropped }, compact: { chars: b.chars, tokens: b.tokensEst, kept: b.items.length, dropped: b.dropped, duplicates: b.duplicates }, savedPct: Math.round((1 - b.chars / a.chars) * 1000) / 10 };
  });
}
if (import.meta.url === `file://${process.argv[1].replace(/\\/g, '/').replace(/^([A-Za-z]):/, '/$1:')}` || process.argv[1]?.endsWith('research-bench.mjs')) {
  const rows = run();
  if (process.argv.includes('--md')) {
    console.log('| Fixture | Einträge | bisher (Token ≈) | kompakt (Token ≈) | Einsparung | Einträge im Kontext bisher → kompakt |\n|---|---|---|---|---|---|');
    for (const r of rows) console.log(`| ${r.name} | ${r.items} | ${r.legacy.tokens} | ${r.compact.tokens} | ${r.savedPct} % | ${r.legacy.kept} → ${r.compact.kept} |`);
  } else console.log(JSON.stringify(rows, null, 2));
}
