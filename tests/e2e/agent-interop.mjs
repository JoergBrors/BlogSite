// Interop Node-Agent ↔ PHP-Server (Dev-Server 8765): Pairing, Signaturprüfung, Job-API, Erneuerung, Widerruf. Synthetische Daten.
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Connection } from '../../agent/src/connect.mjs';
import { Store } from '../../agent/src/store.mjs';
import { createApi, runOnce } from '../../runner/src/runner.mjs';
import { mock } from '../../runner/src/adapters/mock.mjs';

let failed = 0;
const ok = (c, m) => { console.log((c ? 'PASS ' : 'FAIL ') + m); if (!c) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', 'tools/php.ps1', ...a], { encoding: 'utf8', cwd: new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1') }).trim();
const BASE = process.env.WS || 'http://127.0.0.1:8765';
const [id, code] = php('tests/e2e/connect-tool.php', 'begin').split(' ');
const store = new Store(mkdtempSync(join(tmpdir(), 'interop-')));
const conn = new Connection({ store });
try {
  await conn.pair({ baseUrl: BASE, name: 'interop', code });
  ok(store.hasIdentity(), 'Pairing durch den Node-Agent erfolgreich (Zertifikat und Besitznachweis vom Server akzeptiert)');
  await conn.pair({ baseUrl: BASE, name: 'interop2', code }).then(() => ok(false, 'Code zweimal verwendbar'), () => ok(true, 'Code ist einmalig'));
  let c = await conn.check();
  ok(c.ok && c.status === 'pending', 'vor der Bestätigung meldet der Server „pending“');
  const pre = await createApi({ baseUrl: BASE, sign: conn.signer() })('/api/agent/jobs/claim');
  ok(pre.status === 401, 'vor der Bestätigung ist die Job-API gesperrt');
  php('tests/e2e/connect-tool.php', 'confirm', id);
  c = await conn.check();
  ok(c.ok && c.status === 'active' && c.scopes.includes('agent.claim'), 'Statusabfrage nach Bestätigung: aktiv mit Scopes');
  const api = createApi({ baseUrl: BASE, sign: conn.signer() });
  const claim = await api('/api/agent/jobs/claim');
  ok(claim.status === 200 && 'job' in claim.body, 'Job abholen über den gemeinsamen Runner-Client mit Connect-Signatur');
  // Voller Ablauf: Rechercheauftrag einreihen → Agent holt ihn ab → Mock-Adapter → age-Chiffrat hochladen → Prüfaufgabe, nichts veröffentlicht
  const age = await import('../../runner/node_modules/age-encryption/dist/index.js');
  const recipient = await age.identityToRecipient(await age.generateIdentity());
  const jobId = php('tests/e2e/connect-tool.php', 'research', recipient);
  ok(/^\d+$/.test(jobId), 'Rechercheauftrag eingereiht (Job ' + jobId + ')');
  const res = await runOnce({ api, adapters: { mock }, log: () => {} });
  const js = JSON.parse(php('tests/e2e/connect-tool.php', 'jobstate', jobId));
  ok(res !== 'idle', 'Agent hat den Auftrag abgeholt und verarbeitet (' + res + ')');
  ok(js.state === 'succeeded' && js.age && js.tasks === 1, 'Ergebnis liegt als age-Chiffrat vor, Prüfaufgabe angelegt');
  ok(js.newArticles === 0, 'es wurde nichts veröffentlicht oder als Artikel angelegt');
  php('tests/e2e/connect-tool.php', 'research-cleanup');
  ok((await runOnce({ api, adapters: { mock }, log: () => {} })) === 'idle', 'runOnce: keine Aufträge → idle');
  ok((await api('/api/agent/jobs/tick')).status === 403, 'Scheduler-Route bleibt verboten');
  const oldFp = conn.info().fingerprint;
  await conn.renew();
  ok(conn.info().fingerprint !== oldFp && (await conn.check()).ok && !store.hasOld(), 'Zertifikatserneuerung ohne Unterbrechung');
  ok((await api('/api/agent/jobs/claim')).status === 200, 'Anfragen mit neuem Schlüssel funktionieren');
  php('tests/e2e/connect-tool.php', 'revoke', id);
  ok((await api('/api/agent/jobs/claim')).status === 401, 'Widerruf wirkt sofort');
  const d = await conn.check();
  ok(!d.ok && /Abgelehnt/.test(d.error), 'Agent zeigt eine verständliche Meldung');
} finally { php('tests/e2e/connect-tool.php', 'remove', id); }
console.log(failed ? `\n${failed} FEHLER` : '\nalle bestanden');
process.exit(failed ? 1 : 0);
