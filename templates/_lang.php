<?php
use BlogSite\I18n;
use BlogSite\View as V;

/** Sprachumschalter: vollständiger Seitenwechsel (setzt das Cookie), kein data-nav. Artikel springen zur Übersetzung. */
$langUri = $uri ?? '/';
$langAlt = [];
foreach ($alternates ?? [] as $alt) {
    $langAlt[$alt['lang']] = '/' . ($alt['kind'] === 'research' ? 'recherche' : 'blog') . '/' . $alt['slug'];
}
if (count(I18n::enabled()) > 1):
?>
<nav class="lang-switch" aria-label="<?= V::t('lang.switch') ?>">
  <?php foreach (I18n::enabled() as $l): $href = isset($langAlt[$l]) ? I18n::switchUrl($l, $langAlt[$l]) : I18n::switchUrl($l, $langUri); ?>
    <a href="<?= V::e($href) ?>" lang="<?= V::e($l) ?>" hreflang="<?= V::e($l) ?>"<?= I18n::lang() === $l ? ' aria-current="true"' : '' ?>><?= V::e(strtoupper($l)) ?></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
