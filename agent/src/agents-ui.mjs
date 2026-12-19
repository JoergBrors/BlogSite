// HTML-Abschnitt „Agenten“ der lokalen Oberfläche: grafischer Editor für deklarative Definitionen. Keine Skripte, alle Werte maskiert.
import { PROVIDERS } from './definition.mjs';

export function agentsSection(store, registry, sess, f, esc, edit = null) {
  const hidden = (n, v) => `<input type="hidden" name="${n}" value="${esc(v)}">`;
  const approved = (registry?.list() ?? []).filter((t) => t.status === 'approved');
  const cur = edit ? store.get(edit) : null;
  const rows = store.list().map(({ id, def }) => `<tr><td><strong>${esc(def.name)}</strong><br><small><code>${esc(id)}</code> · ${esc(def.provider)}${def.model ? ' / ' + esc(def.model) : ''} · alle ${esc(def.intervalMinutes)} min · max. ${esc(def.maxCostEur)} € · ${def.sources.length} Quellen · ${def.tools.length} Tools</small></td>
<td><a href="/?edit=${encodeURIComponent(id)}#editor">Bearbeiten</a> ${def.sources.length ? f('/agents/probe', 'Quellen prüfen', 'sec', hidden('id', id)) : ''} ${f('/agents/delete', 'Löschen', 'sec', hidden('id', id))}</td></tr>`).join('');
  const v = (k, d = '') => esc(cur?.[k] ?? d);
  const opt = (arr, sel) => arr.map((p) => `<option${p === sel ? ' selected' : ''}>${esc(p)}</option>`).join('');
  const toolBoxes = approved.length ? approved.map((t) => `<label><input type="checkbox" name="tools" value="${esc(t.key)}"${cur?.tools?.includes(t.key) ? ' checked' : ''}> ${esc(t.key)}</label>`).join('<br>') : '<small>Keine freigegebenen Tools (zuerst unter „MCP-Tools“ freigeben).</small>';
  return `<h2 id="editor">Agenten</h2>
<p>Agenten sind reine Daten. Sie liefern Entwürfe zur Prüfung und veröffentlichen nie. Private Inhalte gehen nicht an Anbieter. Zugangsdaten kommen nur aus der Umgebung des Containers.</p>
<table>${rows || '<tr><td>Noch keine Agenten angelegt.</td></tr>'}</table>
<h3>${cur ? 'Agent bearbeiten' : 'Neuer Agent'}</h3>
<form method="post" action="/agents/save">${hidden('csrf', sess.csrf)}
<label for="a-id">Kennung (a–z, 0–9, Bindestrich)</label><input id="a-id" name="id" required pattern="[a-z0-9][a-z0-9-]{1,39}" value="${esc(edit ?? '')}"${cur ? ' readonly' : ''}>
<label for="a-name">Name</label><input id="a-name" name="name" required maxlength="80" value="${v('name')}">
<label for="a-task">Aufgabe (ein Satz)</label><input id="a-task" name="task" required maxlength="200" value="${v('task')}">
<label for="a-instr">Anweisungen</label><textarea id="a-instr" name="instructions" required maxlength="8000" rows="6" style="width:100%">${v('instructions')}</textarea>
<label for="a-prov">Anbieter</label><select id="a-prov" name="provider">${opt(PROVIDERS, cur?.provider)}</select>
<label for="a-model">Modell / Bereitstellung (optional)</label><input id="a-model" name="model" maxlength="80" value="${v('model')}">
<label for="a-src">Quellen (je Zeile eine https-Adresse)</label><textarea id="a-src" name="sources" rows="3" style="width:100%">${esc((cur?.sources ?? []).join('\n'))}</textarea>
<fieldset><legend>Tools (nur freigegebene)</legend>${toolBoxes}</fieldset>
<label for="a-int">Zeitplan: Intervall in Minuten (5–10080)</label><input id="a-int" name="intervalMinutes" type="number" min="5" max="10080" value="${v('intervalMinutes', 1440)}">
<label for="a-cost">Kostenlimit je Lauf (€, 0–100)</label><input id="a-cost" name="maxCostEur" type="number" step="0.01" min="0" max="100" value="${v('maxCostEur', 1)}">
<label for="a-rt">Laufzeitlimit (Sekunden, 10–3600)</label><input id="a-rt" name="maxRuntimeSeconds" type="number" min="10" max="3600" value="${v('maxRuntimeSeconds', 300)}">
<label><input type="checkbox" name="review" checked> Ergebnis geht zur menschlichen Prüfung (Pflicht, Agenten veröffentlichen nie)</label>
<p><button type="submit">Speichern</button></p></form>`;
}
