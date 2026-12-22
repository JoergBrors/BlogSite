// Bereiche der lokalen Oberfläche (Slice 6): zwölf Seiten mit gemeinsamer Navigation, ohne JSON-Pflicht und ohne Klartext-Zugangsdaten.
// Alle Werte werden mit `esc` maskiert; die Oberfläche enthält keine Skripte.
import { ROLES, ROLE_LABELS, isAdmin, mayAudit } from './auth.mjs';
import { agentsSection, describeSchedule } from './agents-ui.mjs';
import { mcpSection } from './gateway/mcp-ui.mjs';

export const AREAS = [
  ['uebersicht', 'Übersicht'], ['verbindungen', 'Verbindungen'], ['agenten', 'Komponenten'], ['zeitplaene', 'Zeitpläne'], ['laufend', 'Laufende Jobs'], ['historie', 'Laufhistorie'], ['aktivitaet', 'Aktivität und Befehle'],
  ['provider', 'Provider'], ['mcp-server', 'MCP-Server'], ['mcp-tools', 'MCP-Tools'], ['azure', 'Azure-Queue'], ['uebertragungen', 'Ausstehende Übertragungen'], ['zertifikate', 'Zertifikate'], ['benutzer', 'Benutzer und Berechtigungen'], ['diagnose', 'Diagnose'],
];
export const isArea = (a) => AREAS.some(([k]) => k === a);
/** Bereich, zu dem ein POST-Pfad gehört (Rücksprung nach der Aktion). */
export function areaOfPath(p) {
  if (p === '/renew') return 'zertifikate';
  if (p.startsWith('/auth/')) return 'benutzer';
  if (p.startsWith('/central/')) return 'verbindungen';
  if (['/pair', '/test', '/unpair'].includes(p)) return 'verbindungen';
  if (p === '/mcp/discover') return 'mcp-server';
  if (p.startsWith('/mcp/')) return 'mcp-tools';
  if (p.startsWith('/agents/')) return 'agenten';
  if (p.startsWith('/outbox/')) return 'uebertragungen';
  return 'uebersicht';
}

import { health } from './health.mjs';
const STATE = { scheduled: 'geplant', running: 'läuft', retry_wait: 'wartet auf Wiederholung', succeeded: 'erfolgreich', failed: 'fehlgeschlagen', cancelled: 'abgebrochen', skipped: 'übersprungen' };
const TRIGGER = { schedule: 'Zeitplan', manual: 'manuell', command: 'Befehl aus BlogSite' };
const TRANSFER = { none: '–', pending: 'wartet', delivered: 'übertragen', failed: 'fehlgeschlagen' };
const PROVIDER_KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'GOOGLE_API_KEY', 'AZURE_AI_API_KEY'];

