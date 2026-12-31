// Fixture-Version und Manifest-Prüfung (F-35, Abschnitt 3): prüft jede aufgezeichnete Fixture gegen ihre Prüfsumme und bildet daraus eine Version.
// Fixtures liegen nur unter artifacts/ (nicht im Git). Ausgabe enthält Herkunft (Host, nicht Inhalt), Aufzeichnungsdatum und Prüfsumme – keine Rohdaten.
import { readFileSync, readdirSync, existsSync, writeFileSync, mkdirSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const BASE = join(ROOT, 'artifacts/blogsite-production-replay');
const sha = (b) => createHash('sha256').update(b).digest('hex');
const host = (u) => { try { return new URL(u).hostname; } catch { return ''; } };

export function fixtureInfo(base = BASE) {
  const dir = join(base, 'fixtures'), mf = join(dir, 'fixture-manifest.json');
  if (!existsSync(mf)) return { present: false, version: 'none', entries: 0, problems: ['kein Manifest'] };
  const m = JSON.parse(readFileSync(mf, 'utf8')); const problems = []; const items = [];
  let noBody = 0;
  for (const f of m.fixtures ?? []) {
    if (!f.file) { noBody++; continue; } // aufgezeichneter Fehlerstatus ohne Körper
    const p = join(dir, f.file);
    if (!existsSync(p)) { problems.push(`${f.file}: Datei fehlt`); continue; }
    const actual = sha(readFileSync(p));
    if (f.sha256 && f.sha256 !== actual) problems.push(`${f.file}: Prüfsumme weicht ab`);
    items.push({ file: f.file, host: host(f.url), recordedAt: f.fetchedAt ?? null, origin: f.origin ?? 'unbekannt', synthetic: !!f.synthetic, bytes: f.bytes ?? null, sha256: actual });
  }
  const htmlDir = join(base, 'html-suite');
  if (existsSync(htmlDir)) for (const n of readdirSync(htmlDir).filter((x) => /\.html$/.test(x)).sort()) items.push({ file: 'html-suite/' + n, host: '', recordedAt: null, origin: 'recorded', synthetic: false, bytes: null, sha256: sha(readFileSync(join(htmlDir, n))) });
  items.sort((a, b) => a.file.localeCompare(b.file));
  const version = sha(items.map((i) => `${i.file}:${i.sha256}`).join('\n')).slice(0, 16);
  return { present: true, version, entries: items.length, withoutBody: noBody, synthetic: items.filter((i) => i.synthetic).length, problems, items };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const info = fixtureInfo(); const out = join(ROOT, 'artifacts/capability-coverage'); mkdirSync(out, { recursive: true });
  writeFileSync(join(out, 'fixture-manifest-verified.json'), JSON.stringify({ generated: new Date().toISOString(), note: 'Prüfsummen und Herkunft; keine Rohdaten. Reproduzierbar aus tools/replay/record-fixtures.py.', ...info }, null, 1));
  console.log(`Fixtures: ${info.entries} Einträge, Version ${info.version}, Probleme: ${info.problems.length}`); process.exit(info.problems.length ? 1 : 0);
}
