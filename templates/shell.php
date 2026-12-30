<?php
use BlogSite\App;
use BlogSite\View as V;

/** @var array<string,mixed>|null $article */
$hasArticle = $article !== null;
$inSearch = $area === 'suche';
$section = $section ?? $area;
$listTitle = \BlogSite\I18n::t($inSearch ? 'search.hits' : (['recherche' => 'area.research', 'outside' => 'area.outside'][$area] ?? 'area.blog'));
$navArea = $inSearch ? 'suche' : $area;
$topicSection = in_array($area, ['blog', 'recherche', 'outside'], true) ? $area : 'blog';
$base = $inSearch ? '/suche' : '/' . $area;
$listCtx = $ctx + [];
if ($inSearch) { $listCtx['in'] = 'suche'; }
$backUrl = $base . App::query(array_filter($listCtx));
$countText = count($items) === 1 ? \BlogSite\I18n::t('count.one') : \BlogSite\I18n::t('count.n', ['n' => count($items)]);
?>
<div class="shell<?= $hasArticle ? ' has-article' : '' ?>" id="shell" data-nav="open" data-list="open">

  <aside class="nav glass" id="nav" aria-label="<?= V::t('nav.and_topics') ?>">
    <div class="nav-head">
      <a class="brand" href="/" data-nav><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span class="nav-label">BlogSite</span></a>
      <button class="icon-btn nav-collapse" type="button" data-nav-toggle aria-expanded="true" aria-controls="nav" aria-label="<?= V::t('nav.collapse') ?>"><?= V::icon('sidebar') ?></button>
    </div>
    <ul class="nav-links">
      <li><a href="/" data-nav><?= V::icon('home') ?><span class="nav-label"><?= V::t('nav.home') ?></span></a></li>
      <li><a href="/suche" data-nav data-search-open<?= $navArea === 'suche' ? ' aria-current="page"' : '' ?>><?= V::icon('search') ?><span class="nav-label"><?= V::t('nav.search') ?></span></a></li>
      <li><a href="/blog" data-nav<?= $navArea === 'blog' && !$ctx['thema'] ? ' aria-current="page"' : '' ?>><?= V::icon('book') ?><span class="nav-label"><?= V::t('nav.blog') ?></span></a></li>
      <li><a href="/recherche" data-nav<?= $navArea === 'recherche' && !$ctx['thema'] ? ' aria-current="page"' : '' ?>><?= V::icon('radar') ?><span class="nav-label"><?= V::t('area.research') ?></span></a></li>
    </ul>
    <ul class="nav-links nav-secondary">
      <li><a href="/outside" data-nav<?= $navArea === 'outside' ? ' aria-current="page"' : '' ?>><?= V::icon('heart') ?><span class="nav-label"><?= V::t('nav.outside') ?></span></a></li>
      <li><a href="/favoriten" data-nav><?= V::icon('star') ?><span class="nav-label"><?= V::t('fav.title') ?></span></a></li>
      <li><a href="/abonnieren"><?= V::icon('arrow') ?><span class="nav-label"><?= V::t('sub.title') ?></span></a></li>
    </ul>
    <?php if ($topics): ?>
    <h2 class="nav-heading nav-label"><?= V::t('nav.topics') ?></h2>
    <ul class="nav-topics">
      <?php foreach ($topics as $t): ?>
      <li><a href="/<?= $topicSection ?>?thema=<?= rawurlencode($t['name']) ?>" data-nav<?= $ctx['thema'] === $t['name'] ? ' aria-current="true"' : '' ?>><span class="nav-label"><?= V::e($t['name']) ?></span><span class="count-pill"><?= (int) $t['n'] ?></span></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php require __DIR__ . '/_lang.php'; ?>
    <button class="nav-theme" type="button" data-theme-toggle aria-label="<?= V::t('theme.toggle') ?>"><?= V::icon('theme') ?><span class="nav-label" data-theme-label><?= V::t('theme.label') ?></span></button>
  </aside>

  <section class="list" id="list" aria-labelledby="list-title">
    <div class="list-head">
      <button class="icon-btn nav-show" type="button" data-nav-toggle aria-expanded="false" aria-label="<?= V::t('nav.show') ?>"><?= V::icon('sidebar') ?></button>
      <?php $lt = $hasArticle ? 'h2' : 'h1'; ?><<?= $lt ?> id="list-title"><?= V::e($listTitle) ?></<?= $lt ?>>
      <?php if (!$inSearch): ?><a class="btn btn-line list-sub" href="/abonnieren?area=<?= V::e($topicSection) ?>" aria-label="<?= V::e(V::t('sub.title') . ': ' . $listTitle) ?>" title="<?= V::e(V::t('sub.title')) ?>"><?= V::icon('mail') ?><span><?= V::t('sub.title') ?></span></a><?php endif; ?>
      <button class="icon-btn" type="button" data-refresh aria-label="<?= V::t('refresh') ?>" title="<?= V::t('refresh') ?>"><?= V::icon('refresh') ?></button>
      <button class="icon-btn theme-mobile" type="button" data-theme-toggle aria-label="<?= V::t('theme.toggle') ?>"><?= V::icon('theme') ?></button>
      <button class="icon-btn list-collapse" type="button" data-list-toggle aria-expanded="true" aria-controls="list-body" aria-label="<?= V::t('list.collapse') ?>"><?= V::icon('list') ?></button>
    </div>
    <div class="list-body" id="list-body">
      <form class="list-search" action="<?= V::e($base) ?>" method="get" role="search" data-list-search data-area="<?= V::e($area) ?>">
        <label class="sr-only" for="list-q"><?= V::t('list.search') ?></label>
        <input id="list-q" name="q" type="search" value="<?= V::e($ctx['q']) ?>" placeholder="<?= V::t('list.filter') ?>" maxlength="120" autocomplete="off">
        <?php if ($ctx['thema'] !== ''): ?><input type="hidden" name="thema" value="<?= V::e($ctx['thema']) ?>"><?php endif; ?>
        <?php if ($inSearch): ?><input type="hidden" name="in" value="suche"><?php if ($ctx['bereich'] !== ''): ?><input type="hidden" name="bereich" value="<?= V::e($ctx['bereich']) ?>"><?php endif; endif; ?>
      </form>
      <?php if ($ctx['thema'] !== ''): ?>
      <p class="active-filter"><?= V::t('list.topic') ?>: <strong><?= V::e($ctx['thema']) ?></strong>
        <a href="<?= V::e($base . App::query(array_filter(['q' => $ctx['q'], 'in' => $inSearch ? 'suche' : '']))) ?>" data-nav><?= V::t('list.remove_filter') ?></a>
        <a href="/abonnieren?area=<?= $topicSection === 'outside' ? 'outside' : 'blog' ?>&amp;thema=<?= rawurlencode($ctx['thema']) ?>"><?= V::icon('mail') ?> <?= V::t('sub.topic') ?></a></p>
      <?php endif; ?>
      <p class="count" id="list-count" role="status" aria-live="polite"><?= $countText ?></p>
      <ul class="hits" id="list-hits">
        <?php foreach ($items as $it): $current = $article ? $current : ''; require __DIR__ . '/_hit.php'; endforeach; ?>
        <?php if (!$items): ?><li class="empty"><?= V::t('list.none') ?></li><?php endif; ?>
      </ul>
    </div>
  </section>

  <main class="reader" id="reader" tabindex="-1" aria-labelledby="<?= $hasArticle ? 'doc-title' : 'reader-hint' ?>">
    <?php if ($hasArticle): ?>
    <div class="toolbar" role="toolbar" aria-label="<?= V::t('reader.toolbar') ?>">
      <a class="tool" href="<?= V::e($backUrl) ?>" data-back aria-label="<?= V::t('reader.back_label') ?>"><?= V::icon('back') ?><span class="tool-label"><?= V::t('reader.back') ?></span></a>
      <a class="tool" href="/" data-nav aria-label="<?= V::t('reader.home_label') ?>"><?= V::icon('home') ?><span class="tool-label"><?= V::t('nav.home') ?></span></a>
      <button class="tool" type="button" data-share-open hidden aria-label="<?= V::t('share.article') ?>"><?= V::icon('share') ?><span class="tool-label"><?= V::t('share.label') ?></span></button>
      <button class="tool nav-show" type="button" data-nav-toggle aria-expanded="false" aria-label="<?= V::t('nav.show') ?>"><?= V::icon('sidebar') ?></button>
      <span class="tool-section"><?= V::e(V::kindLabel($article['kind'])) ?></span>
      <button class="tool switch-btn" type="button" data-sheet-open aria-haspopup="dialog"><?= V::icon('list') ?><span class="tool-label"><?= $inSearch || $ctx['q'] !== '' ? V::t('sheet.others') : V::t('sheet.title') ?></span></button>
    </div>
    <?php $shareBase = (string) \BlogSite\Env::get('APP_URL', ''); $shareBase = preg_match('#^https?://[A-Za-z0-9.:-]+$#', rtrim($shareBase, '/')) === 1 ? rtrim($shareBase, '/') : ''; ?>
    <article class="doc"<?= !empty($article['lang']) && $article['lang'] !== \BlogSite\I18n::lang() ? ' lang="' . V::e($article['lang']) . '"' : '' ?> data-share-url="<?= V::e($shareBase . '/' . $section . '/' . $article['slug']) ?>" data-share-title="<?= V::e($article['title']) ?>"<?= !empty($shortUrl) && str_starts_with((string) $shortUrl, 'https://') ? ' data-short-url="' . V::e((string) $shortUrl) . '"' : '' ?> data-share-copied="<?= V::t('share.copied') ?>" aria-labelledby="doc-title"<?= !empty($article["lang"]) ? " lang=\"" . V::e($article["lang"]) . "\"" : "" ?>>
      <?php if (!empty($article['lang']) && $article['lang'] !== \BlogSite\I18n::lang()): ?><p class="notice" role="note"><?= V::t('lang.fallback') ?></p><?php endif; ?>
      <div class="share-bar glass" data-share-bar role="toolbar" aria-label="<?= V::t('share.bar') ?>" hidden>
        <button class="tool" type="button" data-share-act="link"><?= V::t('share.link') ?></button>
        <button class="tool" type="button" data-share-act="quote"><?= V::t('share.quote') ?></button>
        <button class="tool" type="button" data-share-act="system" data-share-system><?= V::t('share.system') ?></button>
      </div>
      <p class="sr-only" role="status" aria-live="polite" data-share-status></p>
      <header class="doc-head">
        <p class="kicker kicker-<?= V::e($article['kind']) ?>"><?= V::e(V::kindLabel($article['kind'])) ?><?= $article['category'] ? ' · ' . V::e($article['category']) : '' ?></p>
        <h1 id="doc-title" data-focus tabindex="-1"><?= V::e($article['title']) ?></h1>
        <p class="fav-row"><button class="tool" type="button" data-fav data-path="/<?= V::e($section) ?>/<?= V::e($article['slug']) ?>" data-title="<?= V::e($article['title']) ?>" aria-pressed="false"><?= V::icon('star') ?><span class="fav-label"><?= V::t('fav.add') ?></span></button> <a class="tool" href="/abonnieren?area=<?= V::e($section) ?>&amp;artikel=<?= V::e($article['slug']) ?>"><?= V::icon('mail') ?><span><?= V::t('sub.btn') ?></span></a></p>
        <?php if ($article['summary']): ?><p class="lead"><?= V::e($article['summary']) ?></p><?php endif; ?>
        <ul class="badges" aria-label="<?= V::t('doc.facts') ?>">
          <?php if ($article['published_at']): ?><li><?= V::t('doc.published', ['d' => V::date($article['published_at'])]) ?></li><?php endif; ?>
          <?php if ($article['ai_assisted']): ?><li class="badge-ai"><?= V::t('doc.ai') ?></li><?php endif; ?>
          <?php if ($article['kind'] === 'research'): ?><li><?= $article['checked_at'] ? V::t('doc.checked', ['d' => V::date($article['checked_at'] . ' 00:00:00')]) : V::t('doc.unchecked') ?></li><?php endif; ?>
          <li><?= V::t('doc.approval') ?></li>
          <?php if ($article['is_test_data']): ?><li class="badge-test"><?= V::t('doc.test') ?></li><?php endif; ?>
        </ul>
        <?php if ($article['topics']): ?>
        <ul class="chips" aria-label="<?= V::t('nav.topics') ?>">
          <?php foreach ($article['topics'] as $t): ?><li><a class="chip" href="/<?= V::e(in_array($section, ['recherche', 'outside'], true) ? $section : 'blog') ?>?thema=<?= rawurlencode($t) ?>" data-nav><?= V::e($t) ?></a></li><?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </header>
      <div class="prose"><?= V::proseHtml((string) $article['body_html'], (string) $article['title']) ?></div>
      <?php if ($article['sources']): ?>
      <section class="sources" aria-labelledby="sources-title">
        <h2 id="sources-title"><?= V::t('doc.sources') ?></h2>
        <ol>
          <?php foreach ($article['sources'] as $s): ?><li><a href="<?= V::e($s['url']) ?>" rel="noopener noreferrer"><?= V::e($s['title']) ?></a></li><?php endforeach; ?>
        </ol>
      </section>
      <?php endif; ?>
      <aside class="sub-box" aria-labelledby="sub-box-title">
        <p id="sub-box-title"><strong><?= V::t('sub.box') ?></strong></p>
        <form method="post" action="/abonnieren">
          <input type="hidden" name="areas[]" value="<?= V::e($section) ?>">
          <label class="sr-only" for="sub-box-mail"><?= V::t('sub.mail') ?></label>
          <input class="field" id="sub-box-mail" type="email" name="email" maxlength="190" required autocomplete="email" placeholder="<?= V::t('sub.mail') ?>">
          <p class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>
          <button class="btn btn-primary" type="submit"><?= V::t('sub.go') ?></button>
        </form>
        <p class="meta"><?= V::t('sub.hint') ?> <a href="/abonnieren?area=<?= V::e($section) ?>&amp;artikel=<?= V::e($article['slug']) ?>"><?= V::t('sub.title') ?>…</a></p>
      </aside>
    </article>
    <?php else: ?>
    <div class="reader-empty">
      <h2 id="reader-hint" data-focus tabindex="-1"><?= V::t('reader.choose') ?></h2>
      <p><?= V::t('reader.hint') ?></p>
      <button class="btn btn-primary list-reopen" type="button" data-list-toggle aria-expanded="false"><?= V::t('reader.reopen') ?></button>
      <p><a href="/" data-nav><?= V::t('home.go') ?></a></p>
    </div>
    <?php endif; ?>
    <?= V::render('_footer', []) ?>
  </main>
</div>
