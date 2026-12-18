// Interop: PHP (src/Pool/Age.php) verschlüsselt, Node (age-encryption) entschlüsselt. Nur synthetische Daten, kein Netz.
import { generateIdentity, identityToRecipient, Decrypter } from '../../runner/node_modules/age-encryption/dist/index.js';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const php = fileURLToPath(new URL('../../tools/php.ps1', import.meta.url));
const script = fileURLToPath(new URL('./pool-age-encrypt.php', import.meta.url));
const id = await generateIdentity();
const rcp = await identityToRecipient(id);
for (const size of [0, 1, 100, 65535, 65536, 65537, 200000]) {
  const plain = Buffer.alloc(size, 0x41 + (size % 20));
  const r = spawnSync('powershell', ['-NoProfile', '-File', php, script, rcp, String(size), String(0x41 + (size % 20))], { maxBuffer: 1 << 24 });
  assert.equal(r.status, 0, `php ${size}: ${r.stderr}`);
  const d = new Decrypter(); d.addIdentity(id);
  const out = await d.decrypt(new Uint8Array(r.stdout));
  assert.deepEqual(Buffer.from(out), plain, `Größe ${size}`);
  console.log('ok', size);
}
// Ungültige Empfänger werden abgelehnt (Prüfsumme)
const bad = rcp.slice(0, -1) + (rcp.endsWith('q') ? 'p' : 'q');
const r = spawnSync('powershell', ['-NoProfile', '-File', php, script, bad, '5', '65'], {});
assert.notEqual(r.status, 0);
console.log('pool-age-interop: ok');
