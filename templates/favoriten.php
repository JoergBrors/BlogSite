<?php use BlogSite\View as V; ?>
<main class="plain" id="reader" tabindex="-1">
  <h1 data-focus tabindex="-1"><?= V::t('fav.title') ?></h1>
  <p class="meta"><?= V::t('fav.note') ?></p>
  <p id="fav-empty"><?= V::t('fav.empty') ?></p>
  <ul id="fav-list" class="fav-list"></ul>
  <noscript><p><?= V::t('fav.note') ?></p></noscript>
</main>
