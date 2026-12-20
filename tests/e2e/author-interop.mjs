// Interop Author-App-Connect-Client (WebCrypto) ↔ PHP-Server (Dev-Server 8765). Synthetische Daten.
import { execFileSync } from 'node:child_process';
import { Instances } from '../../author-app/src/connect.js';

let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', 'tools/php.ps1', ...a], { encoding: 'utf8', cwd: new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1') }).trim();
const BASE = process.env.WS || 'http://127.0.0.1:8765';
const m = new Map();
const db = { get: async (i) => m.get(i), put: async (r) => void m.set(r.id, r), del: async (i) => void m.delete(i), list: async () => [...m.values()] };
const inst = new Instances({ db });
const [id, code] = php('tests/e2e/connect-tool.php', 'begin-author').split(' ');
try {
  const r = await inst.pair({ baseUrl: BASE, name: 'author-interop', code });
  ok(!!r.id && r.fingerprint.length === 64, 'Pairing aus der Author App akzeptiert (Zertifikat und Besitznachweis)');
  await inst.pair({ baseUrl: BASE, name: 'zweite', code }).then(() => ok(false, 'Code zweimal verwendbar'), () => ok(true, 'Code ist einmalig'));
  let c = await inst.check(r.id);
  ok(c.ok && c.status === 'pending', 'Status vor Bestätigung: pending (Signatur wird vom PHP-Verifier akzeptiert)');
  php('tests/e2e/connect-tool.php', 'confirm', id);
  c = await inst.check(r.id);
  ok(c.ok && c.status === 'active', 'Status nach Bestätigung: aktiv');
  const t = await inst.request(r.id, 'POST', '/api/connect/agent/sync', { scheduler: { state: 'running' }, agents: [] });
  ok(t.status === 403, 'Die Author App erhält keine Scheduler-/Veröffentlichungsrechte');
  php('tests/e2e/connect-tool.php', 'revoke', id);
  const d = await inst.check(r.id);
  ok(!d.ok && /Abgelehnt/.test(d.error), 'Widerruf wirkt sofort, verständliche Meldung');
} finally { php('tests/e2e/connect-tool.php', 'remove', id); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
