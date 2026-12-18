// Restore-Übung (SEC-T09, SEC-T14, SEC-T22, USG-008): Schlüssel-Backup → Entwurf verschlüsseln und hochladen → DB-Backup →
// Wiederherstellung in neue (präfixierte) Tabellen → Entschlüsselung NUR mit der offline gesicherten Schlüsseldatei + Passphrase.
// Grenze: Es gibt lokal keinen zweiten Host/keine zweite Datenbank (blogsite_dev darf keine Datenbank anlegen); die Wiederherstellung läuft daher
// in leere Tabellen mit Präfix rt_ derselben Datenbank. Der echte Hostwechsel bleibt manuell zu üben.
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync, mkdirSync, rmSync, existsSync } from 'node:fs';
import { createVault, unlockVault } from '../../author-app/src/vault.js';

const BASE = process.argv[2] || 'http://127.0.0.1:8765';
mkdirSync('out', { recursive: true });
const results = []; let failed = 0;
const ok = (id, cond, msg) => { results.push({ id, ok: !!cond, msg }); console.log((cond ? 'PASS ' : 'FAIL ') + id + ' ' + msg); if (!cond) failed++; };
const php = (...a) => execFileSync('powershell', ['-File', '../../tools/php.ps1', ...a], { encoding: 'utf8' }).trim();
const phpFail = (...a) => { try { php(...a); return null; } catch (e) { return String(e.stderr || e.message); } };
const MARKER = 'RESTORE-MARKER-' + Math.random().toString(36).slice(2, 10).toUpperCase();
const PASS = 'Restore-Übung-Passphrase-2026';
const BACKUP = 'out/test-backup.jsonl';
if (existsSync(BACKUP)) rmSync(BACKUP);

