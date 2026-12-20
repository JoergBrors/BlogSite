import test from 'node:test';
import assert from 'node:assert/strict';
import { validateSchedule, nextFire, latestFire, zonedToUtc, parseCron, iso } from '../src/schedule.mjs';

const ok = (s) => { const v = validateSchedule(s); assert.ok(v.ok, v.errors?.join()); return v.schedule; };
const T = (s) => Date.parse(s);

test('Validierung: Arten, Grenzen, Zeitzone, Cron', () => {
  assert.equal(validateSchedule({ kind: 'interval', minutes: 4 }).ok, false);
  assert.equal(validateSchedule({ kind: 'interval', minutes: 1441 }).ok, false);
  assert.equal(validateSchedule({ kind: 'daily', time: '25:00' }).ok, false);
  assert.equal(validateSchedule({ kind: 'daily', time: '09:00', timezone: 'Mars/Olympus' }).ok, false);
  assert.equal(validateSchedule({ kind: 'weekly', time: '09:00', weekday: 8 }).ok, false);
  assert.equal(validateSchedule({ kind: 'cron', cron: '* * * *' }).ok, false);
  assert.equal(validateSchedule({ kind: 'cron', cron: '61 * * * *' }).ok, false);
  assert.equal(validateSchedule({ kind: 'bogus' }).ok, false);
  assert.equal(ok({ kind: 'manual' }).kind, 'manual');
  assert.equal(ok({ kind: 'daily', time: '09:00' }).timezone, 'Europe/Berlin');
  assert.deepEqual(parseCron('*/15 8-10 * * 1-5').minutes, [0, 15, 30, 45]);
  assert.deepEqual([...parseCron('0 0 * * 1-7').dow].sort(), [0, 1, 2, 3, 4, 5, 6]);
});

test('Intervall: ausgerichtet auf UTC, nextFire/latestFire', () => {
  const s = ok({ kind: 'interval', minutes: 15 });
  assert.equal(iso(nextFire(s, T('2026-12-19T17:58:00Z'))), '2026-12-19T18:00:00.000Z');
  assert.equal(iso(nextFire(s, T('2026-12-19T18:00:00Z'))), '2026-12-19T18:15:00.000Z');
  assert.equal(iso(latestFire(s, T('2026-12-19T18:14:59Z'))), '2026-12-19T18:00:00.000Z');
  assert.equal(iso(latestFire(s, T('2026-12-19T18:15:00Z'))), '2026-12-19T18:15:00.000Z');
});

test('manual/event haben kein Fenster', () => {
  assert.equal(nextFire(ok({ kind: 'manual' }), 0), null);
  assert.equal(latestFire(ok({ kind: 'event' }), 0), null);
});

test('täglich in Europe/Berlin (Winter UTC+1, Sommer UTC+2)', () => {
  const s = ok({ kind: 'daily', time: '09:00' });
  assert.equal(iso(nextFire(s, T('2026-12-19T12:00:00Z'))), '2026-12-20T08:00:00.000Z');
  assert.equal(iso(nextFire(s, T('2026-07-01T00:00:00Z'))), '2026-07-01T07:00:00.000Z');
  assert.equal(iso(latestFire(s, T('2026-12-19T12:00:00Z'))), '2026-12-19T08:00:00.000Z');
});

test('täglich mit Wochentagen und wöchentlich', () => {
  const wk = ok({ kind: 'daily', time: '06:30', days: [1, 2, 3, 4, 5] });
  assert.equal(iso(nextFire(wk, T('2026-12-18T12:00:00Z'))), '2026-12-21T05:30:00.000Z'); // Fr → Mo
  const w = ok({ kind: 'weekly', time: '10:00', weekday: 7 });
  assert.equal(iso(nextFire(w, T('2026-12-19T12:00:00Z'))), '2026-12-20T09:00:00.000Z'); // Sa → So
});

test('Cron: Minutenraster, Tag/Wochentag-ODER, Monat', () => {
  const c = ok({ kind: 'cron', cron: '*/20 8-9 * * *', timezone: 'UTC' });
  assert.equal(iso(nextFire(c, T('2026-12-19T09:40:00Z'))), '2026-12-20T08:00:00.000Z');
  const dom = ok({ kind: 'cron', cron: '0 0 1,15 * 5', timezone: 'UTC' }); // 1., 15. ODER Freitag
  assert.equal(iso(nextFire(dom, T('2026-12-01T00:00:00Z'))), '2026-12-04T00:00:00.000Z');
  const feb = ok({ kind: 'cron', cron: '0 12 29 2 *', timezone: 'UTC' });
  assert.equal(iso(nextFire(feb, T('2026-12-19T00:00:00Z'))), '2028-02-29T12:00:00.000Z');
});

test('Sommerzeit: Lücke (Vorstellen) → erster gültiger Zeitpunkt, kein Ausfall', () => {
  assert.equal(iso(zonedToUtc(2026, 3, 29, 2, 30, 'Europe/Berlin')), '2026-03-29T01:00:00.000Z'); // 03:00 Ortszeit
  const s = ok({ kind: 'daily', time: '02:30' });
  assert.equal(iso(nextFire(s, T('2026-03-28T12:00:00Z'))), '2026-03-29T01:00:00.000Z');
  assert.equal(iso(nextFire(s, T('2026-03-29T01:00:00Z'))), '2026-03-30T00:30:00.000Z'); // danach wieder 02:30 CEST
});

test('Sommerzeit: doppelte Ortszeit (Zurückstellen) läuft nur einmal, beim ersten Auftreten', () => {
  assert.equal(iso(zonedToUtc(2026, 10, 25, 2, 30, 'Europe/Berlin')), '2026-10-25T00:30:00.000Z'); // CEST
  const s = ok({ kind: 'daily', time: '02:30' });
  assert.equal(iso(nextFire(s, T('2026-10-24T12:00:00Z'))), '2026-10-25T00:30:00.000Z');
  assert.equal(iso(nextFire(s, T('2026-10-25T00:30:00Z'))), '2026-10-26T01:30:00.000Z'); // kein zweites Mal um 01:30Z (CET)
  assert.equal(iso(latestFire(s, T('2026-10-25T01:45:00Z'))), '2026-10-25T00:30:00.000Z');
});

test('Intervall bleibt über Zeitumstellung stabil (UTC-Raster)', () => {
  const s = ok({ kind: 'interval', minutes: 60 });
  let t = T('2026-10-25T00:00:00Z'); const seen = [];
  for (let i = 0; i < 4; i++) { t = nextFire(s, t); seen.push(iso(t)); }
  assert.deepEqual(seen, ['2026-10-25T01:00:00.000Z', '2026-10-25T02:00:00.000Z', '2026-10-25T03:00:00.000Z', '2026-10-25T04:00:00.000Z']);
});

test('andere Zone mit halbstündigem Versatz (Asia/Kolkata)', () => {
  const s = ok({ kind: 'daily', time: '09:00', timezone: 'Asia/Kolkata' });
  assert.equal(iso(nextFire(s, T('2026-12-19T00:00:00Z'))), '2026-12-19T03:30:00.000Z');
});

test('Cron: Mindestabstand 5 Minuten', () => {
  for (const c of ['* * * * *', '*/2 * * * *', '0,3 9 * * *', '55-59 23 * * *']) assert.equal(validateSchedule({ kind: 'cron', cron: c, timezone: 'UTC' }).ok, false, c);
  for (const c of ['*/5 * * * *', '0 9 * * 1-5', '0,5 9 * * *', '59 23 * * *']) assert.equal(validateSchedule({ kind: 'cron', cron: c, timezone: 'UTC' }).ok, true, c);
});
