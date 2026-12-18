<?php
use BlogSite\Auth\Authorization as A;
use BlogSite\View as V;

$areas = [
    ['Entwürfe und eigene Artikel', 'draft.create'],
    ['Review', 'review.perform'],
    ['Veröffentlichung', 'publish'],
    ['Administration', 'admin'],
    ['Agenten und Scheduler', 'agent.manage'],
    ['Audit', 'audit.read'],
    ['Agenten-Ergebnisse', 'agent.results.read'],
];
?>
<h1>Arbeitsbereich</h1>
<p class="lead">Angemeldet als <strong><?= V::e($identity->name) ?></strong>.</p>
<?php if (!empty($review) && $review['open'] > 0): ?>
<p class="notice" role="status"><strong><?= (int) $review['open'] ?> offene Prüfaufgabe<?= $review['open'] === 1 ? '' : 'n' ?></strong> aus Agenten-Ergebnissen<?= $review['overdue'] ? ' – mindestens eine seit mehr als 3 Tagen' : '' ?>. <a href="/workspace/agenten">Jetzt ansehen</a></p>
<?php endif; ?>
<h2>Deine Rollen</h2>
<ul class="chips"><?php foreach ($identity->roles as $r): ?><li class="chip"><?= V::e($r) ?></li><?php endforeach; ?></ul>
<h2>Verfügbare Bereiche</h2>
<ul class="app-list">
  <?php foreach ($areas as [$label, $perm]): if ($identity->can($perm)): ?>
  <?php $links = ['draft.create' => '/workspace/entwuerfe', 'review.perform' => '/workspace/pruefungen', 'publish' => '/workspace/veroeffentlichen', 'admin' => '/admin', 'audit.read' => '/audit', 'agent.manage' => '/admin/agenten', 'agent.results.read' => '/workspace/agenten']; if (isset($links[$perm])): ?><li><a href="<?= V::e($links[$perm]) ?>"><?= V::e($label) ?><?= $perm === 'agent.results.read' && !empty($review) && $review['open'] > 0 ? ' (' . (int) $review['open'] . ' offen)' : '' ?></a></li><?php else: ?><li><?= V::e($label) ?> <span class="meta">(folgt in einer späteren Phase)</span></li><?php endif; ?>
  <?php endif; endforeach; ?>
  <li><a href="/">Öffentliche Seite</a></li>
</ul>
<p class="meta">Ausgeblendete Bereiche sind keine Sicherheitsmaßnahme: jede Aktion wird serverseitig geprüft.</p>
