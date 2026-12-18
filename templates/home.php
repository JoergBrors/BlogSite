<?php
use BlogSite\View as V;
?>
<header class="topbar">
  <a class="brand" href="/" data-nav><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span>BlogSite</span></a>
  <nav class="topnav" aria-label="Hauptnavigation">
    <a href="/suche" data-nav data-search-open>Suche</a>
    <a href="/blog" data-nav>Blog</a>
    <a href="/recherche" data-nav>KI-Recherchen</a>
  </nav>
  <button class="icon-btn" type="button" data-theme-toggle aria-label="Darstellung wechseln"><?= V::icon('theme') ?></button>
</header>
<main class="home" id="reader" tabindex="-1">
  <section class="hero" aria-labelledby="headline">
    <p class="kicker">Technik · Betrieb · Recherche</p>
    <h1 id="headline" data-focus tabindex="-1">Was möchtest du wissen?</h1>
    <p class="hero-sub">Durchsuche technische Beiträge und gekennzeichnete KI-Recherchen.</p>
    <a class="launch" href="/suche" data-nav data-search-open aria-haspopup="dialog">
      <?= V::icon('search') ?><span class="launch-hint">Frag nach einem Thema …</span><kbd class="kbd" aria-hidden="true">Strg K</kbd>
    </a>
  </section>
  <div class="shelves">
    <?php foreach (['blog' => ['Technischer Blog', 'book', '/blog'], 'research' => ['KI-Recherchen', 'radar', '/recherche']] as $k => [$label, $icon, $href]): ?>
    <section class="shelf shelf-<?= $k ?>" aria-labelledby="shelf-<?= $k ?>">
      <div class="shelf-head"><?= V::icon($icon) ?><h2 id="shelf-<?= $k ?>"><?= $label ?></h2><a href="<?= $href ?>" data-nav>Alle</a></div>
      <ul class="cards">
        <?php foreach ($shelves[$k] as $it): ?>
        <li><a class="card hit-<?= V::e($it['kind']) ?>" href="<?= V::e($it['url']) ?>" data-nav>
          <span class="tile"><?= V::icon($icon) ?></span>
          <span class="hit-text"><span class="tag"><?= V::e($it['kindLabel']) ?><?= $it['test'] ? ' · Testdaten' : '' ?></span><strong><?= V::e($it['title']) ?></strong><span class="meta"><?= V::e($it['meta']) ?></span></span>
        </a></li>
        <?php endforeach; ?>
        <?php if (!$shelves[$k]): ?><li class="empty">Noch keine veröffentlichten Beiträge.</li><?php endif; ?>
      </ul>
    </section>
    <?php endforeach; ?>
  </div>
  <footer class="site-footer">
    <p>BlogSite · Persönliche Beiträge und gekennzeichnete KI-Recherchen. Inhalte mit „Testdaten“ sind synthetisch.</p>
  </footer>
</main>
