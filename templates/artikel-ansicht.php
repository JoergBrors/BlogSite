<?php
use BlogSite\View as V;
?>
<h1><?= V::e($title) ?></h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'artikel']) ?>
<p class="back-bar"><a class="btn btn-primary" href="/workspace/artikel">← Zurück zur Artikelübersicht</a></p>
<article class="reader"><?= $html ?></article>
