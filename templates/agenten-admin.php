<?php
use BlogSite\View as V;

$stateLabel = ['queued' => 'wartet', 'leased' => 'beansprucht', 'running' => 'läuft', 'retry_wait' => 'Wiederholung geplant', 'succeeded' => 'erfolgreich', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen'];
$cost = static fn($c) => $c === null ? 'unbekannt' : number_format((int) $c / 100, 2, ',', '.') . ' €';
$example = json_encode(['provider' => 'mock', 'model' => 'mock-1', 'instructions_ref' => 'agents/wochenrecherche.md', 'sources_allowlist' => ['example.org'], 'recipients' => ['age1…öffentlicher Schlüssel'], 'schedule' => ['kind' => 'daily', 'time' => '06:30', 'days' => [1, 2, 3, 4, 5]], 'budget' => ['max_runtime_seconds' => 900, 'max_cost_cents_per_run' => 50, 'max_cost_cents_per_day' => 200]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<h1>Agenten und Scheduler</h1>
<p class="lead">Agenten laufen außerhalb von STRATO. Hier siehst du Zeitpläne, Jobs und Warnungen. Ergebnisse liegen nur als age-Chiffrat vor; veröffentlicht wird ausschließlich durch Menschen.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<h2>Prüfaufgaben</h2>
<p><strong><?= (int) $review['open'] ?></strong> Agenten-Ergebnisse warten auf einen Redakteur<?= $review['oldest'] ? ' (ältestes seit ' . V::e(V::dateTime($review['oldest'])) . ')' : '' ?>.
  <?php if ($review['overdue']): ?><span class="notice" role="alert">Ältere Aufgabe seit mehr als 3 Tagen offen.</span><?php endif; ?></p>

<h2>Agenten</h2>
<?php if (!$agents): ?><p class="meta">Noch keine Agenten angelegt.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Agent</th><th>Version</th><th>Zeitplan</th><th>Letzter Lauf</th><th>Nächster Lauf</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($agents as $a): $s = $a['definition']['schedule']; $l = $a['last']; ?>
    <tr>
      <td><strong><?= V::e($a['agent_key']) ?></strong><br><span class="meta"><?= V::e($a['definition']['provider']) ?> · <?= V::e($a['definition']['model']) ?></span>
        <?php foreach ($a['warnings'] as $w): ?><br><span class="notice" role="alert"><?= V::e($w) ?></span><?php endforeach; ?></td>
      <td>v<?= (int) $a['current_version'] ?></td>
      <td><?= $s['kind'] === 'daily' ? 'täglich ' . V::e($s['time']) . ' (Wochentage ' . V::e(implode(',', $s['days'])) . ')' : ($s['kind'] === 'interval' ? 'alle ' . (int) $s['minutes'] . ' min' : 'nur manuell') ?></td>
      <td><?php if ($l): ?><?= V::e($stateLabel[$l['state']] ?? $l['state']) ?>, <?= V::e(V::dateTime($l['finished_at'] ?? $l['started_at'])) ?><?= $l['error_code'] ? ' · ' . V::e($l['error_code']) : '' ?><br><span class="meta">Versuche <?= (int) $l['attempts'] ?>/<?= (int) $l['max_attempts'] ?> · Kosten <?= V::e($cost($l['cost_cents'])) ?></span><?php else: ?>–<?php endif; ?></td>
      <td><?= $a['enabled'] ? V::e(V::dateTime($a['next'])) : 'deaktiviert' ?></td>
      <td>
        <form method="post" action="/admin/agenten/<?= (int) $a['id'] ?>/ausloesen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Jetzt auslösen</button></form>
        <form method="post" action="/admin/agenten/<?= (int) $a['id'] ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= $a['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $a['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>

<h2>Letzte Jobs</h2>
<?php if (!$jobs): ?><p class="meta">Noch keine Jobs.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Job</th><th>Agent</th><th>Zustand</th><th>Auslöser</th><th>Versuche</th><th>Start</th><th>Ende</th><th>Fehlercode</th><th>Kosten</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($jobs as $j): ?>
    <tr>
      <td><code><?= (int) $j['id'] ?></code></td><td><?= V::e($j['agent_key']) ?></td><td><?= V::e($stateLabel[$j['state']] ?? $j['state']) ?></td>
      <td><?= $j['trigger_kind'] === 'manual' ? 'manuell' : 'Zeitplan' ?></td><td><?= (int) $j['attempts'] ?>/<?= (int) $j['max_attempts'] ?></td>
      <td><?= V::e(V::dateTime($j['started_at'])) ?></td><td><?= V::e(V::dateTime($j['finished_at'])) ?></td><td><?= V::e($j['error_code'] ?? '') ?></td><td><?= V::e($cost($j['cost_cents'])) ?></td>
      <td><?php if (in_array($j['state'], ['queued', 'leased', 'running', 'retry_wait'], true)): ?>
        <form method="post" action="/admin/agenten/jobs/<?= (int) $j['id'] ?>/abbrechen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Abbrechen</button></form><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>

<h2>MCP-Server (Freigabe-Liste)</h2>
<p class="meta">Agenten dürfen nur hier freigegebene, aktive Server nennen – und nur die aufgeführten Werkzeuge. Hier stehen keine Zugangsdaten; sie bleiben in der externen Runtime. Ausgaben von MCP-Servern gelten als unvertrauenswürdig.</p>
<?php if (empty($mcp)): ?><p class="meta">Keine MCP-Server freigegeben.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Name</th><th>URL</th><th>Erlaubte Werkzeuge</th><th>Status</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($mcp as $m): ?>
    <tr><td><strong><?= V::e($m['name']) ?></strong><br><span class="meta"><?= V::e($m['description']) ?></span></td><td><code><?= V::e($m['url']) ?></code></td><td><?= V::e(implode(', ', $m['tools'])) ?></td><td><?= $m['enabled'] ? 'aktiv' : 'deaktiviert' ?></td>
      <td>
        <form method="post" action="/admin/agenten/mcp/<?= (int) $m['id'] ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= $m['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $m['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
        <form method="post" action="/admin/agenten/mcp/<?= (int) $m['id'] ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Löschen</button></form>
      </td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<form method="post" action="/admin/agenten/mcp">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name<br><input class="field" name="name" required pattern="[a-z0-9][a-z0-9-]{1,39}" size="24"></label></p>
  <p><label>URL (https, öffentlicher Hostname)<br><input class="field" name="url" type="url" required size="50" placeholder="https://mcp.example.org/v1"></label></p>
  <p><label>Beschreibung<br><input class="field" name="description" maxlength="200" size="50"></label></p>
  <p><label>Erlaubte Werkzeuge (kommagetrennt, Pflicht)<br><input class="field" name="tools" required size="50" placeholder="search, fetch_page"></label></p>
  <button class="btn btn-primary" type="submit">Server freigeben</button>
</form>

<h2>Agent anlegen oder neue Version speichern</h2>
<form method="post" action="/admin/agenten">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Schlüssel (a–z, 0–9, Bindestrich)<br><input class="field" name="agent_key" required pattern="[a-z0-9][a-z0-9-]{2,39}" size="30"></label></p>
  <p><label>Definition (JSON, ohne Zugangsdaten und ohne Instruktionstext – nur Verweis <code>instructions_ref</code>)<br><textarea class="field" name="definition" rows="16" cols="70" required spellcheck="false"><?= V::e($example) ?></textarea></label></p>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>
<p class="meta">Zeiten in <?= V::e((string) \BlogSite\Env::get('APP_TIMEZONE', 'Europe/Berlin')) ?>. Kosten „unbekannt“ werden nie als 0 gewertet. Jede Änderung erzeugt eine neue Version; laufende Jobs behalten ihre Version.</p>
<p><a href="/workspace">← Arbeitsbereich</a></p>
