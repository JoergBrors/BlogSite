#!/usr/bin/env node
// Release-Manifest und Prüfsummen (ADR-RELEASE-001). Kein Netzwerk, keine Abhängigkeiten.
//   node tools/release/manifest.mjs create --version 1.2.3 --commit <sha> --dir <artefakte> [--image ghcr.io/…] [--digest sha256:…] [--platforms linux/amd64,linux/arm64] [--out <dir>]
//   node tools/release/manifest.mjs verify --dir <artefakte>      (bricht bei jeder Abweichung mit Exit 1 ab)
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, basename } from 'node:path';

export const SCHEMA = 1;
export const CONNECT_API = { min: 2, max: 2 }; // 2: Push-Schnittstelle autonomer Agenten (ADR-CONNECT-009)
const SEMVER = /^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/;
const sha256 = (file) => createHash('sha256').update(readFileSync(file)).digest('hex');

export function listArtifacts(dir) {
  return readdirSync(dir).filter((n) => statSync(join(dir, n)).isFile() && !['release-manifest.json', 'SHA256SUMS'].includes(n)).sort()
    .map((n) => ({ name: n, sha256: sha256(join(dir, n)), size: statSync(join(dir, n)).size }));
}

/** Migrationsnamen aus dem Repository: das Manifest dokumentiert, welche Schemaversion zum Release gehört. */
export function migrations(root) {
  const d = join(root, 'migrations');
  return existsSync(d) ? readdirSync(d).filter((n) => n.endsWith('.sql')).sort() : [];
}

export function buildManifest({ version, commit, artifacts, image, digest, platforms, migrationNames = [], now = new Date() }) {
  if (!SEMVER.test(version)) throw new Error('Version muss SemVer sein (z. B. 1.2.3)');
  if (!/^[0-9a-f]{40}$/.test(commit)) throw new Error('Commit muss ein 40-stelliger SHA sein');
  if (image && !/^sha256:[0-9a-f]{64}$/.test(digest ?? '')) throw new Error('Für ein Image ist ein Digest (sha256:…) Pflicht; Tags allein sind nicht reproduzierbar');
  const has = (re) => artifacts.some((a) => re.test(a.name));
  return {
    schema: SCHEMA, version, commit, builtAt: now.toISOString(),
    compatibility: { connect_api: CONNECT_API },
    components: {
      core: { version, package: artifacts.find((a) => /^blogsite-core-.*\.tgz$/.test(a.name))?.name ?? null, migrations: migrationNames, latestMigration: migrationNames.at(-1) ?? null },
      agent: image ? { version, image: `${image}:${version}`, digest, reference: `${image}:${version}@${digest}`, platforms: (platforms ?? 'linux/amd64,linux/arm64').split(',') } : null,
      mcp_gateway: null, // folgt mit Phase 5
      author_app: has(/^blogsite-author-app-.*\.zip$/) ? { version, package: artifacts.find((a) => /^blogsite-author-app-.*\.zip$/.test(a.name)).name, static: artifacts.find((a) => /^blogsite-author-app-static-.*\.zip$/.test(a.name))?.name ?? null } : null,
      compose: artifacts.find((a) => /^docker-compose.*\.yml$/.test(a.name))?.name ?? null,
    },
    artifacts,
  };
}

export function sumsText(artifacts) { return artifacts.map((a) => `${a.sha256}  ${a.name}`).join('\n') + '\n'; }

/** Streng: jede Datei muss vorhanden sein und exakt zur Prüfsumme passen; unbekannte Zusatzdateien werden ebenfalls beanstandet. */
export function verify(dir) {
  const errors = [];
  const mf = join(dir, 'release-manifest.json'), sums = join(dir, 'SHA256SUMS');
  if (!existsSync(mf)) return ['release-manifest.json fehlt'];
  if (!existsSync(sums)) return ['SHA256SUMS fehlt'];
  const m = JSON.parse(readFileSync(mf, 'utf8'));
  if (m.schema !== SCHEMA) errors.push(`Schema ${m.schema} nicht unterstützt`);
  const listed = new Map(m.artifacts.map((a) => [a.name, a]));
  const fromSums = new Map(readFileSync(sums, 'utf8').trim().split('\n').filter(Boolean).map((l) => { const [h, n] = l.split(/\s+/); return [n, h]; }));
  for (const [name, a] of listed) {
    const p = join(dir, basename(name));
    if (!existsSync(p)) { errors.push(`${name}: Datei fehlt`); continue; }
    const h = sha256(p);
    if (h !== a.sha256) errors.push(`${name}: Prüfsumme weicht vom Manifest ab`);
    if (fromSums.get(name) !== h) errors.push(`${name}: Prüfsumme weicht von SHA256SUMS ab`);
    if (statSync(p).size !== a.size) errors.push(`${name}: Größe weicht ab`);
  }
  for (const n of fromSums.keys()) if (!listed.has(n)) errors.push(`${n}: steht in SHA256SUMS, nicht im Manifest`);
  for (const a of listArtifacts(dir)) if (!listed.has(a.name)) errors.push(`${a.name}: nicht im Manifest aufgeführt`);
  const agent = m.components?.agent;
  if (agent && !/^sha256:[0-9a-f]{64}$/.test(agent.digest ?? '')) errors.push('Agent-Image ohne gültigen Digest');
  return errors;
}

if (process.argv[1]?.endsWith('manifest.mjs')) {
  const [cmd, ...rest] = process.argv.slice(2);
  const arg = (k) => { const i = rest.indexOf('--' + k); return i >= 0 ? rest[i + 1] : undefined; };
  try {
    if (cmd === 'create') {
      const dir = arg('dir'); const artifacts = listArtifacts(dir);
      if (!artifacts.length) throw new Error('Keine Artefakte in ' + dir);
      const manifest = buildManifest({ version: arg('version'), commit: arg('commit'), artifacts, image: arg('image'), digest: arg('digest'), platforms: arg('platforms'), migrationNames: migrations(arg('root') ?? process.cwd()) });
      const out = arg('out') ?? dir;
      writeFileSync(join(out, 'release-manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
      writeFileSync(join(out, 'SHA256SUMS'), sumsText(artifacts));
      const errs = verify(out);
      if (errs.length) throw new Error('Eigenprüfung fehlgeschlagen: ' + errs.join('; '));
      console.log(`Manifest für ${manifest.version}: ${artifacts.length} Artefakte`);
    } else if (cmd === 'verify') {
      const errs = verify(arg('dir'));
      if (errs.length) { console.error(errs.map((e) => 'FEHLER: ' + e).join('\n')); process.exit(1); }
      console.log('Prüfsummen und Manifest in Ordnung');
    } else { console.error('Aufruf: create|verify (siehe Kopfzeile)'); process.exit(2); }
  } catch (e) { console.error('FEHLER: ' + e.message); process.exit(1); }
}
