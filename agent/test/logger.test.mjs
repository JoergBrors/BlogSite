import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readdirSync, readFileSync, writeFileSync, existsSync, mkdirSync, chmodSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { gunzipSync } from 'node:zlib';
import { Logger, sanitize } from '../src/logger.mjs';

const D = 86_400_000, T0 = Date.parse('2026-12-20T10:00:00Z');
const mk = (o = {}) => { const dir = o.dir ?? mkdtempSync(join(tmpdir(), 'lg-')); const c = { t: o.t ?? T0 }; const l = new Logger({ level: 'info', dir, now: () => c.t, flushMs: 3_600_000, ...o }); return { dir, c, l }; };
const files = (dir) => readdirSync(dir).sort();

test('off schreibt nichts und legt nichts an; ungültige Ebene = off', () => {
  const { dir, l } = mk({ level: 'off', dir: join(mkdtempSync(join(tmpdir(), 'lg-')), 'x') });
  l.info('run.start', { a: 1 }); l.flush(); assert.equal(existsSync(dir), false);
  assert.equal(new Logger({ level: 'laut', dir }).on, false);
  assert.equal(Logger.fromEnv({}, '/data').on, false, 'Standard aus');
  assert.equal(Logger.fromEnv({ AGENT_LOG: 'INFO' }, '/data').dir.replace(/\\/g, '/'), '/data/logs');
  const c = Logger.fromEnv({ AGENT_LOG: 'debug   # Kommentar', AGENT_LOG_KEEP_DAYS: '2 # x', AGENT_LOG_MAX_MB: '7', AGENT_LOG_DIR: '' }, mkdtempSync(join(tmpdir(), 'lg-')));
  assert.deepEqual([c.level, c.keepDays, c.maxBytes], ['debug', 2, 7 * 1048576], 'angehängte Kommentare verfälschen den Wert nicht'); c.close();
});

test('Ebenen: info schreibt keine debug-Ereignisse, debug beide', () => {
  const a = mk(); a.l.info('run.start', { n: 1 }); a.l.debug('llm.attempt', { n: 2 }); a.l.flush();
  const t = readFileSync(join(a.dir, files(a.dir)[0]), 'utf8'); assert.match(t, /run\.start/); assert.doesNotMatch(t, /llm\.attempt/);
  const b = mk({ level: 'debug' }); b.l.debug('llm.attempt', { n: 2 }); b.l.trace('llm.x', { n: 3 }); b.l.flush();
  assert.match(readFileSync(join(b.dir, files(b.dir)[0]), 'utf8'), /llm\.attempt[\s\S]*llm\.x/);
});

test('Inhaltsfrei: nur Zahlen, Wahrheitswerte und kurze Wörter; Texte, Schlüssel, Adressen, Objekte werden verworfen', () => {
  const s = sanitize({ ms: 12.34567, ok: true, code: 'provider_error', prompt: 'Schreibe einen Artikel über Commvault', key: 'sk-ant-api03-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', url: 'https://example.org/a?token=geheim', nested: { a: 1 }, list: [1], 'bad key': 1, nan: NaN, und: undefined });
  assert.deepEqual(s, { ms: 12.346, ok: true, code: 'provider_error' });
  const { dir, l } = mk(); l.info('run.end', { prompt: 'Geheimer Text mit Leerzeichen', token: 'abcdefghijklmnopqrstuvwxyz123456', ms: 5 }); l.info('Ungültig Name', { ms: 1 }); l.flush();
  const t = readFileSync(join(dir, files(dir)[0]), 'utf8');
  assert.doesNotMatch(t, /Geheim|abcdefgh|Ungültig/); assert.equal(t.trim().split('\n').length, 1); assert.equal(JSON.parse(t).ms, 5);
});

test('Tageswechsel: Vortag wird gzip-komprimiert und das Original gelöscht; Inhalt bleibt lesbar', () => {
  const { dir, c, l } = mk(); l.info('run.start', { n: 1 }); l.flush();
  assert.deepEqual(files(dir), ['agent-2026-12-20.log']);
  c.t += D; l.info('run.start', { n: 2 }); l.flush();
  assert.deepEqual(files(dir), ['agent-2026-12-20.log.gz', 'agent-2026-12-21.log']);
  assert.match(gunzipSync(readFileSync(join(dir, 'agent-2026-12-20.log.gz'))).toString(), /"n":1/);
});

