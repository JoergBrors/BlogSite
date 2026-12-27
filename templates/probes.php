<?php
use BlogSite\View as V;
?>
<h1>Prüfungen</h1>
<?= V::render('_admin-nav', ['active' => 'pruefungen']) ?>
<p class="lead">Lesende Prüfungen laufen auf der gewählten Runtime. Sie ändern nichts fachlich; übertragen werden nur Statuscodes und kurze, unkritische Angaben – nie Schlüssel oder Inhalte.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$runtimes): ?><p class="meta">Noch keine Runtime verbunden.</p><?php else: ?>
<div class="mc-grid two">
<?php foreach ([
    'secret' => [['ref', 'Secret-Referenz (z. B. GOOGLE_API_KEY)', 'maxlength="64"']],
    'feed' => [['url', 'Webseite oder Feed (https)', 'maxlength="300" inputmode="url"']],
    'azure' => [],
    'mcp' => [['server', 'MCP-Server-Kennung (leer = alle lokalen Server abfragen)', 'maxlength="40"'], ['name', 'Oder per URL: Name für die Freigabe (a–z, 0–9, -)', 'maxlength="40"'], ['url', 'Oder per URL: MCP-Adresse (https)', 'maxlength="300" inputmode="url"']],
    'schedule' => [['kind', 'Art (interval, daily, weekly, cron)', 'maxlength="10" value="interval"'], ['minutes', 'Minuten (interval)', 'type="number" min="5"'], ['time', 'Uhrzeit HH:MM (daily/weekly)', 'maxlength="5"'], ['cron', 'Cron (fünf Felder)', 'maxlength="60"']],
] as $type => $fields): ?>
<form method="post" action="/admin/pruefungen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="type" value="<?= V::e($type) ?>">
  <h2><?= V::e($types[$type]) ?></h2>
  <?php $opts = ['ref' => $targets['refs'] ?? [], 'url' => $type === 'feed' ? ($targets['feeds'] ?? []) : [], 'server' => $targets['servers'] ?? []]; ?>
  <?php foreach ($fields as [$n, $l, $a]): ?>
    <?php if ($type === 'schedule' && $n === 'kind'): ?><p><label>Art<br><select class="field" name="kind"><option value="interval">Intervall</option><option value="daily">Täglich</option><option value="weekly">Wöchentlich</option><option value="cron">Cron</option></select></label></p>
    <?php else: ?>
    <?php if (!empty($opts[$n])): ?><p><label>Bekannte Auswahl<br><select class="field" name="<?= V::e($n) ?>_pick"><option value="">– <?= $n === 'server' ? 'alle lokalen Server' : 'bitte wählen oder unten eintragen' ?> –</option><?php foreach ($opts[$n] as $o): ?><option value="<?= V::e($o) ?>"><?= V::e($o) ?></option><?php endforeach; ?></select></label></p><?php endif; ?>
    <p><label><?= V::e(!empty($opts[$n]) ? 'Oder neu eintragen: ' . $l : $l) ?><br><input class="field" name="<?= V::e($n) ?>" <?= $a ?>></label></p>
    <?php endif; ?>
  <?php endforeach; ?>
  <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label>
     <button class="btn" type="submit">Prüfen</button></p>
</form>
<?php endforeach; ?>
</div>
<?php endif; ?>
<h2>Ergebnisse</h2>
<?php if (!$rows): ?><p class="meta">Noch keine Prüfungen.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Was</th><th>Runtime</th><th>Wann (UTC)</th><th>Ergebnis</th><th>Lösung</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?= V::e($types[$r['type']] ?? $r['type']) ?><br><span class="meta"><?= V::e($r['target']) ?></span></td><td><?= V::e($r['runtime']) ?></td><td><?= V::e($r['at']) ?></td>
  <td><?= $r['code'] === null ? 'läuft …' : ($r['code'] === 'ok' ? '✔ ok' : '✖ ' . V::e($r['code'])) ?>
    <?php if ($r['code'] === 'ok' && $r['data']): ?><br><span class="meta"><?= V::e(json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></span><?php endif; ?></td>
  <td><?= V::e($r['hint']) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
