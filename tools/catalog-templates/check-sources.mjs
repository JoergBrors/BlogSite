// Prüft alle Kandidaten real (Abruf + Parser der Agent-Engine) und schreibt check-result.json. Nur lesende GET-Abrufe.
import { writeFileSync, readFileSync } from 'node:fs';
import { KEY_TYPES } from '../../agent/src/catalog/lookup.mjs';

// Aufruf mit LOOKUP_ONLY=1: nur Lookup-Quellen prüfen (mit der Beispielkennung des Typs) und in check-result.json ergänzen.
const onlyLookup = process.env.LOOKUP_ONLY === '1' || !!process.env.ONLY_ID; // ONLY_ID=<quellen-id>: nur diese Quelle prüfen und ergänzen
import { runSource } from '../../agent/src/catalog/engine.mjs';
import { TEMPLATES } from './candidates.mjs';

const out = onlyLookup ? JSON.parse(readFileSync(new URL('./check-result.json', import.meta.url), 'utf8')).results : {}; const cache = new Map();
for (const t of TEMPLATES) for (const s of t.sources) {
  if (process.env.ONLY_ID ? s.id !== process.env.ONLY_ID : (onlyLookup && !s.lookup)) continue;
  if (!cache.has(s.url)) {
    const r = await runSource({ ...s, ...(s.lookup ? { url: s.url.replace('{key}', s.lookup.sample ?? KEY_TYPES[s.lookup.keyType].sample) } : {}), rules: s.rules ?? {} }, {});
    const dates = r.records.map((x) => x.published_at ?? x.updated_at).filter(Boolean).sort();
    cache.set(s.url, { code: r.code, count: r.records.length, newest: dates.at(-1) ?? null, sample: r.records[0]?.title?.slice(0, 80) ?? null, withUrl: r.records.filter((x) => x.canonical_url).length });
    console.log(r.code.padEnd(14), String(r.records.length).padStart(4), s.url);
  }
  out[s.url] = cache.get(s.url);
}
writeFileSync(new URL('./check-result.json', import.meta.url), JSON.stringify({ checkedAt: new Date().toISOString(), results: out }, null, 1));
