<?php
use BlogSite\Db;
use BlogSite\Editorial\Hub;
use BlogSite\View as V;

/** Reiter der Redaktion (ADR-UX-008). @var ?object $identity @var string $tab */
V::$shell = 'workspace';
$c = Hub::counts($identity ?? null, Db::pdo());
$tabs = [
    ['entwuerfe', '/workspace/entwuerfe', 'Entwürfe', $c['drafts']],
    ['pruefungen', '/workspace/pruefungen', 'Prüfen', $c['review']],
    ['freigabe', '/workspace/freigabe', 'KI-Texte', $c['ki']],
    ['veroeffentlichen', '/workspace/veroeffentlichen', 'Veröffentlichen', $c['publish']],
    ['artikel', '/workspace/artikel', 'Artikel', null],
    ['archiv', '/workspace/archiv', 'Archiv', null],
];
$visible = ['entwuerfe' => $c['drafts'], 'pruefungen' => $c['review'], 'freigabe' => $c['ki'], 'veroeffentlichen' => $c['publish'], 'artikel' => $c['articles'], 'archiv' => $c['articles']];
?>
<nav class="rd-tabs" aria-label="Redaktion">
  <ul>
  <?php foreach ($tabs as [$k, $href, $label, $n]): if ($visible[$k] === null) { continue; } ?>
    <li><a href="<?= $href ?>"<?= ($tab ?? '') === $k ? ' aria-current="page"' : '' ?>><?= V::e($label) ?><?= $n ? ' <span class="rd-count" aria-label="' . (int) $n . ' offen">' . (int) $n . '</span>' : '' ?></a></li>
  <?php endforeach; ?>
  </ul>
  <?php if ($c['drafts'] !== null): ?><a class="btn btn-primary rd-new" href="/workspace/entwuerfe/neu">Neuer Text</a><?php endif; ?>
</nav>
