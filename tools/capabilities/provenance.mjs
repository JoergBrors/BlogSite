import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fixtureInfo } from './fixture-version.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const git = (a) => spawnSync('git', a, { cwd: ROOT, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });

/** Herkunft eines Ergebnisses: vollständige SHA, Arbeitsbaum (clean oder dirty:<Hash>), Fixture-Version. Die lokale Snapshot-Datei des Betreibers bleibt außen vor. */
export function provenanceNow() {
  const commit = git(['rev-parse', 'HEAD']).stdout.trim();
  const diff = git(['diff', 'HEAD', '--', '.', ':(exclude)tests/BlogSite_Produktiv_Catalog_Snapshot*']).stdout;
  const untracked = git(['ls-files', '--others', '--exclude-standard', '--', '.', ':(exclude)tests/BlogSite_Produktiv_Catalog_Snapshot*']).stdout.split('\n').filter(Boolean).sort();
  const extra = untracked.map((f) => { try { return f + ':' + createHash('sha256').update(readFileSync(join(ROOT, f))).digest('hex'); } catch { return f; } }).join('\n');
  const workingTree = !diff && !untracked.length ? 'clean' : 'dirty:' + createHash('sha256').update(diff + '\n' + extra).digest('hex').slice(0, 16);
  return { commit, workingTree, fixtureVersion: fixtureInfo().version };
}

