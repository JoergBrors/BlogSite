// HTML-Abschnitt „Agenten“ der lokalen Oberfläche: grafischer Editor für deklarative Definitionen. Keine Skripte, alle Werte maskiert.
import { PROVIDERS } from './definition.mjs';
import { KINDS, DEFAULT_TZ } from './schedule.mjs';

const KIND_LABEL = { manual: 'nur manuell', interval: 'Intervall', daily: 'täglich', weekly: 'wöchentlich', cron: 'Cron-Ausdruck', event: 'Ereignis (nur per Befehl)' };
const DAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
const when = (iso) => (iso ? iso.replace('T', ' ').slice(0, 16) + ' UTC' : '–');

export function describeSchedule(s) {
  switch (s?.kind) {
    case 'interval': return `alle ${s.minutes} min`;
    case 'daily': return `täglich ${s.time} (${s.timezone})${s.days?.length === 7 ? '' : ', ' + (s.days ?? []).map((d) => DAYS[d - 1]).join(' ')}`;
    case 'weekly': return `wöchentlich ${DAYS[s.weekday - 1]} ${s.time} (${s.timezone})`;
    case 'cron': return `Cron „${s.cron}“ (${s.timezone})`;
    case 'event': return 'nur per Befehl';
    default: return 'nur manuell';
  }
}

