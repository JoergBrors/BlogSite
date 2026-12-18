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

  /* Prüfaufgabe: Redakteur übernimmt das Ergebnis als eigenen Entwurf (Hauptserver 8765, simulierte Sitzungen) */
  const WS = 'http://127.0.0.1:8765';
  const mk = (oid, roles) => { const [sid, csrf] = php('make-session.php', oid, roles).split(' '); return { sid, csrf }; };
  const ed = mk('test-contract-editor', 'BlogSite.Editor'), au = mk('test-contract-author', 'BlogSite.Author');
  const page = (p, s) => fetch(WS + p, { headers: { cookie: 'blogsite_dev=' + s.sid }, redirect: 'manual' });
  const post = (p, s, f = {}) => fetch(WS + p, { method: 'POST', redirect: 'manual', headers: { cookie: 'blogsite_dev=' + s.sid, 'content-type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ csrf: s.csrf, ...f }) });
  ok((await page('/workspace/agenten', au)).status === 403, 'Autor sieht die Agenten-Ergebnisse nicht (403)');
  const html = await (await page('/workspace/agenten', ed)).text();
  const tid = (html.match(/\/workspace\/agenten\/(\d+)\/uebernehmen/) || [])[1];
  ok(!!tid && /Als Entwurf übernehmen/.test(html), 'Redakteur sieht die offene Prüfaufgabe');
  ok(/offene Prüfaufgabe/.test(await (await page('/workspace', ed)).text()), 'Redakteur sieht den Hinweis auf offene Prüfaufgaben im Arbeitsbereich');
  ok(!/offene Prüfaufgabe/.test(await (await page('/workspace', au)).text()), 'Autor sieht den Hinweis nicht');
  ok((await post(`/workspace/agenten/${tid}/uebernehmen`, au)).status === 403, 'Autor kann nichts übernehmen (403)');
  ok((await fetch(`${WS}/workspace/agenten/${tid}/uebernehmen`, { method: 'POST', redirect: 'manual', headers: { cookie: 'blogsite_dev=' + ed.sid } })).status === 403, 'Übernahme ohne CSRF-Token abgelehnt');
  const ed2 = mk('test-contract-editor2', 'BlogSite.Editor');
  ok((await post(`/workspace/agenten/${tid}/zuweisen`, au)).status === 403, 'Autor kann nichts zuweisen (403)');
  ok((await post(`/workspace/agenten/${tid}/zuweisen`, ed)).status === 302, 'Redakteur weist sich die Aufgabe zu');
  await post(`/workspace/agenten/${tid}/uebernehmen`, ed2);
  ok(!/<code>[0-9A-Z]{26}<\/code>/.test(await (await page('/workspace/entwuerfe', ed2)).text()), 'Zweiter Redakteur kann eine fremd zugewiesene Aufgabe nicht übernehmen');
  ok(/einer anderen Person zugewiesen/.test(await (await page('/workspace/agenten', ed2)).text()), 'Zuweisung ist für den zweiten Redakteur sichtbar');
  ok((await post(`/workspace/agenten/${tid}/uebernehmen`, ed)).status === 302, 'Redakteur übernimmt das Ergebnis');
  const list = await (await page('/workspace/entwuerfe', ed)).text();
  const draftId = (list.match(/<code>([0-9A-Z]{26})<\/code>/) || [])[1];
  ok(!!draftId, 'Übernommener Entwurf erscheint in der eigenen Entwurfsliste');
  const dl = new Uint8Array(await (await page(`/workspace/entwuerfe/${draftId}/chiffrat`, ed)).arrayBuffer());
  const own = new Decrypter(); own.addIdentity(identity);
  ok(/ai_generated: true/.test(await own.decrypt(dl, 'text')), 'Entwurf lässt sich lokal entschlüsseln und ist als KI-generiert gekennzeichnet');
  ok((await page(`/workspace/entwuerfe/${draftId}/chiffrat`, au)).status === 404, 'Anderer Autor kann den Entwurf nicht laden (404)');
  await post(`/workspace/agenten/${tid}/uebernehmen`, ed);
  ok(((await (await page('/workspace/entwuerfe', ed)).text()).match(/<code>[0-9A-Z]{26}<\/code>/g) || []).length === 1, 'Zweite Übernahme erzeugt keinen zweiten Entwurf');
} finally {
  execFileSync('taskkill', ['/PID', String(server.pid), '/T', '/F'], { stdio: 'ignore' });
  php('agent-check.php', 'cleanup');
  php('cleanup.php');
  for (const f of (await import('node:fs')).readdirSync('../../config/sessions')) { try { if (readFileSync('../../config/sessions/' + f, 'utf8').includes('test-contract-')) (await import('node:fs')).rmSync('../../config/sessions/' + f); } catch { /* */ } }
}
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
