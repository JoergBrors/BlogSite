<?php use BlogSite\View as V; ?>
<main class="plain" id="reader" tabindex="-1">
  <h1 data-focus tabindex="-1"><?= V::t('nf.title') ?></h1>
  <p><?= V::t('nf.text') ?></p>
  <p><a href="/" data-nav><?= V::t('home.go') ?></a> · <a href="/suche" data-nav data-search-open><?= V::t('nf.open_search') ?></a></p>
  <?= V::render('_footer', []) ?>
</main>
