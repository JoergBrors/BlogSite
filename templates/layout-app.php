<?php
declare(strict_types=1);

use BlogSite\View as V;

/** Schlankes Layout für geschützte Seiten und Setup: ohne öffentliches JavaScript, Service Worker oder Suchfenster. */
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= V::e($title ?? 'BlogSite') ?> · BlogSite</title>
<link rel="stylesheet" href="/assets/css/tokens.css">
<link rel="stylesheet" href="/assets/css/base.css">
<link rel="stylesheet" href="/assets/css/layout.css">
<link rel="stylesheet" href="/assets/css/components.css">
<script src="/assets/js/theme.js"></script>
</head>
<body class="app-page">
<a class="skip" href="#main">Zum Inhalt springen</a>
<header class="appbar">
  <a class="brand" href="/"><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span>BlogSite</span></a>
  <?php if (!empty($identity)): ?>
  <span class="who"><?= V::e($identity->name) ?></span>
  <form method="post" action="/auth/logout">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <button class="btn" type="submit">Abmelden</button>
  </form>
  <?php endif; ?>
</header>
<main id="main" class="app-main" tabindex="-1">
<?= $content ?>
</main>
</body>
</html>
