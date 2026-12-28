<?php
use BlogSite\View as V;
?>
<header class="topbar">
  <button class="icon-btn home-menu-btn" type="button" data-home-menu aria-expanded="false" aria-controls="home-nav" aria-label="<?= V::t('nav.show') ?>" title="<?= V::t('nav.show') ?>"><?= V::icon('sidebar') ?></button>
  <a class="brand" href="/" data-nav><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span>BlogSite</span></a>
  <nav class="topnav" aria-label="<?= V::t('nav.main') ?>">
    <a href="/suche" data-nav data-search-open><?= V::t('nav.search') ?></a>
    <a href="/blog" data-nav><?= V::t('nav.blog') ?></a>
    <a href="/recherche" data-nav><?= V::t('area.research') ?></a>
  </nav>
  <?php require __DIR__ . '/_lang.php'; ?>
  <button class="icon-btn" type="button" data-theme-toggle aria-label="<?= V::t('theme.toggle') ?>"><?= V::icon('theme') ?></button>
</header>
<aside class="home-nav glass" id="home-nav" aria-label="<?= V::t('nav.and_topics') ?>" hidden>
  <ul class="nav-links">
    <li><a href="/" data-nav aria-current="page"><?= V::icon('home') ?><span class="nav-label"><?= V::t('nav.home') ?></span></a></li>
    <li><a href="/suche" data-nav data-search-open><?= V::icon('search') ?><span class="nav-label"><?= V::t('nav.search') ?></span></a></li>
    <li><a href="/blog" data-nav><?= V::icon('book') ?><span class="nav-label"><?= V::t('nav.blog') ?></span></a></li>
    <li><a href="/recherche" data-nav><?= V::icon('radar') ?><span class="nav-label"><?= V::t('area.research') ?></span></a></li>
  </ul>
  <ul class="nav-links nav-secondary">
    <li><a href="/outside" data-nav><?= V::icon('heart') ?><span class="nav-label"><?= V::t('nav.outside') ?></span></a></li>
    <li><a href="/favoriten" data-nav><?= V::icon('star') ?><span class="nav-label"><?= V::t('fav.title') ?></span></a></li>
    <li><a href="/abonnieren"><?= V::icon('arrow') ?><span class="nav-label"><?= V::t('sub.title') ?></span></a></li>
  </ul>
  <?php if (!empty($topics)): ?>
  <h2 class="nav-heading"><?= V::t('nav.topics') ?></h2>
  <ul class="nav-topics">
    <?php foreach ($topics as $tp): ?><li><a href="/blog?thema=<?= rawurlencode((string) $tp['name']) ?>" data-nav><span class="nav-label"><?= V::e($tp['name']) ?></span><span class="count-pill"><?= (int) $tp['n'] ?></span></a></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
</aside>
<main class="home" id="reader" tabindex="-1">
  <section class="hero" aria-labelledby="headline">
    <p class="kicker"><?= V::t('home.kicker') ?></p>
    <h1 id="headline" data-focus tabindex="-1"><?= V::t('home.headline') ?></h1>
    <p class="hero-sub"><?= V::t('home.sub') ?></p>
    <a class="launch" href="/suche" data-nav data-search-open aria-haspopup="dialog">
      <?= V::icon('search') ?><span class="launch-hint"><?= V::t('home.launch') ?></span><kbd class="kbd" aria-hidden="true">Strg K</kbd>
    </a>
  </section>
  <div class="shelves">
    <?php foreach (['blog' => [V::t('area.blog'), 'book', '/blog'], 'research' => [V::t('area.research'), 'radar', '/recherche']] as $k => [$label, $icon, $href]): ?>
    <section class="shelf shelf-<?= $k ?>" aria-labelledby="shelf-<?= $k ?>">
      <div class="shelf-head"><?= V::icon($icon) ?><h2 id="shelf-<?= $k ?>"><?= $label ?></h2><a href="<?= $href ?>" data-nav><?= V::t('home.all') ?></a></div>
      <ul class="cards">
        <?php foreach ($shelves[$k] as $it): ?>
        <li><a class="card hit-<?= V::e($it['kind']) ?>" href="<?= V::e($it['url']) ?>" data-nav>
          <span class="tile"><?= V::icon($icon) ?></span>
          <span class="hit-text"><span class="tag"><?= V::e($it['kindLabel']) ?><?= $it['test'] ? V::e(BlogSite\I18n::t('misc.test_suffix')) : '' ?></span><strong><?= V::e($it['title']) ?></strong><span class="meta"><?= V::e($it['meta']) ?></span></span>
        </a></li>
        <?php endforeach; ?>
        <?php if (!$shelves[$k]): ?><li class="empty"><?= V::t('home.none') ?></li><?php endif; ?>
      </ul>
    </section>
    <?php endforeach; ?>
  </div>
  <?= V::render('_footer', ['footerNote' => true]) ?>
</main>
