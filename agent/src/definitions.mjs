// Formularwerte → Definitionsobjekt. Speicherung erfolgt in SQLite (repo.mjs, ADR-AGENT-005); es gibt keinen zweiten Konfigurationsspeicher.

/** Formularwerte → Definitionsobjekt (ein Feld je Zeile für Quellen und Empfänger, Mehrfachauswahl für Tools). */
export function fromForm(form) {
  const num = (k) => { const v = form.get(k); return v === null || v === '' ? undefined : Number(v); };
  const lines = (k) => (form.get(k) ?? '').split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
  const kind = form.get('schedule_kind') || 'manual';
  const schedule = { kind, timezone: (form.get('schedule_tz') ?? '').trim() || undefined };
  if (kind === 'interval') schedule.minutes = num('schedule_minutes');
  if (kind === 'daily' || kind === 'weekly') schedule.time = form.get('schedule_time') ?? '';
  if (kind === 'daily') schedule.days = form.getAll('schedule_days').map(Number);
  if (kind === 'weekly') schedule.weekday = num('schedule_weekday');
  if (kind === 'cron') schedule.cron = form.get('schedule_cron') ?? '';
  for (const k of Object.keys(schedule)) if (schedule[k] === undefined) delete schedule[k];
  const o = { name: (form.get('name') ?? '').trim(), task: (form.get('task') ?? '').trim(), instructions: form.get('instructions') ?? '', description: (form.get('description') ?? '').trim() || undefined,
    provider: form.get('provider') ?? '', model: (form.get('model') ?? '').trim() || undefined, sources: lines('sources'), tools: form.getAll('tools'), schedule, recipients: lines('recipients'),
    catchupMinutes: num('catchupMinutes'), maxAttempts: num('maxAttempts'), concurrency: num('concurrency'),
    maxCostEur: num('maxCostEur'), maxCostEurPerDay: num('maxCostEurPerDay'), maxRuntimeSeconds: num('maxRuntimeSeconds'), review: form.get('review') === 'on' };
  for (const k of Object.keys(o)) if (o[k] === undefined) delete o[k];
  return o;
}
