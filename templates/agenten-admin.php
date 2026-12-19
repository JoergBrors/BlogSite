<?php
use BlogSite\View as V;

$stateLabel = ['queued' => 'wartet', 'leased' => 'beansprucht', 'running' => 'läuft', 'retry_wait' => 'Wiederholung geplant', 'succeeded' => 'erfolgreich', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen'];
$cost = static fn($c) => $c === null ? 'unbekannt' : number_format((int) $c / 100, 2, ',', '.') . ' €';
?>
<h1>Zeitpläne und Jobs</h1>
<?= V::render('_admin-nav', ['active' => 'agenten']) ?>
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

<h2>Zeitgesteuerten Agenten anlegen oder neue Version speichern</h2>
<p class="meta">Diese Agenten laufen im externen Runner (GitHub Actions) und liefern Ergebnisse nur als age-Chiffrat. Dauerhaft erreichbare Agenten (Docker) werden unter <a href="/admin/verbindungen">Verbindungen</a> gekoppelt. Jede Änderung erzeugt eine neue Version.</p>
<form method="post" action="/admin/agenten" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label>Schlüssel (a–z, 0–9, Bindestrich) <input class="field" name="agent_key" required pattern="[a-z0-9][a-z0-9-]{2,39}" size="30"></label>
  <label>Modell-Anbieter <select class="field" name="provider"><option value="anthropic">Anthropic</option><option value="openai">OpenAI</option><option value="mock">Mock (Test)</option></select></label>
  <label>Modell <input class="field" name="model" required placeholder="z. B. claude-sonnet-5-5" size="30"></label>
  <label>Anweisungsdatei im Runner-Repository <input class="field" name="instructions_ref" required placeholder="wochenrecherche.md" size="30"></label>
  <label>Erlaubte Quell-Domains (eine je Zeile) <textarea class="field" name="sources" rows="3" spellcheck="false" placeholder="example.org"></textarea></label>
  <label>Eingebundene MCP-Server (Namen, kommagetrennt; Liste siehe <a href="/admin/agenten/mcp-quellen">MCP-Quellen</a>) <input class="field" name="mcp_servers" size="40" autocomplete="off"></label>
  <label>Öffentliche age-Schlüssel für das Ergebnis (einer je Zeile, age1…) <textarea class="field" name="recipients" rows="2" required spellcheck="false"></textarea></label>
  <fieldset><legend>Zeitplan</legend>
    <label><input type="radio" name="schedule_kind" value="manual" checked> nur manuell</label>
    <label><input type="radio" name="schedule_kind" value="interval"> alle <input class="field" name="schedule_minutes" type="number" min="15" max="1440" value="60" style="width:6em"> Minuten</label>
    <label><input type="radio" name="schedule_kind" value="daily"> täglich um <input class="field" name="schedule_time" type="time" value="06:00"></label>
  </fieldset>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>
<p class="meta">Zeiten in <?= V::e((string) \BlogSite\Env::get('APP_TIMEZONE', 'Europe/Berlin')) ?>. Kosten „unbekannt“ werden nie als 0 gewertet. Jede Änderung erzeugt eine neue Version; laufende Jobs behalten ihre Version.</p>
<p><a href="/workspace">← Arbeitsbereich</a></p>
