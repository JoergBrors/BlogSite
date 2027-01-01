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
<link rel="stylesheet" href="/assets/css/tokens.css?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/css/tokens.css') ?>">
<link rel="stylesheet" href="/assets/css/base.css?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/css/base.css') ?>">
<link rel="stylesheet" href="/assets/css/layout.css?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/css/layout.css') ?>">
<link rel="stylesheet" href="/assets/css/components.css?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/css/components.css') ?>">
<?php if (V::$shell !== null || V::$bare): ?><link rel="stylesheet" href="/assets/css/admin.css?v=<?= (int) @filemtime(__DIR__ . '/../public/assets/css/admin.css') ?>"><?php endif; ?>
<script src="/assets/js/theme.js"></script>
<?php if (V::$bare): ?><script src="/assets/js/monitor.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/monitor.js') ?>" defer></script><?php elseif (V::$shell !== null): ?><script src="/assets/js/admin.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/admin.js') ?>" defer></script><script src="/assets/js/admin-forms.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/admin-forms.js') ?>" defer></script><script src="/assets/js/dialog.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/dialog.js') ?>" defer></script><script src="/assets/js/toast.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/toast.js') ?>" defer></script><?php endif; ?>
</head>
<body class="app-page">
<a class="skip" href="#main">Zum Inhalt springen</a>
<?php if (V::$bare): ?>
<main id="main" class="mc-monitor" tabindex="-1">
<?= $content ?>
</main>
<?php elseif (V::$shell !== null): ?>
<?= V::render('_admin-shell', ['identity' => $identity ?? null, 'csrf' => $csrf ?? '', 'content' => $content, 'active' => V::$shell]) ?>
<?php else: ?>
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
<?php endif; ?>
</body>
</html>
