// Vertragstest P4: echter Runner (Node) gegen die echte PHP-Agent-API (lokales JWKS statt Entra), echte MariaDB-Jobtabellen.
import { spawn, execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { Decrypter, generateIdentity, identityToRecipient } from '../../runner/node_modules/age-encryption/dist/index.js';

let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const PORT = 8771;

const identity = await generateIdentity();
const recipient = await identityToRecipient(identity);
php('agent-prep.php', recipient);
const token = readFileSync('out/agent-token.txt', 'utf8');
const server = spawn('powershell', ['-File', '../../tools/php.ps1', '-S', `127.0.0.1:${PORT}`, 'agent-router.php'], { stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 2500));
try {
  const call = (path, tok = token) => fetch(`http://127.0.0.1:${PORT}${path}`, { method: 'POST', headers: { authorization: `Bearer ${tok}`, 'content-type': 'application/json' }, body: '{}' });
  ok((await call('/api/agent/jobs/claim', 'abc.def.ghi')).status === 401, 'Ungültiges Token → 401');
  ok((await fetch(`http://127.0.0.1:${PORT}/api/agent/jobs/claim`, { method: 'POST' })).status === 401, 'Ohne Token → 401');
  ok((await call('/api/agent/publish')).status === 404, 'Es gibt keine Publikationsroute (404)');

  const { createApi, runOnce } = await import('../../runner/src/runner.mjs');
  const { mock } = await import('../../runner/src/adapters/mock.mjs');
  const api = createApi({ baseUrl: `http://127.0.0.1:${PORT}`, token });
  const r = await runOnce({ api, adapters: { mock } });
  ok(r === 'succeeded', 'Runner: Job beansprucht, ausgeführt, verschlüsselt, hochgeladen (' + r + ')');
  ok(await runOnce({ api, adapters: { mock } }) === 'idle', 'Zweiter Lauf: kein Job mehr');

  const row = JSON.parse(php('agent-check.php'));
  ok(row.state === 'succeeded' && row.cost_cents === 0, 'DB: Job erfolgreich, Kosten 0 gemeldet');
  const raw = Uint8Array.from(Buffer.from(row.ciphertext, 'base64'));
  ok(new TextDecoder().decode(raw.slice(0, 21)) === 'age-encryption.org/v1', 'DB enthält age-Chiffrat');
  ok(row.plaintext_in_db === false, 'Kein Klartext in der Datenbank');
  const d = new Decrypter(); d.addIdentity(identity);
  const text = await d.decrypt(raw, 'text');
  ok(/ai_generated: true/.test(text) && /Synthetischer Entwurf/.test(text), 'Lokale Entschlüsselung liefert den KI-gekennzeichneten Entwurf');
  const bad = new Decrypter(); bad.addIdentity(await generateIdentity());
  let threw = false; try { await bad.decrypt(raw, 'text'); } catch { threw = true; }
  ok(threw, 'Falscher Schlüssel kann nicht entschlüsseln');
  const tampered = raw.slice(); tampered[tampered.length - 5] ^= 1;
  threw = false; try { await d.decrypt(tampered, 'text'); } catch { threw = true; }
  ok(threw, 'Manipuliertes Chiffrat wird abgelehnt');
} finally {
  execFileSync('taskkill', ['/PID', String(server.pid), '/T', '/F'], { stdio: 'ignore' });
  php('agent-check.php', 'cleanup');
}
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
