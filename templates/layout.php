<?php
declare(strict_types=1);

use BlogSite\View as V;

$area = $area ?? '';
$type = $type ?? 'plain';
$ctx = $ctx ?? [];
$searchOpen = $searchOpen ?? false;
$searchItems = $searchItems ?? [];
$tabs = [
    ['home', '/', V::t('nav.home'), 'home'],
    ['suche', '/suche', V::t('nav.search'), 'search'],
    ['blog', '/blog', V::t('nav.blog'), 'book'],
    ['recherche', '/recherche', V::t('nav.research'), 'radar'],
];
?>
<!doctype html>
<html lang="<?= V::e(\BlogSite\I18n::lang()) ?>" data-i18n="<?= V::e(json_encode(\BlogSite\I18n::forJs(), JSON_UNESCAPED_UNICODE)) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= V::e($title ?? 'BlogSite') ?> · BlogSite</title>
<meta name="description" content="<?= V::e($seo['description'] ?? V::t('site.desc')) ?>">
<?php if (!empty($seo['noindex'])): ?><meta name="robots" content="noindex,follow">
<?php endif; ?>
<?php if (!empty($seo['canonical'])): ?><link rel="canonical" href="<?= V::e($seo['canonical']) ?>">
<?php foreach ($seo['og'] as $ogk => $ogv): ?><meta property="<?= V::e($ogk) ?>" content="<?= V::e($ogv) ?>">
<?php endforeach; ?><meta name="twitter:card" content="<?= V::e($seo['twitter_card'] ?? 'summary') ?>">
<?php foreach ($seo['ld'] as $ldj): ?><script type="application/ld+json"><?= $ldj ?></script>
<?php endforeach; ?>
<?php endif; ?>
<link rel="alternate" type="application/atom+xml" title="BlogSite" href="<?= V::e(\BlogSite\Discovery::abs('/feed.atom')) ?>">
<?php if (!empty($alternates) && !empty($seo['canonical']) && !empty($article['lang'])): ?><link rel="alternate" hreflang="<?= V::e($article['lang']) ?>" href="<?= V::e($seo['canonical']) ?>">
<?php endif; ?>
<?php if (!empty($alternates) && !empty($seo['canonical'])): ?><link rel="alternate" hreflang="x-default" href="<?= V::e($seo['canonical']) ?>">
<?php endif; ?>
<?php foreach ($alternates ?? [] as $alt): ?><link rel="alternate" hreflang="<?= V::e($alt['lang']) ?>" href="<?= V::e(\BlogSite\Discovery::abs('/' . V::section((string) $alt['kind']) . '/' . $alt['slug'] . '?lang=' . $alt['lang'])) ?>">
<?php endforeach; ?>
<meta name="theme-color" content="#f4f6fb" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0e1220" media="(prefers-color-scheme: dark)">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" href="/assets/icons/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/icons/icon-180.png">
<link rel="stylesheet" href="/assets/css/tokens.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/css/tokens.css') ?>">
<link rel="stylesheet" href="/assets/css/base.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/css/base.css') ?>">
<link rel="stylesheet" href="/assets/css/layout.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/css/layout.css') ?>">
<link rel="stylesheet" href="/assets/css/components.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/css/components.css') ?>">
<script src="/assets/js/theme.js"></script>
<script type="module" src="/assets/js/app.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/app.js') ?>"></script>
<script src="/assets/js/share.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/share.js') ?>" defer></script>
</head>
<body data-type="<?= V::e($type) ?>" data-area="<?= V::e($area) ?>">
<a class="skip" href="#reader"><?= V::t('skip') ?></a>
<p id="offline" class="offline-note" role="status" hidden><?= V::t('offline.note') ?></p>

