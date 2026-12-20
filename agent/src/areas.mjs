// Bereiche der lokalen Oberfläche (Slice 6): zwölf Seiten mit gemeinsamer Navigation, ohne JSON-Pflicht und ohne Klartext-Zugangsdaten.
// Alle Werte werden mit `esc` maskiert; die Oberfläche enthält keine Skripte.
import { agentsSection, describeSchedule } from './agents-ui.mjs';
import { mcpSection } from './gateway/mcp-ui.mjs';

export const AREAS = [
  ['uebersicht', 'Übersicht'], ['verbindungen', 'Verbindungen'], ['agenten', 'Agenten'], ['zeitplaene', 'Zeitpläne'], ['laufend', 'Laufende Jobs'], ['historie', 'Laufhistorie'],
  ['provider', 'Provider'], ['mcp-server', 'MCP-Server'], ['mcp-tools', 'MCP-Tools'], ['uebertragungen', 'Ausstehende Übertragungen'], ['zertifikate', 'Zertifikate'], ['benutzer', 'Benutzer und Berechtigungen'], ['diagnose', 'Diagnose'],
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
  const runTable = (rows) => (rows.length ? `<table><tr><th>Agent</th><th>Zustand</th><th>Auslöser</th><th>Versuche</th><th>Start</th><th>Ende</th><th>Fehlercode</th><th>Kosten</th><th>Übertragung</th></tr>${rows.map((r) =>
    `<tr><td><code>${esc(r.agent_key)}</code></td><td>${esc(STATE[r.state] ?? r.state)}${r.state === 'retry_wait' ? '<br><small>nächster Versuch ' + esc(ts(r.available_ms)) + '</small>' : ''}</td><td>${esc(TRIGGER[r.trigger] ?? r.trigger)}</td><td>${r.attempts}/${r.max_attempts}</td><td>${esc(ts(r.started_ms))}</td><td>${esc(ts(r.finished_ms))}</td><td>${esc(r.error_code ?? '–')}</td><td>${r.cost_cents == null ? 'unbekannt' : (r.cost_cents / 100).toFixed(2) + ' €'}</td><td>${esc(TRANSFER[r.transfer] ?? r.transfer)}</td></tr>`).join('')}</table>` : none('Keine Einträge.'));
  const centralSection = () => {
    if (!runtime) return '';
    const c = runtime.central.state(), tr = runtime.central.trusted();
    const label = { none: 'noch keine zentrale Konfiguration', synced: 'synchron', pending_approval: '<strong>wartet auf deine Freigabe</strong>', error: `<strong>Fehler</strong> (${esc(c.error ?? '')}${c.detail ? ': ' + esc(c.detail) : ''}); die letzte gültige Version bleibt aktiv` }[c.state] ?? esc(c.state);
    const kindL = { endpoint: 'Provider-Endpunkt', source: 'Quellen-Host', tool: 'MCP-Tool' };
    const gaps = c.gaps.map((g) => `<tr><td>${esc(kindL[g.kind])}</td><td><code>${esc(g.value)}</code>${g.workload ? ' (' + esc(g.workload) + ')' : ''}</td><td>${g.kind === 'tool' ? 'erst unter „MCP-Tools“ freigeben' : (sess.role === 'admin' ? f('/central/approve', 'Freigeben', '', `<input type="hidden" name="kind" value="${esc(g.kind)}"><input type="hidden" name="value" value="${esc(g.value)}">`) : 'Administrator nötig')}</td></tr>`).join('');
    const trows = tr.map((t) => `<tr><td>${esc(kindL[t.kind])}</td><td><code>${esc(t.value)}</code></td><td>${sess.role === 'admin' ? f('/central/revoke', 'Entziehen', 'sec', `<input type="hidden" name="kind" value="${esc(t.kind)}"><input type="hidden" name="value" value="${esc(t.value)}">`) : ''}</td></tr>`).join('');
    return `<h3>Zentrale Konfiguration</h3><table>${row('Angewendete Version', String(c.appliedVersion))}${row('Zustand', label)}</table>
${gaps ? `<p>BlogSite möchte folgende sicherheitskritische Werte verwenden. Bis du sie freigibst, läuft die bisherige Konfiguration weiter.</p><table><tr><th>Art</th><th>Wert</th><th>Aktion</th></tr>${gaps}</table>` : ''}
${trows ? `<h4>Lokal freigegeben</h4><table>${trows}</table>` : ''}`;
  };
  const notes = notice ? `<p class="n${notice.level === 'error' ? ' e' : ''}" role="${notice.level === 'error' ? 'alert' : 'status'}">${esc(notice.text)}</p>` : '';

  switch (area) {
    case 'verbindungen': return `<h2>Verbindungen</h2>${notes}<table>${row('BlogSite', esc(i.baseUrl ?? '–'))}${row('Name', esc(i.name ?? '–'))}${row('Status', i.paired ? 'gekoppelt' : 'nicht gekoppelt')}${row('Letzter Kontakt', esc(i.lastContact ?? '–'))}${row('Funktionen', esc(i.scopes.join(', ') || '–'))}</table>
${i.paired ? `<p>${f('/test', 'Verbindung testen')} ${f('/unpair', 'Entkoppeln', 'sec')}</p>${centralSection()}` : `<h3>Mit BlogSite koppeln</h3>
<form method="post" action="/pair" autocomplete="off"><input type="hidden" name="csrf" value="${esc(sess.csrf)}">
<label for="u">BlogSite-Adresse</label><input id="u" name="url" type="url" required placeholder="https://blog.example" size="40">
<label for="n">Name dieser Installation</label><input id="n" name="name" maxlength="60" required value="docker-agent">
<label for="c">Kopplungscode (aus BlogSite → Verbindungen)</label><input id="c" name="code" required autocomplete="off" spellcheck="false" size="40">
<p><button type="submit">Koppeln</button></p></form><p>Der Code wird nicht gespeichert. Der private Schlüssel entsteht hier und verlässt diesen Rechner nie.</p>`}`;
    case 'zertifikate': return `<h2>Zertifikate</h2>${notes}<table>${row('Fingerabdruck', i.fingerprint ? `<code>${esc(i.fingerprint)}</code>` : '–')}${row('Gültig bis', esc(i.certNotAfter ?? '–'))}</table>
${i.paired ? `<p>${f('/renew', 'Zertifikat erneuern')}</p><p>Der private Schlüssel bleibt in diesem Container und wird nie angezeigt.</p>` : none('Erst nach der Kopplung gibt es ein Zertifikat.')}`;
    case 'agenten': return definitions ? agentsSection(definitions, gateway?.registry ?? null, sess, f, esc, edit, runtime ? Object.fromEntries(sched.snapshot().map((s) => [s.key, s])) : {}) : '<h2>Agenten</h2>' + none('Nicht verfügbar.');
    case 'zeitplaene': {
      const snaps = sched ? sched.snapshot() : [];
      const rows = snaps.map((s) => { const d = definitions?.getDef(s.key); return `<tr><td><strong>${esc(d?.name ?? s.key)}</strong><br><small><code>${esc(s.key)}</code></small></td><td>${esc(d ? describeSchedule(d.schedule) : '–')}</td><td>${s.paused ? '<strong>pausiert</strong>' : 'aktiv'}</td><td>${esc(s.next_run_utc ? when(s.next_run_utc) : '–')}</td><td>${esc(when(s.last_success_utc))}</td><td>${s.paused ? f('/agents/resume', 'Fortsetzen', 'sec', `<input type="hidden" name="id" value="${esc(s.key)}">`) : f('/agents/pause', 'Pausieren', 'sec', `<input type="hidden" name="id" value="${esc(s.key)}">`)}</td></tr>`; }).join('');
      return `<h2>Zeitpläne</h2><p>Der Scheduler läuft in diesem Container. Bearbeiten unter „Agenten“.</p>${rows ? `<table><tr><th>Agent</th><th>Zeitplan</th><th>Zustand</th><th>Nächster Lauf</th><th>Letzter Erfolg</th><th>Aktion</th></tr>${rows}</table>` : none('Noch keine Agenten angelegt.')}`;
    }
    case 'laufend': return `<h2>Laufende Jobs</h2>${runTable(runs("WHERE state IN ('scheduled','running','retry_wait')", 100))}<p><small>Abbrechen einzelner Läufe: unter „Agenten“.</small></p>`;
    case 'historie': return `<h2>Laufhistorie</h2>${runTable(runs("WHERE state IN ('succeeded','failed','cancelled','skipped')", 50))}<p><small>Die letzten 50 abgeschlossenen Läufe. Ergebnisse selbst liegen nur als Chiffrat in BlogSite zur Prüfung.</small></p>`;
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
    case 'uebertragungen': {
      if (!runtime) return '<h2>Ausstehende Übertragungen</h2>' + none('Nicht verfügbar.');
      const o = runtime.health().outbox;
      const list = [...runtime.outbox.list('pending', 50), ...runtime.outbox.list('failed', 50)];
      const rows = list.map((x) => `<tr><td>${esc(x.kind)}</td><td><code>${esc(x.agent_key ?? '–')}</code></td><td>${esc(x.state === 'failed' ? 'fehlgeschlagen' : 'wartet')}</td><td>${x.attempts}</td><td>${esc(x.state === 'failed' ? '–' : ts(x.next_ms))}</td><td>${esc(x.last_error ?? '–')}</td></tr>`).join('');
      return `<h2>Ausstehende Übertragungen</h2><p>${o.pending} wartend, ${o.failed} fehlgeschlagen. Nichts geht verloren: Ergebnisse bleiben hier gespeichert, bis BlogSite den Empfang bestätigt.</p>${rows ? `<table><tr><th>Art</th><th>Agent</th><th>Zustand</th><th>Versuche</th><th>Nächster Versuch</th><th>Letzter Fehler</th></tr>${rows}</table>` : ''}${o.failed ? `<p>${f('/outbox/retry', 'Fehlgeschlagene erneut versuchen')}</p>` : ''}`;
    }
    case 'benutzer': {
      if (!auth) return '<h2>Benutzer und Berechtigungen</h2>' + none('Nicht verfügbar.');
      const u = auth.users(), cfg = auth.config(), role = { admin: 'Administrator', operator: 'Operator', viewer: 'Viewer' };
      const admin = sess.role === 'admin';
      const list = u.list.length ? `<table><tr><th>Kennung</th><th>Recht</th></tr>${u.list.map((x) => `<tr><td><code>${esc(x.oid)}</code></td><td>${esc(role[x.role] ?? x.role)}</td></tr>`).join('')}</table>` : none('Noch niemand zugeordnet (Zuordnung in BlogSite unter Runtimes).');
      const audit = auth.audit ? `<h3>Letzte Aktionen</h3><table><tr><th>Zeit</th><th>Wer</th><th>Aktion</th><th>Ergebnis</th></tr>${auth.audit.recent(25).map((a) => `<tr><td>${esc(ts(a.ts_ms))}</td><td><code>${esc(a.actor)}</code></td><td>${esc(a.action)}</td><td>${esc(a.outcome)}</td></tr>`).join('')}</table>` : '';
      return `<h2>Benutzer und Berechtigungen</h2><table>${row('Persönliche Anmeldung', cfg ? 'eingerichtet (Microsoft Entra ID)' : 'nicht eingerichtet – Zugang nur über den Start-Token')}${row('Start-Token', auth.oidcActive() ? 'abgeschaltet' : 'aktiv (nur Ersteinrichtung)')}${row('Recovery-Zugang', auth.hasRecovery() ? 'eingerichtet' : 'nicht eingerichtet')}${row('Benutzerliste', u.lastOkMs ? (u.fresh ? 'aktuell, zuletzt bestätigt ' + esc(ts(u.lastOkMs)) : '<strong>veraltet</strong> (zuletzt ' + esc(ts(u.lastOkMs)) + '), nur Recovery') : 'noch nicht synchronisiert')}</table>
<h3>Zugelassene Personen</h3>${list}
${admin ? `<h3>Anmeldung einrichten</h3><form method="post" action="/auth/config" autocomplete="off"><input type="hidden" name="csrf" value="${esc(sess.csrf)}"><label for="t">Verzeichnis-ID (Tenant)</label><input id="t" name="tenant" size="40" value="${esc(cfg?.tenantId ?? '')}" required><label for="c">Anwendungs-ID (Client)</label><input id="c" name="client" size="40" value="${esc(cfg?.clientId ?? '')}" required><p><button type="submit">Speichern</button></p></form>
<p>Voraussetzung ist eine Entra-App-Registrierung als öffentlicher Client mit Umleitungs-URI <code>${esc(auth.redirectUri())}</code>. Ein Client-Geheimnis wird nicht verwendet.</p><p>${f('/auth/recovery-set', auth.hasRecovery() ? 'Recovery-Passphrase neu erzeugen' : 'Recovery-Passphrase erzeugen', 'sec')}</p>` : ''}${audit}`;
    }
    case 'diagnose': return `<h2>Diagnose</h2><p>Ohne Geheimnisse. Auch unter <a href="/diagnose">/diagnose</a> als JSON.</p><pre>${esc(JSON.stringify(diag(), null, 2))}</pre>`;
    default: return `<h2>Übersicht</h2>${notes}<table>${row('Verbindung', i.paired ? 'gekoppelt mit ' + esc(i.baseUrl ?? '') : '<strong>nicht gekoppelt</strong> – siehe „Verbindungen“')}${row('Profil', esc(profile))}${row('Version', esc(version))}${runtime ? runtimeRows(runtime, row, esc) : ''}${row('MCP', gateway ? 'aktiv' : 'nicht aktiv')}${row('Agenten', String(definitions?.list().length ?? 0))}</table>`;
  }
}
