import test from 'node:test';
import assert from 'node:assert/strict';
import { Metrics } from '../src/metrics.mjs';

test('Messwerte: nur technische Zahlen im gültigen Bereich, keine Inhalte', () => {
  const m = new Metrics({ dataDir: '.', running: () => 2, now: () => 1000 });
  const s = m.sample();
  assert.deepEqual(Object.keys(s).sort(), ['cpu_pct', 'disk_pct', 'mem_pct', 'running_jobs', 'uptime_s']);
  for (const k of ['cpu_pct', 'mem_pct', 'disk_pct']) assert.ok(s[k] === null || (Number.isInteger(s[k]) && s[k] >= 0 && s[k] <= 100), k);
  assert.equal(s.running_jobs, 2);
});

test('Messwerte: nicht lesbarer Speicherpfad ergibt „nicht verfügbar“ (null), nie 0', () => {
  assert.equal(new Metrics({ dataDir: '/gibt/es/nicht/xyz' }).sample().disk_pct, null);
});
