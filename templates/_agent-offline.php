<?php
use BlogSite\View as V;

/** @var list<array{name:string,since:?string,minutes:?int}> $offline */
?>
<?php if (!empty($offline)): ?>
<p class="notice" role="alert"><strong>Agent offline:</strong> Catalogs werden nur vom Agent abgerufen. Seit einiger Zeit meldet sich <?= count($offline) === 1 ? 'diese Runtime' : 'diese Runtimes' ?> nicht mehr:
  <?php foreach ($offline as $i => $o): ?><?= $i ? '; ' : '' ?><strong><?= V::e($o['name']) ?></strong> (<?= $o['since'] === null ? 'noch nie gemeldet' : 'zuletzt vor ' . ($o['minutes'] >= 120 ? intdiv((int) $o['minutes'], 60) . ' Stunden' : (int) $o['minutes'] . ' Minuten') . ', ' . V::e(V::dateTime($o['since'])) ?>)<?php endforeach; ?>.
  Solange sie fehlt, werden keine neuen Daten abgerufen („Jetzt ausführen“ bleibt in der Warteschlange); angezeigte Ergebnisse sind der letzte Stand. Agent starten und unter <a href="/admin/verbindungen">Verbindungen</a> prüfen.</p>
<?php endif; ?>