<button class="icon-btn refresh-fab" type="button" data-refresh aria-label="<?= V::t('refresh') ?>" title="<?= V::t('refresh') ?>"><?= V::icon('refresh') ?></button>
<div id="view" data-title="<?= V::e(($title ?? 'BlogSite') . ' · BlogSite') ?>" data-type="<?= V::e($type) ?>" data-area="<?= V::e($area) ?>" data-list-key="<?= V::e($listKey ?? '') ?>">
<?= $content ?>
</div>

<nav class="tabbar glass" aria-label="<?= V::t('nav.mobile') ?>">
<?php foreach ($tabs as [$key, $href, $label, $icon]): ?>
  <a href="<?= $href ?>" data-nav<?= $key === 'suche' ? ' data-search-open' : '' ?><?= $area === $key ? ' aria-current="page"' : '' ?>><?= V::icon($icon) ?><span><?= $label ?></span></a>
<?php endforeach; ?>
</nav>

<dialog id="search" class="overlay overlay-search glass" aria-labelledby="search-title"<?= $searchOpen ? ' open' : '' ?>>
  <div class="overlay-head">
    <h2 id="search-title"><?= V::t('search.title') ?></h2>
    <a class="icon-btn" href="/" data-search-close aria-label="<?= V::t('search.close') ?>"><?= V::icon('close') ?></a>
  </div>
  <form class="search-form" action="/suche" method="get" role="search">
    <input type="hidden" name="in" value="suche">
    <label class="sr-only" for="q"><?= V::t('search.term') ?></label>
    <input id="q" name="q" type="search" value="<?= V::e($ctx['q'] ?? '') ?>" placeholder="<?= V::t('search.placeholder') ?>" maxlength="120" autocomplete="off" enterkeyhint="search">
    <button class="btn btn-primary" type="submit"><?= V::icon('arrow') ?><span class="sr-only"><?= V::t('search.submit') ?></span></button>
    <?php if (!empty($ctx['thema'])): ?><input type="hidden" name="thema" value="<?= V::e($ctx['thema']) ?>"><?php endif; ?>
    <?php if (($ctx['bereich'] ?? '') === 'outside'): ?>
    <input type="hidden" name="bereich" value="outside"><p class="meta"><?= V::t('search.outside') ?> · <a href="/suche" data-nav data-search-open><?= V::t('search.all') ?></a></p>
    <?php else: ?>
    <fieldset class="seg">
      <legend class="sr-only"><?= V::t('search.area') ?></legend>
      <?php foreach (['' => V::t('search.all'), 'blog' => V::t('kind.blog'), 'recherche' => V::t('kind.research')] as $val => $lab): ?>
        <label><input type="radio" name="bereich" value="<?= $val ?>"<?= ($ctx['bereich'] ?? '') === $val ? ' checked' : '' ?>><span><?= $lab ?></span></label>
      <?php endforeach; ?>
    </fieldset>
    <?php endif; ?>
  </form>
  <p id="search-count" class="count" role="status" aria-live="polite"><?= $searchOpen ? (count($searchItems) === 1 ? '1 Artikel' : count($searchItems) . ' Artikel') : '' ?></p>
  <ul class="hits" id="search-hits">
    <?php foreach ($searchItems as $it): $current = ''; require __DIR__ . '/_hit.php'; endforeach; ?>
  </ul>
</dialog>

<dialog id="sheet" class="overlay overlay-sheet glass" aria-labelledby="sheet-title">
  <div class="overlay-head">
    <h2 id="sheet-title"><?= V::t('sheet.title') ?></h2>
    <button class="icon-btn" type="button" data-sheet-close aria-label="<?= V::t('sheet.close') ?>"><?= V::icon('close') ?></button>
  </div>
  <label class="sr-only" for="sheet-filter"><?= V::t('sheet.filter') ?></label>
  <input id="sheet-filter" class="sheet-filter" type="search" placeholder="<?= V::t('sheet.filter') ?>" autocomplete="off">
  <p id="sheet-context" class="count"></p>
  <ul class="hits" id="sheet-hits"></ul>
</dialog>
</body>
</html>
