// Testet die Testauswertung selbst gegen synthetische Fehlerfälle (F-33/F-34/F-35/F-36): sie darf nie fälschlich PASS melden.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { evalStep, aggregate, freshness, parseNode, parsePhpunit, STATUS } from '../../tools/capabilities/evaluate.mjs';

const NODE_OK = 'ℹ tests 3\nℹ pass 3\nℹ fail 0\nℹ cancelled 0\nℹ skipped 0\nℹ todo 0\n';
const node = (o) => evalStep({ kind: 'node', ...o });

test('node: sauberer Lauf ist PASS', () => assert.equal(node({ exit: 0, stdout: NODE_OK }).status, 'PASS'));
test('node: Fehlschlag mit Exit 1 ist FAIL', () => assert.equal(node({ exit: 1, stdout: 'ℹ pass 2\nℹ fail 1\nℹ skipped 0\n' }).status, 'FAIL'));
test('node: Exit 1 ohne lesbaren Bericht ist FAIL', () => assert.equal(node({ exit: 1, stdout: 'boom' }).status, 'FAIL'));
test('node: Exit 0 ohne lesbaren Bericht ist FAIL (nicht interpretierbar)', () => assert.equal(node({ exit: 0, stdout: 'irgendwas' }).status, 'FAIL'));
test('node: Exit 1 trotz „fail 0" ist FAIL (unerwarteter Exit-Code)', () => assert.equal(node({ exit: 1, stdout: NODE_OK }).status, 'FAIL'));
test('node: Exit 0 trotz fail>0 ist FAIL', () => assert.equal(node({ exit: 0, stdout: 'ℹ pass 1\nℹ fail 1\n' }).status, 'FAIL'));
test('node: abgebrochene Tests sind FAIL', () => assert.equal(node({ exit: 0, stdout: 'ℹ pass 2\nℹ fail 0\nℹ cancelled 1\n' }).status, 'FAIL'));
test('node: 0 Tests ist FAIL, nicht PASS', () => assert.equal(node({ exit: 0, stdout: 'ℹ pass 0\nℹ fail 0\n' }).status, 'FAIL'));
test('node: übersprungene Tests ergeben SKIP, nicht PASS', () => assert.equal(node({ exit: 0, stdout: 'ℹ pass 2\nℹ fail 0\nℹ skipped 1\n' }).status, 'SKIP'));
test('Timeout, Signal, Prozessfehler und fehlender Exit-Code sind FAIL', () => {
  assert.equal(node({ exit: null, error: { code: 'ETIMEDOUT' }, stdout: NODE_OK }).status, 'FAIL');
  assert.equal(node({ exit: null, signal: 'SIGKILL', stdout: NODE_OK }).status, 'FAIL');
  assert.equal(node({ exit: 0, error: { code: 'ENOENT' }, stdout: NODE_OK }).status, 'FAIL');
  assert.equal(node({ exit: null, stdout: NODE_OK }).status, 'FAIL');
});
test('phpunit: OK, Fehler, Skips, unlesbar', () => {
  const p = (o) => evalStep({ kind: 'phpunit', ...o });
  assert.equal(p({ exit: 0, stdout: 'OK (12 tests, 30 assertions)' }).status, 'PASS');
  assert.equal(p({ exit: 1, stdout: 'Tests: 5, Assertions: 9, Failures: 1.' }).status, 'FAIL');
  assert.equal(p({ exit: 2, stdout: 'Tests: 5, Assertions: 9, Errors: 1.' }).status, 'FAIL');
  assert.equal(p({ exit: 0, stdout: 'OK, but some tests were skipped!\nTests: 5, Assertions: 9, Skipped: 2.' }).status, 'SKIP');
  assert.equal(p({ exit: 0, stdout: 'PHP Fatal error' }).status, 'FAIL');
  assert.equal(p({ exit: 255, stdout: 'OK (3 tests, 3 assertions)' }).status, 'FAIL');
  assert.deepEqual(parsePhpunit('OK (12 tests, 30 assertions)'), { pass: 12, fail: 0, skip: 0, cancelled: 0 });
});
test('script: erwarteter Exit, unerwarteter Exit, Zusammenfassung', () => {
  const s = (o) => evalStep({ kind: 'script', ...o });
  assert.equal(s({ exit: 0 }).status, 'PASS');
  assert.equal(s({ exit: 3 }).status, 'FAIL');
  assert.equal(s({ exit: 3, okExit: [0, 3] }).status, 'PASS');
  assert.equal(s({ exit: 0, summary: /(\d+) PASS, (\d+) FAIL/, stdout: '9 PASS, 0 FAIL' }).pass, 9);
  assert.equal(s({ exit: 0, summary: /(\d+) PASS, (\d+) FAIL/, stdout: '9 PASS, 2 FAIL' }).status, 'FAIL');
  assert.equal(s({ exit: 0, summary: /(\d+) PASS, (\d+) FAIL/, stdout: 'nichts' }).status, 'FAIL');
  assert.equal(s({ exit: 0, summary: /(\d+) PASS, (\d+) FAIL/, stdout: '0 PASS, 0 FAIL' }).status, 'FAIL');
});
test('F-34: READY ist nie PASS, BLOCKED ist nie PASS', () => {
  const c = { kind: 'script', blockedIfOutput: /BLOCKED/, readyIfOutput: /READY/ };
  const ready = evalStep({ ...c, exit: 0, stdout: 'Cloud-Lauf: READY' }); assert.equal(ready.status, 'READY'); assert.equal(ready.pass, 0);
  const blocked = evalStep({ ...c, exit: 0, stdout: 'BLOCKED' }); assert.equal(blocked.status, 'BLOCKED'); assert.equal(blocked.pass, 0);
  assert.equal(evalStep({ ...c, exit: 1, stdout: 'READY' }).status, 'FAIL');
});
test('F-36: Aggregation – schlechtester Status gewinnt, blockierte Prüfungen werden vollständig gezählt', () => {
  const a = aggregate([{ status: 'PASS', pass: 10 }, { status: 'BLOCKED', pass: 5, blocked: 4 }, { status: 'PASS', pass: 3, blocked: 1 }]);
  assert.deepEqual(a, { status: 'BLOCKED', pass: 18, fail: 0, skip: 0, blocked: 5 });
  assert.equal(aggregate([{ status: 'PASS', pass: 1 }, { status: 'FAIL', fail: 1 }, { status: 'BLOCKED', blocked: 1 }]).status, 'FAIL');
  assert.equal(aggregate([{ status: 'PASS', pass: 1 }, { status: 'SKIP', skip: 1 }]).status, 'SKIP');
  assert.equal(aggregate([{ status: 'PASS', pass: 1 }, { status: 'READY' }]).status, 'READY');
  assert.equal(aggregate([]).status, 'FAIL', 'keine Schritte ist kein PASS');
});
test('F-35: Ergebnisse sind an Commit, Arbeitsbaum und Fixture-Version gebunden', () => {
  const now = { commit: 'a'.repeat(40), workingTree: 'clean', fixtureVersion: 'f1' };
  const e = { provenance: { ...now } };
  assert.equal(freshness(e, now).stale, false);
  assert.equal(freshness({ provenance: { ...now, commit: 'b'.repeat(40) } }, now).stale, true);
  assert.equal(freshness({ provenance: { ...now, workingTree: 'dirty:abc' } }, now).stale, true);
  assert.equal(freshness({ provenance: { ...now, fixtureVersion: 'f2' } }, now).stale, true);
  assert.equal(freshness({}, now).stale, true);
});
test('Statuswerte sind vollständig und getrennt', () => assert.deepEqual(STATUS, ['PASS', 'FAIL', 'SKIP', 'BLOCKED', 'MANUAL', 'READY', 'STALE']));
test('parseNode liest Zähler', () => assert.deepEqual(parseNode(NODE_OK), { pass: 3, fail: 0, skip: 0, cancelled: 0 }));
