<?php
use BlogSite\App;
use BlogSite\View as V;

/** @var array<string,mixed>|null $article */
$hasArticle = $article !== null;
$inSearch = $area === 'suche';
$section = $section ?? $area;
$listTitle = $inSearch ? 'Suchtreffer' : ($area === 'recherche' ? 'KI-Recherchen' : 'Technischer Blog');
$navArea = $inSearch ? 'suche' : $area;
$topicSection = in_array($area, ['blog', 'recherche'], true) ? $area : 'blog';
$base = $inSearch ? '/suche' : '/' . $area;
$listCtx = $ctx + [];
if ($inSearch) { $listCtx['in'] = 'suche'; }
$backUrl = $base . App::query(array_filter($listCtx));
$countText = count($items) === 1 ? '1 Artikel' : count($items) . ' Artikel';
?>
<div class="shell<?= $hasArticle ? ' has-article' : '' ?>" id="shell" data-nav="open" data-list="open">

  <aside class="nav glass" id="nav" aria-label="Navigation und Themen">
    <div class="nav-head">
      <a class="brand" href="/" data-nav><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span class="nav-label">BlogSite</span></a>
      <button class="icon-btn nav-collapse" type="button" data-nav-toggle aria-expanded="true" aria-controls="nav" aria-label="Navigation einklappen"><?= V::icon('sidebar') ?></button>
    </div>
    <ul class="nav-links">
      <li><a href="/" data-nav><?= V::icon('home') ?><span class="nav-label">Home</span></a></li>
      <li><a href="/suche" data-nav data-search-open<?= $navArea === 'suche' ? ' aria-current="page"' : '' ?>><?= V::icon('search') ?><span class="nav-label">Suche</span></a></li>
      <li><a href="/blog" data-nav<?= $navArea === 'blog' && !$ctx['thema'] ? ' aria-current="page"' : '' ?>><?= V::icon('book') ?><span class="nav-label">Blog</span></a></li>
      <li><a href="/recherche" data-nav<?= $navArea === 'recherche' && !$ctx['thema'] ? ' aria-current="page"' : '' ?>><?= V::icon('radar') ?><span class="nav-label">KI-Recherchen</span></a></li>
    </ul>
    <?php if ($topics): ?>
    <h2 class="nav-heading nav-label">Themen</h2>
    <ul class="nav-topics">
      <?php foreach ($topics as $t): ?>
      <li><a href="/<?= $topicSection ?>?thema=<?= rawurlencode($t['name']) ?>" data-nav<?= $ctx['thema'] === $t['name'] ? ' aria-current="true"' : '' ?>><span class="nav-label"><?= V::e($t['name']) ?></span><span class="count-pill"><?= (int) $t['n'] ?></span></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <button class="nav-theme" type="button" data-theme-toggle aria-label="Darstellung wechseln"><?= V::icon('theme') ?><span class="nav-label" data-theme-label>Darstellung: System</span></button>
  </aside>

  <section class="list" id="list" aria-labelledby="list-title">
    <div class="list-head">
      <button class="icon-btn nav-show" type="button" data-nav-toggle aria-expanded="false" aria-label="Navigation einblenden"><?= V::icon('sidebar') ?></button>
      <h2 id="list-title"><?= V::e($listTitle) ?></h2>
      <button class="icon-btn theme-mobile" type="button" data-theme-toggle aria-label="Darstellung wechseln"><?= V::icon('theme') ?></button>
      <button class="icon-btn list-collapse" type="button" data-list-toggle aria-expanded="true" aria-controls="list-body" aria-label="Liste einklappen"><?= V::icon('list') ?></button>
    </div>
    <div class="list-body" id="list-body">
      <form class="list-search" action="<?= V::e($base) ?>" method="get" role="search" data-list-search data-area="<?= V::e($area) ?>">
        <label class="sr-only" for="list-q">Liste durchsuchen</label>
        <input id="list-q" name="q" type="search" value="<?= V::e($ctx['q']) ?>" placeholder="Filtern oder suchen" maxlength="120" autocomplete="off">
        <?php if ($ctx['thema'] !== ''): ?><input type="hidden" name="thema" value="<?= V::e($ctx['thema']) ?>"><?php endif; ?>
        <?php if ($inSearch): ?><input type="hidden" name="in" value="suche"><?php if ($ctx['bereich'] !== ''): ?><input type="hidden" name="bereich" value="<?= V::e($ctx['bereich']) ?>"><?php endif; endif; ?>
      </form>
      <?php if ($ctx['thema'] !== ''): ?>
      <p class="active-filter">Thema: <strong><?= V::e($ctx['thema']) ?></strong>
        <a href="<?= V::e($base . App::query(array_filter(['q' => $ctx['q'], 'in' => $inSearch ? 'suche' : '']))) ?>" data-nav>Filter entfernen</a></p>
      <?php endif; ?>
      <p class="count" id="list-count" role="status" aria-live="polite"><?= $countText ?></p>
      <ul class="hits" id="list-hits">
        <?php foreach ($items as $it): $current = $article ? $current : ''; require __DIR__ . '/_hit.php'; endforeach; ?>
        <?php if (!$items): ?><li class="empty">Keine Treffer. Versuche einen kürzeren Begriff oder entferne den Filter.</li><?php endif; ?>
      </ul>
    </div>
  </section>

  <main class="reader" id="reader" tabindex="-1" aria-labelledby="<?= $hasArticle ? 'doc-title' : 'reader-hint' ?>">
    <?php if ($hasArticle): ?>
    <div class="toolbar" role="toolbar" aria-label="Lesemodus">
      <a class="tool" href="<?= V::e($backUrl) ?>" data-back aria-label="Zurück zur Liste"><?= V::icon('back') ?><span class="tool-label">Zurück</span></a>
      <a class="tool" href="/" data-nav aria-label="Home – zur Startseite"><?= V::icon('home') ?><span class="tool-label">Home</span></a>
      <button class="tool nav-show" type="button" data-nav-toggle aria-expanded="false" aria-label="Navigation einblenden"><?= V::icon('sidebar') ?></button>
      <span class="tool-section"><?= V::e(V::kindLabel($article['kind'])) ?></span>
      <button class="tool switch-btn" type="button" data-sheet-open aria-haspopup="dialog"><?= V::icon('list') ?><span class="tool-label"><?= $inSearch || $ctx['q'] !== '' ? 'Andere Treffer' : 'Artikel wechseln' ?></span></button>
    </div>
    <article class="doc" aria-labelledby="doc-title">
      <header class="doc-head">
        <p class="kicker kicker-<?= V::e($article['kind']) ?>"><?= V::e(V::kindLabel($article['kind'])) ?><?= $article['category'] ? ' · ' . V::e($article['category']) : '' ?></p>
        <h1 id="doc-title" data-focus tabindex="-1"><?= V::e($article['title']) ?></h1>
        <?php if ($article['summary']): ?><p class="lead"><?= V::e($article['summary']) ?></p><?php endif; ?>
        <ul class="badges" aria-label="Angaben zum Artikel">
          <?php if ($article['published_at']): ?><li>Veröffentlicht: <?= V::e(V::date($article['published_at'])) ?></li><?php endif; ?>
          <?php if ($article['ai_assisted']): ?><li class="badge-ai">KI-unterstützt</li><?php endif; ?>
          <?php if ($article['kind'] === 'research'): ?><li><?= $article['checked_at'] ? 'Zuletzt geprüft: ' . V::e(V::date($article['checked_at'] . ' 00:00:00')) : 'Noch nicht geprüft' ?></li><?php endif; ?>
          <li>Freigabestatus: freigegeben</li>
          <?php if ($article['is_test_data']): ?><li class="badge-test">Testdaten</li><?php endif; ?>
        </ul>
        <?php if ($article['topics']): ?>
        <ul class="chips" aria-label="Themen">
          <?php foreach ($article['topics'] as $t): ?><li><a class="chip" href="/<?= V::e($section === 'recherche' ? 'recherche' : 'blog') ?>?thema=<?= rawurlencode($t) ?>" data-nav><?= V::e($t) ?></a></li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </header>
      <div class="prose"><?= $article['body_html'] ?></div>
      <?php if ($article['sources']): ?>
      <section class="sources" aria-labelledby="sources-title">
        <h2 id="sources-title">Quellen</h2>
        <ol>
          <?php foreach ($article['sources'] as $s): ?><li><a href="<?= V::e($s['url']) ?>" rel="noopener noreferrer"><?= V::e($s['title']) ?></a></li><?php endforeach; ?>
        </ol>
      </section>
      <?php endif; ?>
    </article>
    <?php else: ?>
    <div class="reader-empty">
      <h2 id="reader-hint" data-focus tabindex="-1">Artikel auswählen</h2>
      <p>Öffne links einen Beitrag, um ihn hier zu lesen.</p>
      <button class="btn btn-primary list-reopen" type="button" data-list-toggle aria-expanded="false">Liste einblenden</button>
      <p><a href="/" data-nav>Zur Startseite</a></p>
    </div>
    <?php endif; ?>
  </main>
</div>
