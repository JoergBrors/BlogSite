// HTML-Abschnitt „MCP-Tools“ der lokalen Oberfläche. Alle Werte werden mit `esc` maskiert; keine Skripte.
const CLS = { read: 'Lesen', create: 'Erstellen', edit: 'Bearbeiten', delete: 'Löschen', execute: 'Ausführen', unknown: 'Unbekannt' };
const STATUS = { discovered: 'entdeckt – gesperrt', approved: 'freigegeben', changed: 'geändert – wieder gesperrt', revoked: 'widerrufen', gone: 'nicht mehr vorhanden' };

export function mcpSection(gateway, sess, f, esc) {
  const tools = gateway.registry.list();
  const servers = [...gateway.servers.keys()];
  const hidden = (n, v) => `<input type="hidden" name="${n}" value="${esc(v)}">`;
  const approveForm = (t) => `<form method="post" action="/mcp/approve">${hidden('csrf', sess.csrf)}${hidden('tool', t.key)}
<label>Scope <input name="scope" required pattern="[a-z][a-z0-9._-]+" value="research.read" size="14"></label>
<label>Zeit (ms) <input name="timeoutMs" type="number" value="15000"></label>
<label>Größe (B) <input name="maxBytes" type="number" value="100000"></label>
<label>Aufrufe <input name="budget" type="number" value="100"></label>${t.class === 'unknown' ? '<label><input type="checkbox" name="confirmUnknown" value="1"> Unbekannte Klasse bewusst freigeben</label>' : ''} <button type="submit">Freigeben</button></form>`;
  const action = (t) => (t.status === 'approved' ? f('/mcp/revoke', 'Sperren', 'sec', hidden('tool', t.key)) : t.status === 'gone' ? '' : approveForm(t));
  const detail = (t) => (t.limits ? `<br><small>Scope ${esc(t.limits.scope)}, ${t.used ?? 0}/${t.limits.budget} Aufrufe, ${t.limits.timeoutMs} ms, ${t.limits.maxBytes} B</small>` : '');
  const rows = tools.map((t) => `<tr><td><code>${esc(t.key)}</code> <strong>${esc(CLS[t.class] ?? 'Unbekannt')}</strong>${t.classSource === 'name' ? ' <small>(aus dem Namen geschätzt)</small>' : ''}<br><small>${esc(t.description)}</small></td><td>${esc(STATUS[t.status] ?? t.status)}${detail(t)}</td><td>${action(t)}</td></tr>`).join('');
  const disc = servers.length ? servers.map((id) => f('/mcp/discover', 'Erkennen: ' + id, 'sec', hidden('server', id))).join(' ') : 'Keine MCP-Server konfiguriert (Datei <code>mcp.json</code> im Datenvolumen).';
  return `<h2>MCP-Tools</h2><p>Neue Tools sind gesperrt, bis sie hier ausdrücklich mit Scope und Limits freigegeben werden. Ergebnisse gelten als nicht vertrauenswürdige Daten.</p><p>${disc}</p>${tools.length ? `<table><tr><th>Tool</th><th>Status</th><th>Aktion</th></tr>${rows}</table>` : ''}`;
}
