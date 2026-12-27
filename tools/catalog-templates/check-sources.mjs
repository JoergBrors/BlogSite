// Prüft alle Kandidaten real (Abruf + Parser der Agent-Engine) und schreibt check-result.json. Nur lesende GET-Abrufe.
import { writeFileSync } from 'node:fs';
import { runSource } from '../../agent/src/catalog/engine.mjs';
import { TEMPLATES } from './candidates.mjs';

const out = {}; const cache = new Map();
for (const t of TEMPLATES) for (const s of t.sources) {
  if (!cache.has(s.url)) {
    const r = await runSource({ ...s, rules: s.rules ?? {} }, {});
    const dates = r.records.map((x) => x.published_at ?? x.updated_at).filter(Boolean).sort();
    cache.set(s.url, { code: r.code, count: r.records.length, newest: dates.at(-1) ?? null, sample: r.records[0]?.title?.slice(0, 80) ?? null, withUrl: r.records.filter((x) => x.canonical_url).length });
    console.log(r.code.padEnd(14), String(r.records.length).padStart(4), s.url);
  }
  out[s.url] = cache.get(s.url);
}
writeFileSync(new URL('./check-result.json', import.meta.url), JSON.stringify({ checkedAt: new Date().toISOString(), results: out }, null, 1));
