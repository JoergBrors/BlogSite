<?php
declare(strict_types=1);

use BlogSite\View as V;

$area = $area ?? '';
$type = $type ?? 'plain';
$ctx = $ctx ?? [];
$searchOpen = $searchOpen ?? false;
$searchItems = $searchItems ?? [];
$tabs = [
    ['home', '/', 'Home', 'home'],
    ['suche', '/suche', 'Suche', 'search'],
    ['blog', '/blog', 'Blog', 'book'],
    ['recherche', '/recherche', 'Recherche', 'radar'],
];
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= V::e($title ?? 'BlogSite') ?> · BlogSite</title>
<meta name="description" content="Technischer Blog und gekennzeichnete KI-Recherchen.">
<meta name="theme-color" content="#f4f6fb" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0e1220" media="(prefers-color-scheme: dark)">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="icon" href="/assets/icons/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/icons/icon-180.png">
<link rel="stylesheet" href="/assets/css/tokens.css">
<link rel="stylesheet" href="/assets/css/base.css">
<link rel="stylesheet" href="/assets/css/layout.css">
<link rel="stylesheet" href="/assets/css/components.css">
<script src="/assets/js/theme.js"></script>
<script type="module" src="/assets/js/app.js"></script>
</head>
<body data-type="<?= V::e($type) ?>" data-area="<?= V::e($area) ?>">
<a class="skip" href="#reader">Zum Inhalt springen</a>
<p id="offline" class="offline-note" role="status" hidden>Offline · Es sind nur zuvor geöffnete Artikel verfügbar.</p>

<div id="view" data-title="<?= V::e(($title ?? 'BlogSite') . ' · BlogSite') ?>" data-type="<?= V::e($type) ?>" data-area="<?= V::e($area) ?>" data-list-key="<?= V::e($listKey ?? '') ?>">
<?= $content ?>
</div>

<nav class="tabbar glass" aria-label="Hauptnavigation mobil">
<?php foreach ($tabs as [$key, $href, $label, $icon]): ?>
  <a href="<?= $href ?>" data-nav<?= $key === 'suche' ? ' data-search-open' : '' ?><?= $area === $key ? ' aria-current="page"' : '' ?>><?= V::icon($icon) ?><span><?= $label ?></span></a>
<?php endforeach; ?>
</nav>

<dialog id="search" class="overlay overlay-search glass" aria-labelledby="search-title"<?= $searchOpen ? ' open' : '' ?>>
  <div class="overlay-head">
    <h2 id="search-title">BlogSite durchsuchen</h2>
    <a class="icon-btn" href="/" data-search-close aria-label="Suche schließen"><?= V::icon('close') ?></a>
  </div>
  <form class="search-form" action="/suche" method="get" role="search">
    <input type="hidden" name="in" value="suche">
    <label class="sr-only" for="q">Suchbegriff</label>
    <input id="q" name="q" type="search" value="<?= V::e($ctx['q'] ?? '') ?>" placeholder="Wonach suchst du?" maxlength="120" autocomplete="off" enterkeyhint="search">
    <button class="btn btn-primary" type="submit"><?= V::icon('arrow') ?><span class="sr-only">Suchen</span></button>
    <?php if (!empty($ctx['thema'])): ?><input type="hidden" name="thema" value="<?= V::e($ctx['thema']) ?>"><?php endif; ?>
    <fieldset class="seg">
      <legend class="sr-only">Bereich</legend>
      <?php foreach (['' => 'Alle', 'blog' => 'Blog', 'recherche' => 'KI-Recherche'] as $val => $lab): ?>
        <label><input type="radio" name="bereich" value="<?= $val ?>"<?= ($ctx['bereich'] ?? '') === $val ? ' checked' : '' ?>><span><?= $lab ?></span></label>
      <?php endforeach; ?>
    </fieldset>
  </form>
  <p id="search-count" class="count" role="status" aria-live="polite"><?= $searchOpen ? (count($searchItems) === 1 ? '1 Artikel' : count($searchItems) . ' Artikel') : '' ?></p>
  <ul class="hits" id="search-hits">
    <?php foreach ($searchItems as $it): $current = ''; require __DIR__ . '/_hit.php'; endforeach; ?>
  </ul>
</dialog>

<dialog id="sheet" class="overlay overlay-sheet glass" aria-labelledby="sheet-title">
  <div class="overlay-head">
    <h2 id="sheet-title">Artikel wechseln</h2>
    <button class="icon-btn" type="button" data-sheet-close aria-label="Liste schließen"><?= V::icon('close') ?></button>
  </div>
  <label class="sr-only" for="sheet-filter">Liste filtern</label>
  <input id="sheet-filter" class="sheet-filter" type="search" placeholder="Liste filtern" autocomplete="off">
  <p id="sheet-context" class="count"></p>
  <ul class="hits" id="sheet-hits"></ul>
</dialog>
</body>
</html>
