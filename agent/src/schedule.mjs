// Zeitplan-Engine (ADR-AGENT-003). Reine Funktionen: UTC-Millisekunden hinein, UTC-Millisekunden heraus. Keine Abhängigkeiten.
// Sommerzeit: eine nicht existierende Ortszeit läuft zum ersten gültigen Zeitpunkt danach, eine doppelte Ortszeit läuft einmal (erstes Auftreten).
const MIN = 60_000;
const DAY = 86_400_000;
export const KINDS = ['manual', 'interval', 'daily', 'weekly', 'cron', 'event'];
export const DEFAULT_TZ = 'Europe/Berlin';

const fmts = new Map();
const fmtOf = (tz) => { let f = fmts.get(tz); if (!f) { f = new Intl.DateTimeFormat('en-GB', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric' }); fmts.set(tz, f); } return f; };

export function validTimezone(tz) { try { fmtOf(tz); return typeof tz === 'string' && tz.length <= 64; } catch { return false; } }

/** Versatz der Zeitzone zu UTC in Minuten zum Zeitpunkt ms. */
export function offsetMin(ms, tz) {
  const s = Math.floor(ms / 1000) * 1000;
  const p = Object.fromEntries(fmtOf(tz).formatToParts(new Date(s)).filter((x) => x.type !== 'literal').map((x) => [x.type, Number(x.value)]));
  return Math.round((Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) - s) / MIN);
}

/** Ortszeit (y, Monat 1–12, Tag, Stunde, Minute) in Zone tz → UTC-ms. Lücke → erster gültiger Zeitpunkt danach; doppelt → erstes Auftreten. */
export function zonedToUtc(y, mo, d, h, mi, tz) {
  const naive = Date.UTC(y, mo - 1, d, h, mi);
  const before = offsetMin(naive - DAY, tz), after = offsetMin(naive + DAY, tz);
  const c = [];
  for (const o of new Set([before, after])) { const t = naive - o * MIN; if (offsetMin(t, tz) === o) c.push(t); }
  if (c.length) return Math.min(...c);
  let lo = naive - before * MIN - 4 * 3_600_000, hi = naive - before * MIN + 4 * 3_600_000; // Übergang liegt in diesem Fenster
  while (hi - lo > MIN) { const mid = lo + Math.floor((hi - lo) / 2 / MIN) * MIN; if (offsetMin(mid, tz) === after) hi = mid; else lo = mid; }
  return hi;
}

function field(src, lo, hi, name) {
  const out = new Set();
  for (const part of String(src).split(',')) {
    const m = /^(\*|(\d{1,2})(?:-(\d{1,2}))?)(?:\/(\d{1,2}))?$/.exec(part.trim());
    if (!m) throw new Error(`${name}: ungültiger Ausdruck`);
    const step = m[4] ? Number(m[4]) : 1;
    let a = m[1] === '*' ? lo : Number(m[2]), b = m[1] === '*' ? hi : (m[3] !== undefined ? Number(m[3]) : (m[4] ? hi : a));
    if (step < 1 || a < lo || b > hi || a > b) throw new Error(`${name}: Wert außerhalb ${lo}–${hi}`);
    for (let v = a; v <= b; v += step) out.add(v);
  }
  return out;
}

/** Cron-Ausdruck mit 5 Feldern (Minute Stunde Tag Monat Wochentag; Wochentag 0/7 = Sonntag). Keine Namen, keine Sekunden. */
export function parseCron(expr) {
  const f = String(expr).trim().split(/\s+/);
  if (f.length !== 5) throw new Error('Cron: genau 5 Felder (Minute Stunde Tag Monat Wochentag)');
  const dow = new Set([...field(f[4], 0, 7, 'Wochentag')].map((v) => v % 7)); // 0 und 7 = Sonntag, auch in Bereichen wie 1-7
  return { minutes: [...field(f[0], 0, 59, 'Minute')].sort((a, b) => a - b), hours: [...field(f[1], 0, 23, 'Stunde')].sort((a, b) => a - b),
    dom: field(f[2], 1, 31, 'Tag'), months: field(f[3], 1, 12, 'Monat'), dow, domAny: f[2] === '*', dowAny: f[4] === '*' };
}

/** Kleinster Abstand (Minuten) zwischen zwei Auslösezeiten innerhalb eines Tages (inkl. Tageswechsel). */
export function cronMinGap(c) {
  const t = c.hours.flatMap((h) => c.minutes.map((m) => h * 60 + m)).sort((a, b) => a - b);
  let gap = 1440 + t[0] - t.at(-1);
  for (let i = 1; i < t.length; i++) gap = Math.min(gap, t[i] - t[i - 1]);
  return t.length === 1 ? 1440 : gap;
}

function toSpec(s) {
  if (s.kind === 'daily' || s.kind === 'weekly') {
    const [h, m] = s.time.split(':').map(Number);
    const dows = s.kind === 'weekly' ? [s.weekday % 7] : (s.days ?? [1, 2, 3, 4, 5, 6, 7]).map((x) => x % 7);
    return { minutes: [m], hours: [h], dom: field('*', 1, 31, ''), months: field('*', 1, 12, ''), dow: new Set(dows), domAny: true, dowAny: dows.length === 7 };
  }
  return parseCron(s.cron);
}

/** Prüft und normalisiert. @returns {{ok:boolean, errors:string[], schedule?:object}} */
export function validateSchedule(s) {
  const e = [];
  if (!s || typeof s !== 'object' || Array.isArray(s)) return { ok: false, errors: ['Zeitplan fehlt'] };
  if (!KINDS.includes(s.kind)) return { ok: false, errors: ['Zeitplanart ungültig'] };
  const out = { kind: s.kind };
  if (s.kind !== 'manual' && s.kind !== 'event') {
    out.timezone = s.timezone ?? DEFAULT_TZ;
    if (!validTimezone(out.timezone)) e.push('Zeitzone ungültig');
  }
  if (s.kind === 'interval') { if (!Number.isInteger(s.minutes) || s.minutes < 5 || s.minutes > 1440) e.push('Intervall: 5–1440 Minuten'); else out.minutes = s.minutes; }
  if (s.kind === 'daily' || s.kind === 'weekly') {
    if (typeof s.time !== 'string' || !/^([01]\d|2[0-3]):[0-5]\d$/.test(s.time)) e.push('Uhrzeit im Format HH:MM nötig'); else out.time = s.time;
    if (s.kind === 'daily') {
      const days = s.days ?? [1, 2, 3, 4, 5, 6, 7];
      if (!Array.isArray(days) || !days.length || days.some((x) => !Number.isInteger(x) || x < 1 || x > 7)) e.push('Wochentage 1 (Mo) bis 7 (So)'); else out.days = [...new Set(days)].sort();
    } else if (!Number.isInteger(s.weekday) || s.weekday < 1 || s.weekday > 7) e.push('Wochentag 1 (Mo) bis 7 (So)'); else out.weekday = s.weekday;
  }
  if (s.kind === 'cron') { try { const c = parseCron(s.cron); if (cronMinGap(c) < 5) e.push('Cron: Mindestabstand zwischen zwei Läufen sind 5 Minuten'); out.cron = String(s.cron).trim(); } catch (x) { e.push(x.message); } }
  return e.length ? { ok: false, errors: e } : { ok: true, errors: [], schedule: out };
}

const isTimed = (s) => ['daily', 'weekly', 'cron'].includes(s.kind);

function dayParts(dayUtc) { const d = new Date(dayUtc); return [d.getUTCFullYear(), d.getUTCMonth() + 1, d.getUTCDate(), d.getUTCDay()]; }
function dayMatches(spec, [, mo, d, dow]) {
  if (!spec.months.has(mo)) return false;
  const a = spec.dom.has(d), b = spec.dow.has(dow);
  return spec.domAny && spec.dowAny ? true : spec.domAny ? b : spec.dowAny ? a : (a || b); // Standard-Cron: beide eingeschränkt → ODER
}
function dayFires(spec, tz, dayUtc) {
  const p = dayParts(dayUtc);
  if (!dayMatches(spec, p)) return [];
  const out = new Set();
  for (const h of spec.hours) for (const m of spec.minutes) out.add(zonedToUtc(p[0], p[1], p[2], h, m, tz));
  return [...out].sort((a, b) => a - b);
}
const localDay = (ms, tz) => { const o = offsetMin(ms, tz) * MIN; const d = new Date(ms + o); return Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate()); };

/** Nächstes Fenster strikt nach afterMs (UTC-ms) oder null (manual/event/ungültig). */
export function nextFire(s, afterMs) {
  if (s.kind === 'interval') { const step = s.minutes * MIN; return (Math.floor(afterMs / step) + 1) * step; }
  if (!isTimed(s)) return null;
  const spec = toSpec(s), tz = s.timezone ?? DEFAULT_TZ;
  const start = localDay(afterMs, tz) - DAY;
  for (let i = 0; i < 400 + 366 * 4; i++) { const t = dayFires(spec, tz, start + i * DAY).find((x) => x > afterMs); if (t !== undefined) return t; }
  return null;
}

/** Jüngstes Fenster höchstens gleich atMs (UTC-ms) oder null. */
export function latestFire(s, atMs) {
  if (s.kind === 'interval') { const step = s.minutes * MIN; return Math.floor(atMs / step) * step; }
  if (!isTimed(s)) return null;
  const spec = toSpec(s), tz = s.timezone ?? DEFAULT_TZ;
  const start = localDay(atMs, tz) + DAY;
  for (let i = 0; i < 400 + 366 * 4; i++) { const f = dayFires(spec, tz, start - i * DAY); for (let j = f.length - 1; j >= 0; j--) if (f[j] <= atMs) return f[j]; }
  return null;
}

export const iso = (ms) => new Date(ms).toISOString();
