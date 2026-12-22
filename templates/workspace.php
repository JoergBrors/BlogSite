<?php
use BlogSite\Db;
use BlogSite\Editorial\Hub;
use BlogSite\View as V;

$c = Hub::counts($identity, Db::pdo());
$steps = [
    ['Entwürfe', '/workspace/entwuerfe', $c['drafts'], 'Eigene Texte schreiben, bearbeiten und zur Prüfung einreichen.'],
    ['Prüfen', '/workspace/pruefungen', $c['review'], 'Eingereichte Texte anderer Autoren prüfen und freigeben.'],
    ['KI-Texte', '/workspace/freigabe', $c['ki'], 'Ergebnisse der KI lesen, überarbeiten und veröffentlichen.'],
    ['Veröffentlichen', '/workspace/veroeffentlichen', $c['publish'], 'Freigegebene Entwürfe veröffentlichen.'],
    ['Artikel', '/workspace/artikel', null, 'Veröffentlichte Artikel ansehen und neu bearbeiten.'],
];
$vis = ['Entwürfe' => $c['drafts'], 'Prüfen' => $c['review'], 'KI-Texte' => $c['ki'], 'Veröffentlichen' => $c['publish'], 'Artikel' => $c['articles']];
?>
<h1>Redaktion</h1>
<p class="lead">Angemeldet als <strong><?= V::e($identity->name) ?></strong>. Der Weg eines Textes: schreiben → prüfen → veröffentlichen.</p>
<?php if ($c['drafts'] !== null): ?><p><a class="btn btn-primary" href="/workspace/entwuerfe/neu">Neuer Text</a></p><?php endif; ?>
<ul class="rd-steps">
<?php foreach ($steps as [$label, $href, $n, $help]): if ($vis[$label] === null) { continue; } ?>
  <li><a href="<?= $href ?>"><strong><?= V::e($label) ?></strong><?= $n ? ' <span class="rd-count">' . (int) $n . '</span>' : '' ?><br><span class="meta"><?= V::e($help) ?></span></a></li>
<?php endforeach; ?>
</ul>
<h2>Deine Rollen</h2>
<ul class="chips"><?php foreach ($identity->roles as $r): ?><li class="chip"><?= V::e($r) ?></li><?php endforeach; ?></ul>
<h2>Weitere Bereiche</h2>
<ul class="app-list">
  <?php foreach ([['Administration', 'admin', '/admin'], ['Agenten und Zeitpläne', 'agent.manage', '/admin/agenten'], ['Audit', 'audit.read', '/audit'], ['Agenten-Ergebnisse', 'agent.results.read', '/workspace/agenten']] as [$label, $perm, $href]): if ($identity->can($perm)): ?>
  <li><a href="<?= $href ?>"><?= V::e($label) ?></a></li>
  <?php endif; endforeach; ?>
  <li><a href="/">Öffentliche Seite</a></li>
</ul>
<p class="meta">Ausgeblendete Bereiche sind keine Sicherheitsmaßnahme: jede Aktion wird serverseitig geprüft.</p>
