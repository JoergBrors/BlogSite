<?php
declare(strict_types=1);

use BlogSite\Legal;
use BlogSite\View as V;

/** @var string $legalPage */
$lang = \BlogSite\I18n::lang();
$ready = Legal::ready();
$d = Legal::data();
$content = (require __DIR__ . '/legal-content.php')[$lang] ?? [];
$title = V::t('footer.' . match ($legalPage) { 'impressum' => 'imprint', 'datenschutz' => 'privacy', default => 'disclaimer' });
?>
<main class="plain" id="reader" tabindex="-1">
  <p><a href="/" data-nav>← <?= V::t('home.go') ?></a></p>
  <h1 data-focus tabindex="-1"><?= V::e($title) ?></h1>
<?php if (!$ready): ?>
  <p class="notice" role="status"><?= V::t('legal.pending') ?></p>
<?php else: ?>
  <?php if ($legalPage === 'impressum'): ?>
  <p><strong><?= V::e($d['LEGAL_NAME']) ?></strong><br><?= V::e($d['LEGAL_STREET']) ?><br><?= V::e($d['LEGAL_CITY']) ?><?= $d['LEGAL_COUNTRY'] !== '' ? '<br>' . V::e($d['LEGAL_COUNTRY']) : '' ?></p>
  <p><?= V::t('legal.contact') ?>: <a href="mailto:<?= V::e($d['LEGAL_EMAIL']) ?>"><?= V::e($d['LEGAL_EMAIL']) ?></a><?= $d['LEGAL_PHONE'] !== '' ? '<br>' . V::t('legal.phone') . ': ' . V::e($d['LEGAL_PHONE']) : '' ?></p>
  <?php if ($d['LEGAL_REGISTER'] !== ''): ?><p><?= V::t('legal.register') ?>: <?= V::e($d['LEGAL_REGISTER']) ?></p><?php endif; ?>
  <?php if ($d['LEGAL_VAT'] !== ''): ?><p><?= V::t('legal.vat') ?>: <?= V::e($d['LEGAL_VAT']) ?></p><?php endif; ?>
  <?php if ($d['LEGAL_RESPONSIBLE'] !== ''): ?><p><?= V::t('legal.responsible') ?>: <?= V::e($d['LEGAL_RESPONSIBLE']) ?></p><?php endif; ?>
  <?php else: ?>
    <?php if ($legalPage === 'datenschutz'): ?>
    <h2><?= V::t('legal.controller') ?></h2>
    <p><?= V::e($d['LEGAL_NAME']) ?>, <?= V::e($d['LEGAL_STREET']) ?>, <?= V::e($d['LEGAL_CITY']) ?> · <a href="mailto:<?= V::e($d['LEGAL_EMAIL']) ?>"><?= V::e($d['LEGAL_EMAIL']) ?></a></p>
    <?php endif; ?>
    <?php foreach ($content[$legalPage] ?? [] as $h => $text): ?>
    <h2><?= V::e($h) ?></h2>
    <p><?= V::e($text) ?></p>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>
  <?= V::render('_footer', []) ?>
</main>