export function renderArea(area, c) {
  const { auth, esc, row, i, runtime, definitions, gateway, sess, f, env, profile, version, edit, notice, diag, when, runtimeRows } = c;
  const ts = (ms) => (ms ? when(new Date(ms).toISOString()) : '–');
  const none = (t) => `<p>${esc(t)}</p>`;
  const sched = runtime?.sched;
  const runs = (where, limit) => (sched ? sched.db.all(`SELECT id, agent_key, state, trigger, attempts, max_attempts, available_ms, started_ms, finished_ms, error_code, cost_cents, transfer FROM runs ${where} ORDER BY id DESC LIMIT ${limit}`) : []);
  const isAdminOrOp = (role) => isAdmin(role) || ['operator', 'workload_admin'].includes(role);
  const ERRX = { cancelled: 'Der Lauf wurde angehalten.', agent_removed: 'Die Komponente wurde gelöscht, bevor der Lauf endete.', expired: 'Der Auftrag war abgelaufen.', timeout: 'Das Laufzeitlimit wurde überschritten.', provider_error: 'Der KI-Anbieter hat einen Fehler gemeldet.', budget: 'Das Kostenlimit wurde erreicht.' };
  /** Lauf-Analyse als Überlagerung (ADR-UX-006); nur Metadaten, nie Inhalte. */
  const runDialog = () => {
    const id = Number(c.runSel); if (!Number.isInteger(id) || id < 1 || !sched) return '';
    const r = sched.db.get('SELECT * FROM runs WHERE id = ?', id); if (!r) return '';
    const ob = sched.db.all('SELECT kind, state, attempts, last_error, next_ms FROM outbox WHERE run_key = ? ORDER BY id', r.run_key);
    const dur = r.started_ms && r.finished_ms ? Math.round((r.finished_ms - r.started_ms) / 1000) + ' s' : r.started_ms ? 'läuft noch' : '–';
    const obr = ob.map((o) => `<tr><td>${esc(o.kind === 'result' ? 'Ergebnis' : 'Ereignis')}</td><td>${esc(TRANSFER[o.state === 'delivered' ? 'delivered' : o.state === 'failed' ? 'failed' : 'pending'])}</td><td>${o.attempts}</td><td>${esc(o.last_error ?? '–')}</td></tr>`).join('');
    const hint = r.error_code ? (ERRX[r.error_code] ?? 'Der Code ist in der Dokumentation unter „Fehlerbehebung“ beschrieben.') : (r.state === 'succeeded' ? 'Kein Fehler.' : '–');
    return `<dialog class="overlay overlay-dialog" open aria-labelledby="dlg-run-t"><div class="dlg-wrap"><div class="overlay-head"><h3 id="dlg-run-t">Lauf ${r.id} analysieren</h3><a class="close" href="/?b=${area}" aria-label="Dialog schließen">Schließen</a></div>
<table>${row('Komponente', `<code>${esc(r.agent_key)}</code>`)}${row('Zustand', esc(STATE[r.state] ?? r.state))}${row('Auslöser', esc(TRIGGER[r.trigger] ?? r.trigger))}${row('Versuche', `${r.attempts} von ${r.max_attempts}`)}${row('Konfigurationsversion', String(r.config_version))}${row('Angelegt', esc(ts(r.created_ms)))}${row('Start', esc(ts(r.started_ms)))}${row('Ende', esc(ts(r.finished_ms)))}${row('Dauer', esc(dur))}${row('Fehlercode', esc(r.error_code ?? '–'))}${row('Bedeutung', esc(hint))}${row('Kosten', r.cost_cents == null ? 'unbekannt' : (r.cost_cents / 100).toFixed(2) + ' €')}${row('Übertragung', esc(TRANSFER[r.transfer] ?? r.transfer))}</table>
<h4>Übertragungen dieses Laufs</h4>${obr ? `<table><tr><th>Art</th><th>Zustand</th><th>Versuche</th><th>Letzter Fehler</th></tr>${obr}</table>` : none('Keine Übertragung vorhanden.')}
<p class="meta">Es werden nur Metadaten angezeigt, nie Ergebnisse oder Eingaben.</p>
<p class="dlg-foot"><a href="/?b=${area}">Schließen</a></p></div></dialog>`;
  };
  const runTable = (rows) => (rows.length ? `<table><tr><th>Komponente</th><th>Zustand</th><th>Auslöser</th><th>Versuche</th><th>Start</th><th>Ende</th><th>Fehlercode</th><th>Kosten</th><th>Übertragung</th><th>Aktionen</th></tr>${rows.map((r) =>
    `<tr><td><code>${esc(r.agent_key)}</code></td><td>${esc(STATE[r.state] ?? r.state)}${r.state === 'retry_wait' ? '<br><small>nächster Versuch ' + esc(ts(r.available_ms)) + '</small>' : ''}</td><td>${esc(TRIGGER[r.trigger] ?? r.trigger)}</td><td>${r.attempts}/${r.max_attempts}</td><td>${esc(ts(r.started_ms))}</td><td>${esc(ts(r.finished_ms))}</td><td>${esc(r.error_code ?? '–')}</td><td>${r.cost_cents == null ? 'unbekannt' : (r.cost_cents / 100).toFixed(2) + ' €'}</td><td>${esc(TRANSFER[r.transfer] ?? r.transfer)}</td><td><a href="/?b=${area}&amp;run=${r.id}" aria-label="Lauf ${r.id} analysieren">Analysieren</a>${['scheduled', 'running', 'retry_wait'].includes(r.state) && runtime && isAdminOrOp(sess.role) ? ' ' + f('/agents/cancel', 'Anhalten', 'sec', `<input type="hidden" name="id" value="${esc(r.agent_key)}"><input type="hidden" name="run" value="${r.id}"><input type="hidden" name="back" value="${area}">`) : ''}</td></tr>`).join('')}</table>${runDialog()}` : none('Keine Einträge.'));
  const centralSection = () => {
    if (!runtime) return '';
    const c = runtime.central.state(), tr = runtime.central.trusted();
    const label = { none: 'noch keine zentrale Konfiguration', synced: 'synchron', pending_approval: '<strong>wartet auf deine Freigabe</strong>', error: `<strong>Fehler</strong> (${esc(c.error ?? '')}${c.detail ? ': ' + esc(c.detail) : ''}); die letzte gültige Version bleibt aktiv` }[c.state] ?? esc(c.state);
    const kindL = { endpoint: 'Provider-Endpunkt', source: 'Quellen-Host', recipient: 'Empfängerschlüssel (öffentlich)', tool: 'MCP-Tool' };
    const gaps = c.gaps.map((g) => `<tr><td>${esc(kindL[g.kind])}</td><td><code>${esc(g.value)}</code>${g.workload ? ' (' + esc(g.workload) + ')' : ''}</td><td>${g.kind === 'tool' ? 'erst unter „MCP-Tools“ freigeben' : (isAdmin(sess.role) ? f('/central/approve', 'Freigeben', '', `<input type="hidden" name="kind" value="${esc(g.kind)}"><input type="hidden" name="value" value="${esc(g.value)}">`) : 'Administrator nötig')}</td></tr>`).join('');
    const trows = tr.map((t) => `<tr><td>${esc(kindL[t.kind])}</td><td><code>${esc(t.value)}</code></td><td>${isAdmin(sess.role) ? f('/central/revoke', 'Entziehen', 'sec', `<input type="hidden" name="kind" value="${esc(t.kind)}"><input type="hidden" name="value" value="${esc(t.value)}">`) : ''}</td></tr>`).join('');
    return `<h3>Zentrale Konfiguration</h3><table>${row('Angewendete Version', String(c.appliedVersion))}${row('Zustand', label)}</table>
${gaps ? `<p>BlogSite möchte folgende sicherheitskritische Werte verwenden. Bis du sie freigibst, läuft die bisherige Konfiguration weiter.</p><table><tr><th>Art</th><th>Wert</th><th>Aktion</th></tr>${gaps}</table>` : ''}
${trows ? `<h4>Lokal freigegeben</h4><table>${trows}</table>` : ''}`;
  };
  const notes = notice ? `<p class="n${notice.level === 'error' ? ' e' : ''}" role="${notice.level === 'error' ? 'alert' : 'status'}">${esc(notice.text)}</p>` : '';

  const cockpit = () => {
    const base = `<table>${row('Verbindung', i.paired ? 'gekoppelt mit ' + esc(i.baseUrl ?? '') : '<strong>nicht gekoppelt</strong> – siehe „Verbindungen“')}${row('Profil', esc(profile))}${row('Version', esc(version))}${runtime ? runtimeRows(runtime, row, esc) : ''}${row('MCP', gateway ? 'aktiv' : 'nicht aktiv')}</table>`;
    if (!runtime) return `<h2>Übersicht</h2>${notes}${base}`;
    const snaps = sched.snapshot(), m = runtime.metrics?.sample() ?? null, st = runtime.outbox.stats();
    let setup = 0, paused = 0, active = 0;
    const comps = snaps.map((a) => {
      const def = runtime.repo.get(a.key)?.def ?? {}, h = health(def);
      const state = a.paused ? ['warn', 'pausiert'] : h.state === 'setup_required' ? ['warn', '⚠ Einrichtung erforderlich'] : a.running ? ['ok', 'läuft gerade'] : ['ok', 'aktiv'];
      a.paused ? paused++ : h.state === 'setup_required' ? setup++ : active++;
      return `<tr><td><strong>${esc(a.key)}</strong>${runtime.repo.origin(a.key) === 'central' ? ' <span class="badge">zentral verwaltet</span>' : ''}</td><td><span class="st ${state[0]}">${esc(state[1])}</span></td><td>${esc(a.schedule ?? '–')}</td><td>${esc(a.next_run_utc ? when(a.next_run_utc) : '–')}</td><td>${esc(a.last_success_utc ? when(a.last_success_utc) : '–')}</td></tr>`;
    }).join('');
    const failed = sched.db.get("SELECT COUNT(*) AS n FROM runs WHERE state = 'failed' AND finished_ms > ?", Date.now() - 86400000)?.n ?? 0;
    const cs = runtime.central.state();
    const meter = (label, v) => `<div class="meter"><label for="m-${label}">${esc(label)}: <strong>${v === null || v === undefined ? 'nicht verfügbar' : v + ' %'}</strong></label>${v === null || v === undefined ? '' : `<progress id="m-${label}" max="100" value="${v}">${v} %</progress>`}</div>`;
    const tile = (cls, lab, val, sub) => `<div class="tile ${cls}"><div class="lab">${esc(lab)}</div><div class="val">${val}</div><div class="sub">${esc(sub)}</div></div>`;
    return `<h2>Agent Cockpit</h2>${notes}
<div class="tiles">${tile(i.paired ? 'ok' : 'warn', 'Verbindung', i.paired ? 'verbunden' : 'getrennt', i.paired ? 'Letzter Kontakt ' + (i.lastContact ?? '–') : 'Noch nicht gekoppelt')}
${tile(setup ? 'warn' : '', 'Komponenten', String(active), `aktiv · ${paused} pausiert${setup ? ' · ' + setup + ' mit Einrichtung erforderlich' : ''}`)}
${tile('', 'Laufende Jobs', String(snaps.filter((a) => a.running).length), 'gerade in Ausführung')}
${tile(failed ? 'bad' : '', 'Fehlgeschlagen (24 h)', String(failed), 'Läufe')}
${tile(st.failed ? 'warn' : '', 'Übertragungen', String(st.pending), `wartend · ${st.failed} fehlgeschlagen`)}
${tile(cs.state === 'synced' ? 'ok' : cs.state === 'none' ? '' : 'warn', 'Zentrale Konfiguration', cs.state === 'none' ? '–' : 'v' + cs.appliedVersion, cs.state === 'synced' ? 'synchron' : cs.state === 'pending_approval' ? 'wartet auf deine Freigabe' : cs.state === 'error' ? 'Fehler' : 'nicht vorhanden')}</div>
<h3>Ressourcen</h3><div class="meters">${meter('CPU', m?.cpu_pct)}${meter('Arbeitsspeicher', m?.mem_pct)}${meter('Speicher', m?.disk_pct)}</div>
<p class="meta">Betriebszeit ${m ? Math.floor(m.uptime_s / 3600) + ' h ' + Math.floor((m.uptime_s % 3600) / 60) + ' min' : 'nicht verfügbar'} · Diese Zahlen werden auch an BlogSite gemeldet (nur Technik, keine Inhalte).</p>
<h3>Komponenten</h3>${comps ? `<div class="scroll"><table><tr><th>Name</th><th>Status</th><th>Zeitplan</th><th>Nächster Lauf</th><th>Letzter Erfolg</th></tr>${comps}</table></div>` : none('Noch keine Komponenten. Lege sie zentral in BlogSite an oder unter „Komponenten“.')}
<h3>Details</h3>${base}`;
  };

  const pairForm = (re) => { const form = `<form method="post" action="/pair" autocomplete="off"><input type="hidden" name="csrf" value="${esc(sess.csrf)}">
<label for="u">BlogSite-Adresse</label><input id="u" name="url" type="url" required placeholder="https://blog.example" size="40" value="${re ? esc(i.baseUrl ?? '') : ''}">
<label for="n">Name dieser Installation</label><input id="n" name="name" maxlength="60" required value="${esc(re ? (i.name ?? 'docker-agent') : 'docker-agent')}">
<label for="c">Kopplungscode (aus BlogSite → Verbindungen)</label><input id="c" name="code" required autocomplete="off" spellcheck="false" size="40">
<p><button type="submit">${re ? 'Neu koppeln' : 'Koppeln'}</button></p></form><p>Der Code wird nicht gespeichert. Der private Schlüssel entsteht hier und verlässt diesen Rechner nie.</p>`;
    return re ? `<details><summary>Neu koppeln (bestehende Verbindung ersetzen)</summary><p>Mit einem neuen Kopplungscode wird dieser Agent neu eingerichtet: Es entsteht ein neuer Schlüssel. Schlägt die Kopplung fehl, bleibt die bisherige Verbindung unverändert. Die alte Verbindung in BlogSite danach bitte widerrufen oder entfernen.</p>${form}</details>` : `<h3>Mit BlogSite koppeln</h3>${form}`; };

  switch (area) {
    case 'verbindungen': return `<h2>Verbindungen</h2>${notes}<table>${row('BlogSite', esc(i.baseUrl ?? '–'))}${row('Name', esc(i.name ?? '–'))}${row('Status', i.paired ? 'gekoppelt' : 'nicht gekoppelt')}${row('Letzter Kontakt', esc(i.lastContact ?? '–'))}${row('Funktionen', esc(i.scopes.join(', ') || '–'))}</table>
${i.paired ? `<p>${f('/test', 'Verbindung testen')} ${f('/unpair', 'Entkoppeln', 'sec')}</p>` : ''}
${pairForm(i.paired)}${i.paired ? centralSection() : ''}`;
    case 'zertifikate': return `<h2>Zertifikate</h2>${notes}<table>${row('Fingerabdruck', i.fingerprint ? `<code>${esc(i.fingerprint)}</code>` : '–')}${row('Gültig bis', esc(i.certNotAfter ?? '–'))}</table>
${i.paired ? `<p>${f('/renew', 'Zertifikat erneuern')}</p><p>Der private Schlüssel bleibt in diesem Container und wird nie angezeigt.</p>` : none('Erst nach der Kopplung gibt es ein Zertifikat.')}`;
    case 'agenten': return definitions ? agentsSection(definitions, gateway?.registry ?? null, sess, f, esc, edit, runtime ? Object.fromEntries(sched.snapshot().map((s) => [s.key, s])) : {}) : '<h2>Komponenten</h2>' + none('Nicht verfügbar.');
    case 'zeitplaene': {
      const snaps = sched ? sched.snapshot() : [];
      const rows = snaps.map((s) => { const d = definitions?.getDef(s.key); return `<tr><td><strong>${esc(d?.name ?? s.key)}</strong><br><small><code>${esc(s.key)}</code></small></td><td>${esc(d ? describeSchedule(d.schedule) : '–')}</td><td>${s.paused ? '<strong>pausiert</strong>' : 'aktiv'}</td><td>${esc(s.next_run_utc ? when(s.next_run_utc) : '–')}</td><td>${esc(when(s.last_success_utc))}</td><td>${s.paused ? f('/agents/resume', 'Fortsetzen', 'sec', `<input type="hidden" name="id" value="${esc(s.key)}">`) : f('/agents/pause', 'Pausieren', 'sec', `<input type="hidden" name="id" value="${esc(s.key)}">`)}</td></tr>`; }).join('');
      return `<h2>Zeitpläne</h2><p>Der Scheduler läuft in diesem Container. Bearbeiten unter „Komponenten“.</p>${rows ? `<table><tr><th>Komponente</th><th>Zeitplan</th><th>Zustand</th><th>Nächster Lauf</th><th>Letzter Erfolg</th><th>Aktion</th></tr>${rows}</table>` : none('Noch keine Komponenten angelegt.')}`;
    }
    case 'laufend': return `<h2>Laufende Jobs</h2>${runTable(runs("WHERE state IN ('scheduled','running','retry_wait')", 100))}<p><small>„Anhalten“ bricht den Lauf ab (laufende Läufe werden unterbrochen, wartende sofort beendet). „Analysieren“ zeigt die Einzelheiten.</small></p>`;
    case 'historie': return `<h2>Laufhistorie</h2>${runTable(runs("WHERE state IN ('succeeded','failed','cancelled','skipped')", 50))}<p><small>Die letzten 50 abgeschlossenen Läufe. Ergebnisse selbst liegen nur als Chiffrat in BlogSite zur Prüfung.</small></p>`;
    case 'aktivitaet': {
      if (!runtime) return '<h2>Aktivität und Befehle</h2>' + none('Nicht verfügbar.');
      const CMD = { run_now: 'Jetzt ausführen', pause: 'Pausieren', resume: 'Fortsetzen', cancel_run: 'Lauf abbrechen', refresh_status: 'Status aktualisieren', request_diagnostics: 'Diagnose angefordert', publish_definition: 'Definition senden', 'provider.models': 'Modelle abrufen', 'azure.cert': 'Azure-Zertifikat erzeugen', probe: 'Test (probe)' };
      const ST = { applied: 'ausgeführt', rejected: 'abgelehnt', expired: 'abgelaufen' };
      const cmds = runtime.db.all('SELECT kind, agent_key, status, result_code, received_ms, applied_ms FROM commands ORDER BY received_ms DESC LIMIT 50');
      const cr = cmds.map((x) => `<tr><td>${esc(CMD[x.kind] ?? x.kind)}</td><td>${esc(x.agent_key ?? 'alle')}</td><td>${esc(ST[x.status] ?? x.status)}</td><td>${esc(x.result_code ?? '–')}</td><td>${esc(ts(x.received_ms))}</td><td>${esc(ts(x.applied_ms))}</td></tr>`).join('');
      const qe = runtime.db.all('SELECT at_ms, kind, detail FROM queue_events ORDER BY id DESC LIMIT 10').map((e) => `<tr><td>${esc(ts(e.at_ms))}</td><td>${esc(e.kind)}</td><td>${esc(e.detail)}</td></tr>`).join('');
      const au = auth?.audit && mayAudit(sess.role) ? `<h3>Lokale Aktionen (Anmeldungen, Änderungen)</h3><table><tr><th>Zeit</th><th>Wer</th><th>Aktion</th><th>Ergebnis</th></tr>${auth.audit.recent(25).map((a2) => `<tr><td>${esc(ts(a2.ts_ms))}</td><td>${esc(String(a2.actor ?? '–'))}</td><td>${esc(String(a2.action ?? ''))}</td><td>${esc(String(a2.outcome ?? ''))}</td></tr>`).join('')}</table>` : '';
      return `<h2>Aktivität und Befehle</h2><p>Hier siehst du, was BlogSite dieser Runtime aufgetragen hat und was lokal passiert ist. Es werden nur Art, Zustand und Zeit gespeichert, keine Inhalte.</p>
<h3>Steuerbefehle aus BlogSite (letzte 50)</h3>${cr ? `<div class="scroll"><table><tr><th>Befehl</th><th>Komponente</th><th>Zustand</th><th>Ergebnis</th><th>Empfangen</th><th>Ausgeführt</th></tr>${cr}</table></div>` : none('Noch keine Befehle empfangen.')}
<h3>Queue-Ereignisse (letzte 10)</h3>${qe ? `<table><tr><th>Zeit</th><th>Ereignis</th><th>Angabe</th></tr>${qe}</table><p><small>Mehr unter „Azure-Queue“.</small></p>` : none('Noch keine Queue-Ereignisse.')}${au}
<p><small>Läufe der Komponenten: „Laufende Jobs“ und „Laufhistorie“. Übertragungen an BlogSite: „Ausstehende Übertragungen“.</small></p>`;
    }
    case 'provider': {
      const profs = runtime?.central.state().providers ?? [], caps = runtime?.central.capabilities().secrets ?? {};
      const trusted = new Set((runtime?.central.trusted() ?? []).filter((t) => t.kind === 'endpoint').map((t) => t.value));
      const host = (e) => { try { return new URL(e).hostname.toLowerCase(); } catch { return String(e).toLowerCase(); } };
      const rows = profs.map((p) => `<tr><td><strong>${esc(p.name)}</strong></td><td>${esc(p.provider)}${p.model ? ' / ' + esc(p.model) : ''}</td><td>${esc((p.endpoints ?? []).join(', ') || 'Standard des Anbieters')}</td><td>${(p.endpoints ?? []).every((e) => trusted.has(host(e))) ? 'freigegeben' : '<strong>Freigabe fehlt</strong>'}</td><td>${p.secret_ref ? `<code>${esc(p.secret_ref)}</code>: ${caps[p.secret_ref] ? 'vorhanden' : '<strong>fehlt</strong>'}` : 'keine Referenz'}</td></tr>`).join('');
      return `<h2>Provider</h2><p>Zugangsdaten kommen ausschließlich lokal aus der Umgebung oder aus Docker-Secrets und werden nie angezeigt, gespeichert oder an BlogSite übertragen. BlogSite erfährt nur, ob eine Referenz vorhanden ist.</p>
<h3>Providerprofile aus BlogSite</h3>${rows ? `<table><tr><th>Profil</th><th>Anbieter</th><th>Endpunkte</th><th>Endpunkt-Freigabe</th><th>Secret</th></tr>${rows}</table><p>Ein Secret hinterlegst du als Umgebungsvariable <code>BLOGSITE_SECRET_&lt;REFERENZ&gt;</code> (Bindestriche als Unterstrich, Großbuchstaben) oder als Docker-Secret <code>/run/secrets/&lt;referenz&gt;</code>. Eigene Endpunkte gelten erst nach lokaler Freigabe unter „Verbindungen“ bzw. „Zentrale Konfiguration“.</p>` : none('Keine Profile zugewiesen.')}
<h3>Anbieter-Schlüssel dieser Installation</h3><table>${PROVIDER_KEYS.map((k) => row(esc(k), env[k] ? 'gesetzt' : 'nicht gesetzt')).join('')}</table>`;
    }
    case 'mcp-server': {
      if (!gateway) return '<h2>MCP-Server</h2>' + none('Nicht aktiv (Profil mcp oder all-in-one).');
      const disc = [...gateway.servers.values()].map((s) => `<tr><td><code>${esc(s.id)}</code></td><td>${esc(s.type === 'http' ? 'HTTP' : 'lokal (stdio)')}</td><td>${f('/mcp/discover', 'Tools erkennen', 'sec', `<input type="hidden" name="server" value="${esc(s.id)}">`)}</td></tr>`).join('');
      const wishes = runtime?.central.state().mcp ?? [], have = new Set([...gateway.servers.values()].map((s) => s.id)), appr = new Set(gateway.registry.list().filter((t) => t.status === 'approved').map((t) => t.key));
      const wrows = wishes.map((m) => `<tr><td><code>${esc(m.name)}</code></td><td>${m.url ? esc(m.url) : '–'}</td><td>${esc((m.tools ?? []).join(', ') || '–')}</td><td>${have.has(m.name) ? 'lokal konfiguriert' : '<strong>fehlt lokal</strong>'}; ${(m.tools ?? []).filter((t) => appr.has(`${m.name}/${t}`)).length}/${(m.tools ?? []).length} Tools freigegeben</td></tr>`).join('');
      return `<h2>MCP-Server</h2>${disc ? `<table><tr><th>Server</th><th>Art</th><th>Aktion</th></tr>${disc}</table>` : none('Keine MCP-Server konfiguriert (Datei mcp.json im Datenvolumen).')}
${wrows ? `<h3>Zentral gewünscht (BlogSite)</h3><p>Zugewiesene Komponenten möchten diese Server nutzen. Das ist nur ein Wunsch: Einrichtung, Tool-Freigabe, Limits und Netzschutz entscheidest und erzwingst du lokal.</p><table><tr><th>Server</th><th>Adresse</th><th>Gewünschte Tools</th><th>Lokaler Stand</th></tr>${wrows}</table>` : ''}`;
    }
    case 'mcp-tools': return gateway ? mcpSection(gateway, sess, f, esc) : '<h2>MCP-Tools</h2>' + none('Nicht aktiv (Profil mcp oder all-in-one).');
    case 'azure': {
      if (!runtime) return '<h2>Azure-Queue</h2>' + none('Nicht verfügbar.');
      const az = runtime.central.azureConfig?.(), w = runtime.qworker?.status?.() ?? {};
      const STATE = { unconfigured: 'Keine Verarbeitungsgruppe mit Queue zugewiesen', no_identity: 'Client-ID der Runtime-App fehlt in BlogSite', no_certificate: 'Zertifikat fehlt (in BlogSite „Zertifikat von der Runtime erzeugen lassen“)', polling: 'Fragt die Queue ab', error: 'Fehler beim Abfragen (Wiederholung mit Wartezeit)', idle: 'Wartet' };
      const jobs = runtime.db.all('SELECT job_id, op, state, code, updated_ms FROM job_inbox ORDER BY updated_ms DESC LIMIT 15');
      const tp = runtime.azureCert?.();
      const cform = (force, label, cls) => `<form method="post" action="/azure/zertifikat" class="inline"><input type="hidden" name="csrf" value="${esc(sess.csrf)}"><input type="hidden" name="force" value="${force}"><button class="${cls}" type="submit">${label}</button></form>`;
      const certActions = !isAdmin(sess.role) ? '' : `<p class="actions">${tp ? `<a href="/azure/zertifikat.cer" download>Öffentliches Zertifikat (.cer) herunterladen</a> ${cform(1, 'Zertifikat erneuern', 'sec')}` : cform(0, 'Zertifikat erzeugen', '')}</p>`;
      const cert = tp ? esc(tp.slice(0, 16)) + '…' : 'nicht vorhanden';
      const EVL = { poll_ok: 'Abfrage läuft', poll_error: 'Abfrage fehlgeschlagen', received: 'Nachrichten empfangen', job: 'Auftrag erhalten', discarded: 'Nachricht verworfen', job_done: 'Auftrag erledigt', job_failed: 'Auftrag fehlgeschlagen', job_poison: 'Auftrag abgebrochen (zu viele Versuche)' };
      const evs = runtime.db.all('SELECT at_ms, kind, detail, job_id FROM queue_events ORDER BY id DESC LIMIT 30');
      const evr = evs.map((e) => `<tr><td>${esc(new Date(e.at_ms).toISOString().replace('T', ' ').slice(0, 19))}</td><td>${esc(EVL[e.kind] ?? e.kind)}</td><td>${esc(e.detail)}</td><td>${e.job_id ? '<code>' + esc(e.job_id.slice(0, 10)) + '</code>' : ''}</td></tr>`).join('');
      const jr = jobs.map((j) => `<tr><td><code>${esc(j.job_id.slice(0, 10))}</code></td><td>${esc(j.op)}</td><td>${esc(j.state)}${j.code ? ' (' + esc(j.code) + ')' : ''}</td><td>${esc(new Date(j.updated_ms).toISOString())}</td></tr>`).join('');
      return `<h2>Azure-Queue</h2><p>Diese Runtime holt Aufträge mit einer eigenen Identität und einem lokal erzeugten Zertifikat. Der private Schlüssel verlässt diesen Rechner nie; Nachrichten enthalten nur eine Auftrags-ID, die Daten holt die Runtime verschlüsselt signiert bei BlogSite.</p>
<table>${row('Konto / Queue', az?.queue ? `<code>${esc(az.account)}</code> / <code>${esc(az.queue)}</code>` : '–')}${row('Client-ID', esc(az?.client_id ?? '–'))}${row('Zertifikat (SHA-256)', cert)}${row('Zustand', runtime.worker === false ? 'Dieses Profil führt keine Aufträge aus und fragt die Queue nicht ab. Starte den Agent mit dem Profil „worker“ oder „all-in-one“.' : esc(STATE[w.state] ?? w.state ?? '–'))}${row('Letzte erfolgreiche Anmeldung', w.lastAuthOk ? esc(new Date(w.lastAuthOk).toISOString()) : '–')}${row('Letzter Fehler', esc(w.lastError ?? '–'))}${row('Aktive Aufträge', String(w.active ?? 0))}</table>
<h3>Zertifikat dieser Runtime</h3><p>Das Zertifikat wird auf diesem Rechner erzeugt. Du lädst nur das <strong>öffentliche</strong> Zertifikat (.cer) herunter und lädst es in der Entra-App der Runtime unter „Zertifikate &amp; Geheimnisse“ hoch. Der private Schlüssel bleibt hier.</p>${certActions}
<h3>Letzte Queue-Ereignisse</h3>${evr ? `<table><tr><th>Zeit (UTC)</th><th>Ereignis</th><th>Angabe</th><th>Auftrag</th></tr>${evr}</table><p class="meta">Die letzten 30 von höchstens 200 Ereignissen. Nachrichteninhalte werden nie gespeichert.</p>` : none('Noch keine Ereignisse. Sie erscheinen, sobald die Runtime die Queue abfragt.')}
<h3>Zuletzt verarbeitete Aufträge</h3>${jr ? `<table><tr><th>Auftrag</th><th>Operation</th><th>Zustand</th><th>Zeit (UTC)</th></tr>${jr}</table>` : none('Noch keine Aufträge.')}`;
    }
    case 'uebertragungen': {
      if (!runtime) return '<h2>Ausstehende Übertragungen</h2>' + none('Nicht verfügbar.');
      const o = runtime.health().outbox;
      const list = [...runtime.outbox.list('pending', 50), ...runtime.outbox.list('failed', 50)];
      const rows = list.map((x) => `<tr><td>${esc(x.kind)}</td><td><code>${esc(x.agent_key ?? '–')}</code></td><td>${esc(x.state === 'failed' ? 'fehlgeschlagen' : 'wartet')}</td><td>${x.attempts}</td><td>${esc(x.state === 'failed' ? '–' : ts(x.next_ms))}</td><td>${esc(x.last_error ?? '–')}</td></tr>`).join('');
      return `<h2>Ausstehende Übertragungen</h2><p>${o.pending} wartend, ${o.failed} fehlgeschlagen. Nichts geht verloren: Ergebnisse bleiben hier gespeichert, bis BlogSite den Empfang bestätigt.</p>${rows ? `<table><tr><th>Art</th><th>Agent</th><th>Zustand</th><th>Versuche</th><th>Nächster Versuch</th><th>Letzter Fehler</th></tr>${rows}</table>` : ''}${o.failed ? `<p>${f('/outbox/retry', 'Fehlgeschlagene erneut versuchen')}</p>` : ''}`;
    }
    case 'benutzer': {
      if (!auth) return '<h2>Benutzer und Berechtigungen</h2>' + none('Nicht verfügbar.');
      const u = auth.users();
      const admin = isAdmin(sess.role);
      const list = u.list.length ? `<table><tr><th>Name</th><th>Kennung</th><th>Rolle</th></tr>${u.list.map((x) => `<tr><td>${esc(x.name ?? '–')}</td><td><code>${esc(x.oid)}</code></td><td>${esc(ROLE_LABELS[x.role] ?? x.role)}</td></tr>`).join('')}</table>` : none('Noch niemand zugeordnet (Einladung und Zuordnung in BlogSite unter „Agent-Benutzer“).');
      const audit = auth.audit && mayAudit(sess.role) ? `<h3>Letzte Aktionen</h3><table><tr><th>Zeit</th><th>Wer</th><th>Aktion</th><th>Ergebnis</th></tr>${auth.audit.recent(25).map((a) => `<tr><td>${esc(ts(a.ts_ms))}</td><td><code>${esc(a.actor)}</code></td><td>${esc(a.action)}</td><td>${esc(a.outcome)}</td></tr>`).join('')}</table>` : '';
      return `<h2>Benutzer und Berechtigungen</h2><table>${row('Persönliche Anmeldung', auth.configured() ? 'über BlogSite (Passwort und E-Mail-Sicherheitscode)' : 'nicht möglich – Runtime nicht gekoppelt')}${row('Start-Token', auth.loginActive() ? 'abgeschaltet' : 'aktiv (nur Ersteinrichtung)')}${row('Recovery-Zugang', auth.hasRecovery() ? 'eingerichtet' : 'nicht eingerichtet')}${row('Benutzerliste', u.lastOkMs ? (u.fresh ? 'aktuell, zuletzt bestätigt ' + esc(ts(u.lastOkMs)) : '<strong>veraltet</strong> (zuletzt ' + esc(ts(u.lastOkMs)) + '), nur Recovery') : 'noch nicht synchronisiert')}</table>
<h3>Zugelassene Personen</h3>${list}<p class="muted">Konten, Passwörter und Rollen werden zentral in BlogSite verwaltet. Passwörter und Hashes gelangen nie auf diese Runtime.</p>
${admin ? `<p>${f('/auth/recovery-set', auth.hasRecovery() ? 'Recovery-Passphrase neu erzeugen' : 'Recovery-Passphrase erzeugen', 'sec')}</p>` : ''}${audit}`;
    }
    case 'diagnose': return `<h2>Diagnose</h2><p>Ohne Geheimnisse. Auch unter <a href="/diagnose">/diagnose</a> als JSON.</p><pre>${esc(JSON.stringify(diag(), null, 2))}</pre>`;
    default: return cockpit();
  }
}
