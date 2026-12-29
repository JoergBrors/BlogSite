#!/usr/bin/env node
// Baut installierbare Pakete des BlogSite Agents (ADR-AGENT-008): Debian-Paket (.deb) und Windows-Installer (.msi).
// Beide enthalten die offizielle Node.js-Laufzeit (Prüfsumme gegen SHASUMS256.txt von nodejs.org), den Agenten und den Runner (nur Produktionsabhängigkeiten).
// Aufruf:  node packaging/agent/build.mjs [deb|msi|all]      Ergebnis: out/agent-packages/   (nichts wird veröffentlicht)
// Voraussetzungen: Node, npm, Docker (für das .deb), dotnet-Tool „wix“ (für das .msi; Pfad über WIX_TOOL oder PATH).
import { createHash } from 'node:crypto';
import { cpSync, mkdirSync, rmSync, readFileSync, writeFileSync, existsSync, createWriteStream, readdirSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { pipeline } from 'node:stream/promises';
import { Readable } from 'node:stream';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = join(ROOT, 'out', 'agent-packages');
const CACHE = join(ROOT, 'out', 'agent-packages', '.cache');
const NODE_VERSION = process.env.NODE_VERSION ?? '22.24.0'; // LTS-Linie 22 (node:sqlite benötigt >= 22.13)
const version = JSON.parse(readFileSync(join(ROOT, 'agent', 'package.json'), 'utf8')).version;
const what = process.argv[2] ?? 'all';
const run = (cmd, args, o = {}) => execFileSync(cmd, args, { stdio: 'inherit', ...o });

async function nodeArchive(file) {
  mkdirSync(CACHE, { recursive: true });
  const dest = join(CACHE, file);
  const sums = await (await fetch(`https://nodejs.org/dist/v${NODE_VERSION}/SHASUMS256.txt`)).text();
  const want = sums.split('\n').map((l) => l.trim().split(/\s+/)).find((p) => p[1] === file)?.[0];
  if (!want) throw new Error(`Keine Prüfsumme für ${file} (Node ${NODE_VERSION})`);
  const sha = (f) => createHash('sha256').update(readFileSync(f)).digest('hex');
  if (!existsSync(dest) || sha(dest) !== want) {
    const r = await fetch(`https://nodejs.org/dist/v${NODE_VERSION}/${file}`);
    if (!r.ok) throw new Error(`Download fehlgeschlagen: ${file}`);
    await pipeline(Readable.fromWeb(r.body), createWriteStream(dest));
    if (sha(dest) !== want) { rmSync(dest); throw new Error(`Prüfsumme von ${file} stimmt nicht`); }
  }
  return dest;
}

/** Gemeinsamer Anwendungsbaum: agent/ und runner/ mit Produktionsabhängigkeiten, ohne Tests. */
function stageApp(target) {
  rmSync(target, { recursive: true, force: true });
  for (const p of ['agent', 'runner']) {
    mkdirSync(join(target, p), { recursive: true });
    for (const f of ['package.json', 'package-lock.json']) cpSync(join(ROOT, p, f), join(target, p, f));
    cpSync(join(ROOT, p, 'src'), join(target, p, 'src'), { recursive: true });
    run('npm', ['ci', '--omit=dev', '--ignore-scripts', '--no-audit', '--no-fund'], { cwd: join(target, p), shell: process.platform === 'win32' });
  }
  mkdirSync(join(target, 'agent', 'ui'), { recursive: true });
  cpSync(join(ROOT, 'agent', 'pricing'), join(target, 'agent', 'pricing'), { recursive: true }); // Kostenmatrix: Anfangsstand (ADR-AI-007)
  cpSync(join(ROOT, 'agent', 'ui', 'agent.css'), join(target, 'agent', 'ui', 'agent.css'));
  cpSync(join(ROOT, 'public', 'assets', 'css', 'tokens.css'), join(target, 'agent', 'ui', 'tokens.css'));
  cpSync(join(ROOT, 'THIRD_PARTY_NOTICES.md'), join(target, 'THIRD_PARTY_NOTICES.md'));
}

async function buildDeb(arch) {
  const nodeFile = `node-v${NODE_VERSION}-linux-${arch === 'amd64' ? 'x64' : 'arm64'}.tar.xz`;
  const tar = await nodeArchive(nodeFile);
  const stage = join(OUT, `stage-deb-${arch}`);
  const app = join(stage, 'opt', 'blogsite-agent');
  rmSync(stage, { recursive: true, force: true });
  stageApp(app);
  for (const [src, dst, mode] of [['blogsite-agent.service', 'lib/systemd/system/blogsite-agent.service'], ['agent.env', 'etc/blogsite-agent/agent.env'], ['blogsite-agent-url', 'usr/bin/blogsite-agent-url']]) {
    mkdirSync(dirname(join(stage, dst)), { recursive: true });
    writeFileSync(join(stage, dst), readFileSync(join(ROOT, 'packaging', 'agent', 'deb', src), 'utf8').replace(/\r\n/g, '\n'), { mode: dst.startsWith('usr/bin') ? 0o755 : 0o644 });
  }
  mkdirSync(join(stage, 'DEBIAN'), { recursive: true });
  const size = (function sz(d) { let n = 0; for (const e of readdirSync(d)) { const p = join(d, e), s = statSync(p); n += s.isDirectory() ? sz(p) : s.size; } return n; })(stage);
  const control = readFileSync(join(ROOT, 'packaging', 'agent', 'deb', 'control'), 'utf8').replace(/\r\n/g, '\n').replace('@VERSION@', version).replace('@ARCH@', arch).replace('@SIZE@', String(Math.ceil((size + 90_000_000) / 1024)));
  writeFileSync(join(stage, 'DEBIAN', 'control'), control);
  for (const f of ['postinst', 'prerm', 'postrm', 'conffiles', 'config', 'templates']) writeFileSync(join(stage, 'DEBIAN', f), readFileSync(join(ROOT, 'packaging', 'agent', 'deb', f), 'utf8').replace(/\r\n/g, '\n'), { mode: ['conffiles', 'templates'].includes(f) ? 0o644 : 0o755 });
  const deb = `blogsite-agent_${version}_${arch}.deb`;
  // Node-Binary entpacken und das Paket in einem Debian-Container bauen (dpkg-deb, korrekte Eigentümer root:root)
  run('docker', ['run', '--rm', '-v', `${stage}:/pkg`, '-v', `${tar}:/node.tar.xz:ro`, '-v', `${OUT}:/out`, 'debian:12-slim', 'sh', '-c',
    `set -e; apt-get update -qq >/dev/null && apt-get install -y -qq xz-utils >/dev/null; cp -a /pkg /build; mkdir -p /build/opt/blogsite-agent/bin; tar -xJf /node.tar.xz -C /tmp; cp /tmp/node-v*/bin/node /build/opt/blogsite-agent/bin/node; cp /tmp/node-v*/LICENSE /build/opt/blogsite-agent/NODE-LICENSE; find /build -type d -exec chmod 0755 {} +; find /build -type f -exec chmod 0644 {} +; chmod 0755 /build/opt/blogsite-agent/bin/node /build/usr/bin/blogsite-agent-url /build/DEBIAN/postinst /build/DEBIAN/prerm /build/DEBIAN/postrm /build/DEBIAN/config; chown -R root:root /build; dpkg-deb --root-owner-group -Zxz --build /build /out/${deb}`], { env: { ...process.env, MSYS_NO_PATHCONV: '1' } });
  rmSync(stage, { recursive: true, force: true });
  return join(OUT, deb);
}

async function buildMsi() {
  const zip = await nodeArchive(`node-v${NODE_VERSION}-win-x64.zip`);
  const stage = join(OUT, 'stage-msi');
  rmSync(stage, { recursive: true, force: true });
  mkdirSync(stage, { recursive: true });
  const app = join(stage, 'app');
  stageApp(app);
  // node.exe aus dem offiziellen ZIP (tar von Windows 10+ entpackt ZIP)
  const tmp = join(stage, 'node-tmp'); mkdirSync(tmp);
  if (process.platform === 'win32') run(join(process.env.SystemRoot ?? 'C:\\Windows', 'System32', 'tar.exe'), ['-xf', zip, '-C', tmp, '--strip-components=1', `node-v${NODE_VERSION}-win-x64/node.exe`, `node-v${NODE_VERSION}-win-x64/LICENSE`]);
  else run('unzip', ['-q', '-j', '-o', zip, `node-v${NODE_VERSION}-win-x64/node.exe`, `node-v${NODE_VERSION}-win-x64/LICENSE`, '-d', tmp]);
  cpSync(join(tmp, 'node.exe'), join(app, 'node.exe')); cpSync(join(tmp, 'LICENSE'), join(app, 'NODE-LICENSE.txt'));
  for (const f of ['run-agent.cmd', 'install-task.ps1', 'remove-task.ps1', 'show-setup-url.ps1', 'show-summary.ps1', 'agent.ico']) cpSync(join(ROOT, 'packaging', 'agent', 'windows', f), join(app, f));
  const msi = `blogsite-agent-${version}-x64.msi`;
  const wix = process.env.WIX_TOOL || 'wix';
  run(wix, ['extension', 'add', '-g', 'WixToolset.Util.wixext/5.0.2']);
  run(wix, ['build', '-arch', 'x64', '-ext', 'WixToolset.Util.wixext', '-d', `SourceDir=${app}`, '-d', `ProductVersion=${version}`, '-o', join(OUT, msi), join(ROOT, 'packaging', 'agent', 'windows', 'Package.wxs')]);
  rmSync(stage, { recursive: true, force: true });
  return join(OUT, msi);
}

mkdirSync(OUT, { recursive: true });
const made = [];
if (what === 'deb' || what === 'all') made.push(await buildDeb('amd64'));
if (what === 'msi' || what === 'all') made.push(await buildMsi());
for (const f of made) {
  const h = createHash('sha256').update(readFileSync(f)).digest('hex');
  writeFileSync(`${f}.sha256`, `${h}  ${f.split(/[\\/]/).pop()}\n`);
  console.log(`${f}\n  sha256 ${h}`);
}
