import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync, appendFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { buildManifest, listArtifacts, sumsText, verify } from './manifest.mjs';

const SHA = 'a'.repeat(40), DIG = 'sha256:' + 'b'.repeat(64);
const mkdir = () => { const d = mkdtempSync(join(tmpdir(), 'rel-')); writeFileSync(join(d, 'blogsite-core-1.2.3.tgz'), 'core'); writeFileSync(join(d, 'blogsite-author-app-1.2.3.zip'), 'app'); writeFileSync(join(d, 'docker-compose.yml'), 'services: {}'); return d; };
const create = (d, extra = []) => spawnSync(process.execPath, [new URL('./manifest.mjs', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'), 'create', '--version', '1.2.3', '--commit', SHA, '--dir', d, '--root', process.cwd(), ...extra], { encoding: 'utf8' });

test('Manifest enthält Komponenten, Prüfsummen und API-Kompatibilität; Image nur mit Digest', () => {
  const d = mkdir();
  const m = buildManifest({ version: '1.2.3', commit: SHA, artifacts: listArtifacts(d), image: 'ghcr.io/joergbrors/blogsite-agent', digest: DIG, migrationNames: ['001_a.sql', '002_b.sql'] });
  assert.equal(m.components.agent.reference, `ghcr.io/joergbrors/blogsite-agent:1.2.3@${DIG}`);
  assert.deepEqual(m.compatibility.connect_api, { min: 2, max: 2 });
  assert.equal(m.components.core.latestMigration, '002_b.sql');
  assert.equal(m.components.author_app.package, 'blogsite-author-app-1.2.3.zip');
  assert.throws(() => buildManifest({ version: '1.2.3', commit: SHA, artifacts: [], image: 'ghcr.io/x', digest: undefined }), /Digest/);
  assert.throws(() => buildManifest({ version: 'latest', commit: SHA, artifacts: [] }), /SemVer/);
  assert.throws(() => buildManifest({ version: '1.2.3', commit: 'abc', artifacts: [] }), /Commit/);
});

test('create + verify: sauberes Verzeichnis besteht, jede Abweichung bricht ab', () => {
  const d = mkdir();
  const r = create(d, ['--image', 'ghcr.io/joergbrors/blogsite-agent', '--digest', DIG]);
  assert.equal(r.status, 0, r.stderr);
  assert.deepEqual(verify(d), []);
  assert.equal(spawnSync(process.execPath, [new URL('./manifest.mjs', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'), 'verify', '--dir', d]).status, 0);
  appendFileSync(join(d, 'blogsite-core-1.2.3.tgz'), 'x');
  assert.match(verify(d).join(), /blogsite-core-1\.2\.3\.tgz: Prüfsumme weicht/);
  const cli = spawnSync(process.execPath, [new URL('./manifest.mjs', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'), 'verify', '--dir', d], { encoding: 'utf8' });
  assert.equal(cli.status, 1, 'Prüfsummenfehler führt zu Exit 1');
  assert.match(cli.stderr, /FEHLER/);
});

test('verify beanstandet fehlende, zusätzliche und nur in SHA256SUMS stehende Dateien', () => {
  const d = mkdir();
  assert.equal(create(d).status, 0);
  writeFileSync(join(d, 'extra.bin'), 'fremd');
  assert.match(verify(d).join(), /extra\.bin: nicht im Manifest/);
  rmSync(join(d, 'extra.bin'));
  rmSync(join(d, 'docker-compose.yml'));
  assert.match(verify(d).join(), /docker-compose\.yml: Datei fehlt/);
  const e = mkdir();
  assert.equal(create(e).status, 0);
  appendFileSync(join(e, 'SHA256SUMS'), 'c'.repeat(64) + '  ghost.zip\n');
  assert.match(verify(e).join(), /ghost\.zip: steht in SHA256SUMS/);
});

test('verify: ohne Manifest oder Summen schlägt die Prüfung fehl', () => {
  const d = mkdtempSync(join(tmpdir(), 'rel-'));
  assert.match(verify(d).join(), /manifest/);
  writeFileSync(join(d, 'release-manifest.json'), '{"schema":1,"artifacts":[]}');
  assert.match(verify(d).join(), /SHA256SUMS fehlt/);
  assert.equal(sumsText([{ sha256: 'x', name: 'a' }]), 'x  a\n');
});
