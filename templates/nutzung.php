<?php
use BlogSite\Usage;
use BlogSite\View as V;

$by = [];
foreach ($totals as $t) {
    $by[$t['metric']][$t['area']] = $t['n'];
}
?>
<h1>Reichweite und Nutzung</h1>
<p class="lead">Aggregierte Tageszähler der letzten <?= (int) $days ?> Tage. Es werden keine IP-Adressen, Referer, User-Agents, Suchtexte oder Personen erfasst; Zähler werden nach <?= (int) Usage::RETENTION_DAYS ?> Tagen gelöscht. Zahlen von Bots und Caches sind nicht herausgerechnet.</p>
<?php if (!$enabled): ?>
  <p class="notice">Die Zählung ist ausgeschaltet. Sie wird unter Einstellungen mit „Nutzungszähler einschalten“ aktiviert, nachdem der Datenschutzhinweis geprüft wurde.</p>
<?php endif; ?>
<?php if (!$totals): ?>
  <p class="meta">Noch keine Messwerte.</p>
<?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Nutzung nach Messgröße">
<table class="checks">
  <thead><tr><th>Messgröße</th><th>Bereich</th><th>Anzahl</th></tr></thead>
  <tbody>
  <?php foreach ($by as $metric => $areas): foreach ($areas as $area => $n): ?>
    <tr><td><?= V::e(Usage::METRICS[$metric] ?? $metric) ?></td><td><?= V::e($area === '' ? 'gesamt' : $area) ?></td><td><?= number_format((int) $n, 0, ',', '.') ?></td></tr>
  <?php endforeach; endforeach; ?>
  </tbody>
</table>
</div>
<h2>Artikelaufrufe je Tag</h2>
<ul class="app-list"><?php foreach ($daily as $d): ?><li><?= V::e($d['day']) ?> · <strong><?= number_format($d['n'], 0, ',', '.') ?></strong></li><?php endforeach; ?></ul>
<?php endif; ?>