test('Aufbewahrung: höchstens 3 Tage (heute + 2); ältere Dateien und verwaiste Temp-Dateien werden gelöscht', () => {
  const { dir, c, l } = mk();
  for (let i = 0; i < 7; i++) { l.info('run.start', { n: i }); l.flush(); if (i < 6) c.t += D; } // Tage 20 bis 26, heute = 26
  l.tick();
  assert.deepEqual(files(dir), ['agent-2026-12-24.log.gz', 'agent-2026-12-25.log.gz', 'agent-2026-12-26.log']);
  writeFileSync(join(dir, 'agent-2026-12-25.log.gz.tmp'), 'x'); writeFileSync(join(dir, 'fremd.txt'), 'bleibt'); l.maintain();
  assert.ok(!files(dir).some((n) => n.endsWith('.tmp'))); assert.ok(files(dir).includes('fremd.txt'), 'fremde Dateien bleiben unberührt');
});

test('KEEP_DAYS wird auf 1–3 begrenzt (auch bei größeren Werten und Unsinn)', () => {
  assert.equal(new Logger({ level: 'info', dir: mkdtempSync(join(tmpdir(), 'lg-')), keepDays: 30 }).keepDays, 3);
  assert.equal(new Logger({ level: 'info', dir: mkdtempSync(join(tmpdir(), 'lg-')), keepDays: 0 }).keepDays, 1);
  assert.equal(new Logger({ level: 'info', dir: mkdtempSync(join(tmpdir(), 'lg-')), keepDays: 'x' }).keepDays, 3);
  const { dir, c, l } = mk({ keepDays: 1 }); l.info('a', { n: 1 }); l.flush(); c.t += D; l.info('a', { n: 2 }); l.flush(); assert.deepEqual(files(dir), ['agent-2026-12-21.log']);
});

test('Aufräumung beim Start (Altbestand) und durch tick() bei Tageswechsel ohne neue Ereignisse', () => {
  const dir = mkdtempSync(join(tmpdir(), 'lg-'));
  for (const d of ['2026-12-10', '2026-12-18', '2026-12-19']) writeFileSync(join(dir, `agent-${d}.log`), '{"n":1}\n');
  const { l, c } = mk({ dir });
  assert.deepEqual(files(dir), ['agent-2026-12-18.log.gz', 'agent-2026-12-19.log.gz'], 'Start räumt auf: Alter 2026-12-10 weg, Rest komprimiert');
  assert.ok(!files(dir).includes('agent-2026-12-10.log') && !files(dir).includes('agent-2026-12-10.log.gz'));
  c.t += 3 * D; l.tick(); assert.deepEqual(files(dir), [], 'nach 3 weiteren Tagen ist alles verfallen');
});

test('Größenlimit je Tag: danach genau eine Schlussmeldung, keine weiteren Zeilen; am Folgetag wieder frei', () => {
  const { dir, c, l } = mk({ maxMb: 0.0005 }); // ≈ 524 Byte
  for (let i = 0; i < 50; i++) l.info('run.start', { n: i, pad: 1 }); l.flush();
  const t = readFileSync(join(dir, files(dir)[0]), 'utf8'); assert.equal((t.match(/log\.capped/g) ?? []).length, 1); assert.ok(t.length < 1500);
  c.t += D; l.info('run.start', { n: 99 }); l.flush(); assert.ok(files(dir).some((n) => n === 'agent-2026-12-21.log'));
});

test('Schreibfehler stoppen den Agenten nicht (Verzeichnis ist eine Datei); danach geht es weiter', () => {
  const base = mkdtempSync(join(tmpdir(), 'lg-')); const blocked = join(base, 'logs'); writeFileSync(blocked, 'ich bin eine Datei');
  const l = new Logger({ level: 'info', dir: blocked, now: () => T0, flushMs: 3_600_000 });
  assert.doesNotThrow(() => { l.info('run.start', { n: 1 }); l.flush(); l.maintain(); l.tick(); l.close(); });
  assert.equal(l.status().files, 0);
});

test('status zeigt Dateien und Größe; Neustart am selben Tag hängt an', () => {
  const { dir, l } = mk(); l.info('a', { n: 1 }); l.flush();
  const l2 = new Logger({ level: 'info', dir, now: () => T0, flushMs: 3_600_000 }); l2.info('a', { n: 2 }); l2.flush();
  assert.equal(readFileSync(join(dir, files(dir)[0]), 'utf8').trim().split('\n').length, 2);
  const s = l2.status(); assert.deepEqual([s.enabled, s.level, s.files, s.keepDays], [true, 'info', 1, 3]); assert.ok(s.bytes > 0);
  assert.deepEqual(new Logger({ level: 'off', dir }).status(), { enabled: false, level: 'off', keepDays: 3, maxMb: 50, files: 0, bytes: 0 });
});