try {
  /* 1) Autor erzeugt Schlüssel; die Schlüsseldatei ist die Offline-Kopie */
  const { wrappedIdentity, recipient } = await createVault(PASS);
  writeFileSync('out/offline-schluessel.age', wrappedIdentity);
  const vault = await unlockVault(wrappedIdentity, PASS);
  const text = `---\ntitle: "${MARKER}-TITEL"\n---\n${MARKER}-TEXT\n`;
  const cipher = await vault.encrypt(text);
  const [sid, csrf] = php('make-session.php', 'test-restore-author', 'BlogSite.Author').split(' ');
  const fd = new FormData(); fd.append('csrf', csrf); fd.append('draft', new Blob([cipher]), 'entwurf.age');
  const up = await fetch(BASE + '/workspace/entwuerfe', { method: 'POST', body: fd, redirect: 'manual', headers: { cookie: 'blogsite_dev=' + sid } });
  ok('SEC-T22', up.status === 302, 'Chiffrat auf den Server hochgeladen');

  const taskId = php('restore-seed.php', recipient); // Prüfaufgabe (zugewiesen), bekannter Benutzer, Benachrichtigungsprotokoll, MCP-Server // zuerst: es darf noch kein anderer Job wartend sein
  php('agent-prep.php', recipient); // aktiver Agent mit wartendem Job, damit die Sperre nach dem Restore echt geprüft wird
  /* 2) Backup */
  const b = JSON.parse(php('../../tools/backup.php', BACKUP));
  ok('SEC-T22', b.tables.drafts >= 1 && b.tables.articles >= 1 && /^[0-9a-f]{64}$/.test(b.sha256), `Backup erzeugt: ${Object.keys(b.tables).length} Tabellen, ${b.tables.drafts} Entwurf(würfe), ${b.tables.articles} öffentliche Artikel`);
  const raw = readFileSync(BACKUP, 'latin1');
  ok('SEC-T14', !raw.includes(MARKER) && !raw.includes(Buffer.from(MARKER).toString('hex')) && !raw.includes(Buffer.from(MARKER).toString('base64')), 'Backup enthält den Klartextmarker nicht (auch nicht hex/base64)');
  ok('SEC-T14', !/AGE-SECRET-KEY-1/.test(raw) && !raw.includes(Buffer.from('AGE-SECRET-KEY-1').toString('hex')), 'Backup enthält keinen privaten age-Schlüssel');
  ok('SEC-T14', !raw.includes('Mustermann') && !/@[a-z0-9-]+\.(org|net|com)/i.test(raw.replace(/https:\/\/mcp\.example\.org\/rpc/g, '')), 'Backup enthält keine Namen oder E-Mail-Adressen (Benutzerübersicht speichert nur Kennungen)');
  ok('SEC-T14', !/(DB_PASS|APP_SECRET|PRIVATE KEY)/.test(raw), 'Backup enthält keine Konfigurationsgeheimnisse');

  /* 3) Manipuliertes Backup wird vor jedem Schreibzugriff abgelehnt */
  const tampered = raw.replace('"articles"', '"artikel"');
  writeFileSync('out/test-backup-defekt.jsonl', tampered, 'latin1');
  const e1 = phpFail('../../tools/restore.php', 'out/test-backup-defekt.jsonl', '--prefix=rt_');
  ok('SEC-T22', /Prüfsumme/.test(e1 ?? '') && php('-r', 'echo 1;') === '1', 'Verändertes Backup wird abgelehnt (Prüfsumme)');
  const e2 = phpFail('../../tools/restore.php', 'out/test-backup-trunc.jsonl');
  ok('SEC-T22', e2 !== null, 'Fehlende Datei wird abgelehnt');
  writeFileSync('out/test-backup-trunc.jsonl', raw.split('\n').slice(0, 3).join('\n'), 'latin1');
  ok('SEC-T22', /unvollständig|Endmarke/.test(phpFail('../../tools/restore.php', 'out/test-backup-trunc.jsonl', '--prefix=rt_') ?? ''), 'Abgeschnittenes Backup wird abgelehnt');

  /* 4) Restore in leere Tabellen */
  const r = JSON.parse(php('../../tools/restore.php', BACKUP, '--prefix=rt_'));
  ok('SEC-T22', r.restored.articles === b.tables.articles && r.restored.drafts === b.tables.drafts && r.restored.article_sources === b.tables.article_sources, 'Zeilenzahlen aller Tabellen entsprechen dem Backup');
  ok('SEC-T22', /Zieltabelle .* existiert bereits/.test(phpFail('../../tools/restore.php', BACKUP, '--prefix=rt_') ?? ''), 'Zweiter Restore überschreibt nichts (Abbruch bei vorhandenen Tabellen)');
  const cmp = JSON.parse(php('restore-compare.php', 'rt_'));
  ok('SEC-T22', cmp.mismatch.length === 0, `Inhalt identisch (Prüfsummen je Tabelle): ${cmp.checked} Tabellen verglichen${cmp.mismatch.length ? ', abweichend: ' + cmp.mismatch.join(',') : ''}`);
  ok('SEC-T22', cmp.fk === true && cmp.agentsDisabled === true, 'Fremdschlüssel wiederhergestellt; aktiver Agent ist nach dem Restore deaktiviert (Abgleich externer Läufe vor Neustart)');
  ok('SEC-T22', ['review_tasks', 'known_users', 'notification_log', 'mcp_servers', 'agent_results'].every((t) => (b.tables[t] ?? 0) >= 1) && cmp.mismatch.length === 0, `Auch Prüfaufgaben, Benutzerübersicht, Benachrichtigungsprotokoll, MCP-Server und Ergebnisse sind gesichert und identisch (Aufgabe ${taskId}, zugewiesen: ${cmp.taskAssigned})`);
  ok('SEC-T22', cmp.taskAssigned === 'test-restore-editor' && cmp.taskOpen === true, 'Wiederhergestellte Prüfaufgabe ist offen und dem Redakteur zugewiesen (Zuweisung bleibt erhalten)');
  ok('SEC-T22', cmp.publicSearch >= 1, 'Öffentliche Artikel und Volltextindex funktionieren in der Wiederherstellung (FULLTEXT-Suche liefert Treffer)');

  /* 5) Entschlüsseln NUR mit der Offline-Kopie */
  const restoredCipher = Buffer.from(cmp.draftCipherB64, 'base64');
  const fromBackup = await unlockVault(new Uint8Array(readFileSync('out/offline-schluessel.age')), PASS);
  const plain = await fromBackup.decryptText(new Uint8Array(restoredCipher));
  ok('SEC-T09', plain.includes(MARKER + '-TEXT') && plain.includes(MARKER + '-TITEL'), 'Wiederhergestellter Entwurf lässt sich mit der Offline-Schlüsselkopie entschlüsseln');
  ok('SEC-T09', await unlockVault(new Uint8Array(readFileSync('out/offline-schluessel.age')), 'falsche-Passphrase-123').then(() => false, () => true), 'Falsche Passphrase entsperrt die Schlüsseldatei nicht');
  const other = await unlockVault((await createVault(PASS)).wrappedIdentity, PASS);
  ok('SEC-T09', await other.decryptText(new Uint8Array(restoredCipher)).then(() => false, () => true), 'Ein anderer (neu erzeugter) Schlüssel kann den Entwurf nicht entschlüsseln');
  const bad = new Uint8Array(restoredCipher); bad[bad.length - 4] ^= 1;
  ok('SEC-T09', await fromBackup.decryptText(bad).then(() => false, () => true), 'Manipuliertes Chiffrat wird auch nach dem Restore abgelehnt');
} finally {
  php('cleanup.php');
  for (const f of ['out/test-backup.jsonl', 'out/test-backup-defekt.jsonl', 'out/test-backup-trunc.jsonl', 'out/offline-schluessel.age']) if (existsSync(f)) rmSync(f);
  const sdir = '../../config/sessions';
  for (const f of (await import('node:fs')).readdirSync(sdir)) { try { if (readFileSync(sdir + '/' + f, 'utf8').includes('test-restore-')) rmSync(sdir + '/' + f); } catch { /* */ } }
}
writeFileSync('out/results-restore.json', JSON.stringify({ at: new Date().toISOString(), results }, null, 1));
console.log(failed ? `\n${failed} Prüfung(en) fehlgeschlagen` : '\nAlle Prüfungen bestanden');
process.exit(failed ? 1 : 0);