export function agentsSection(store, registry, sess, f, esc, edit = null, snaps = {}) {
  const hidden = (n, v) => `<input type="hidden" name="${n}" value="${esc(v)}">`;
  const approved = (registry?.list() ?? []).filter((t) => t.status === 'approved');
  const cur = edit ? store.getDef(edit) : null;
  const rows = store.list().map(({ id, def, paused, origin }) => {
    const central = origin === 'central';
    const sn = snaps[id];
    const state = paused ? '<strong>pausiert</strong>' : (sn?.running ? 'läuft' : 'bereit');
    return `<tr><td><strong>${esc(def.name)}</strong> ${central ? '<span class="badge">zentral verwaltet</span> ' : ''}· ${state}<br><small><code>${esc(id)}</code> · ${esc(def.provider)}${def.model ? ' / ' + esc(def.model) : ''} · ${esc(describeSchedule(def.schedule))} · max. ${esc(def.maxCostEur)} € · ${def.sources.length} Quellen · ${def.tools.length} Tools${def.recipients.length ? '' : ' · <strong>kein age-Empfänger – nicht lauffähig</strong>'}<br>
Nächster Lauf: ${esc(sn?.next_run_utc ? when(sn.next_run_utc) : '–')} · letzter Start: ${esc(when(sn?.last_started_utc))} · letzter Erfolg: ${esc(when(sn?.last_success_utc))}${sn?.last_error ? ' · letzter Fehler: ' + esc(sn.last_error) : ''}${sn?.pending_transfers ? ` · ${sn.pending_transfers} Übertragung(en) offen` : ''}</small></td>
<td>${central ? '<small>Konfiguration nur in BlogSite änderbar</small> ' : `<a href="/?edit=${encodeURIComponent(id)}#editor">Bearbeiten</a> `}${f('/agents/run', 'Jetzt ausführen', '', hidden('id', id))} ${paused ? f('/agents/resume', 'Fortsetzen', 'sec', hidden('id', id)) : f('/agents/pause', 'Pausieren', 'sec', hidden('id', id))}
${sn?.running ? f('/agents/cancel', 'Abbrechen', 'sec', hidden('id', id)) : ''} ${def.sources.length ? f('/agents/probe', 'Quellen prüfen', 'sec', hidden('id', id)) : ''} ${central ? '' : f('/agents/delete', 'Löschen', 'sec', hidden('id', id))}</td></tr>`;
  }).join('');
  const v = (k, d = '') => esc(cur?.[k] ?? d);
  const sc = cur?.schedule ?? { kind: 'manual' };
  const opt = (arr, sel, label = (x) => x) => arr.map((p) => `<option value="${esc(p)}"${p === sel ? ' selected' : ''}>${esc(label(p))}</option>`).join('');
  const toolBoxes = approved.length ? approved.map((t) => `<label><input type="checkbox" name="tools" value="${esc(t.key)}"${cur?.tools?.includes(t.key) ? ' checked' : ''}> ${esc(t.key)}</label>`).join('<br>') : '<small>Keine freigegebenen Tools (zuerst unter „MCP-Tools“ freigeben).</small>';
  const dayBoxes = DAYS.map((d, i) => `<label class="day"><input type="checkbox" name="schedule_days" value="${i + 1}"${(sc.days ?? [1, 2, 3, 4, 5, 6, 7]).includes(i + 1) ? ' checked' : ''}> ${d}</label>`).join('');
  return `<h2 id="editor">Komponenten</h2>
<p>Komponenten laufen in diesem Container nach eigenem Zeitplan. Sie liefern Ergebnisse als age-Chiffrat zur Prüfung und veröffentlichen nie. Private Inhalte gehen nicht an Anbieter. Zugangsdaten kommen nur aus der Umgebung des Containers.</p>
<table>${rows || '<tr><td>Noch keine Komponenten angelegt.</td></tr>'}</table>
<p class="actions"><a class="button" href="#dlg-komponente">Neue Komponente …</a></p>
<dialog class="overlay overlay-dialog" id="dlg-komponente" aria-labelledby="dlg-komponente-t"${cur ? ' open' : ''}><div class="dlg-wrap"><div class="overlay-head"><h3 id="dlg-komponente-t">${cur ? 'Komponente bearbeiten' : 'Neue Komponente'}</h3><a class="close" href="/?b=agenten" aria-label="Dialog schließen">Schließen</a></div>
<form method="post" action="/agents/save">${hidden('csrf', sess.csrf)}
<label for="a-id">Kennung (a–z, 0–9, Bindestrich, höchstens 27 Zeichen)</label><input id="a-id" name="id" required pattern="[a-z0-9][a-z0-9-]{1,26}" value="${esc(edit ?? '')}"${cur ? ' readonly' : ''}>
<label for="a-name">Name</label><input id="a-name" name="name" required maxlength="80" value="${v('name')}">
<label for="a-task">Aufgabe (ein Satz)</label><input id="a-task" name="task" required maxlength="200" value="${v('task')}">
<label for="a-instr">Anweisungen</label><textarea id="a-instr" name="instructions" required maxlength="8000" rows="6" class="wide">${v('instructions')}</textarea>
<label for="a-prov">Anbieter</label><select id="a-prov" name="provider">${opt(PROVIDERS, cur?.provider)}</select>
<label for="a-model">Modell / Bereitstellung (optional)</label><input id="a-model" name="model" maxlength="80" value="${v('model')}">
<label for="a-src">Quellen (je Zeile eine https-Adresse)</label><textarea id="a-src" name="sources" rows="3" class="wide">${esc((cur?.sources ?? []).join('\n'))}</textarea>
<fieldset><legend>Tools (nur freigegebene)</legend>${toolBoxes}</fieldset>
<label for="a-rec">Ergebnis verschlüsseln für (öffentliche age-Schlüssel, je Zeile einer, age1…)</label><textarea id="a-rec" name="recipients" rows="2" spellcheck="false" class="wide">${esc((cur?.recipients ?? []).join('\n'))}</textarea>
<fieldset><legend>Zeitplan</legend>
<label for="s-kind">Art</label><select id="s-kind" name="schedule_kind">${opt(KINDS.filter((k) => k !== 'event'), sc.kind, (k) => KIND_LABEL[k])}</select>
<label for="s-min">Intervall: Minuten (5–1440)</label><input id="s-min" name="schedule_minutes" type="number" min="5" max="1440" value="${esc(sc.minutes ?? 60)}">
<label for="s-time">Täglich/wöchentlich: Uhrzeit (HH:MM)</label><input id="s-time" name="schedule_time" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" placeholder="09:00" value="${esc(sc.time ?? '')}">
<label>Täglich: Wochentage</label><div>${dayBoxes}</div>
<label for="s-wd">Wöchentlich: Wochentag</label><select id="s-wd" name="schedule_weekday">${opt([1, 2, 3, 4, 5, 6, 7], sc.weekday ?? 1, (d) => DAYS[d - 1])}</select>
<label for="s-cron">Cron (5 Felder: Minute Stunde Tag Monat Wochentag)</label><input id="s-cron" name="schedule_cron" placeholder="0 9 * * 1-5" value="${esc(sc.cron ?? '')}">
<label for="s-tz">Zeitzone (IANA)</label><input id="s-tz" name="schedule_tz" value="${esc(sc.timezone ?? DEFAULT_TZ)}">
<label for="a-catch">Verpasste Läufe nachholen bis (Minuten, 0 = nie)</label><input id="a-catch" name="catchupMinutes" type="number" min="0" max="1440" value="${v('catchupMinutes', 120)}">
</fieldset>
<label for="a-cost">Kostenlimit je Lauf (€, 0–100)</label><input id="a-cost" name="maxCostEur" type="number" step="0.01" min="0" max="100" value="${v('maxCostEur', 1)}">
<label for="a-costd">Kostenlimit je Tag (€, 0 = keins)</label><input id="a-costd" name="maxCostEurPerDay" type="number" step="0.01" min="0" max="1000" value="${v('maxCostEurPerDay', 0)}">
<label for="a-rt">Laufzeitlimit (Sekunden, 10–3600)</label><input id="a-rt" name="maxRuntimeSeconds" type="number" min="10" max="3600" value="${v('maxRuntimeSeconds', 300)}">
<label for="a-att">Versuche (1–10)</label><input id="a-att" name="maxAttempts" type="number" min="1" max="10" value="${v('maxAttempts', 3)}">
<label for="a-conc">Parallele Läufe (1–5, Standard 1)</label><input id="a-conc" name="concurrency" type="number" min="1" max="5" value="${v('concurrency', 1)}">
<label><input type="checkbox" name="review" checked> Ergebnis geht zur menschlichen Prüfung (Pflicht, Agenten veröffentlichen nie)</label>
<p class="dlg-foot"><a href="/?b=agenten">Abbrechen</a> <button type="submit">Speichern</button></p></form></div></dialog>`;
}
