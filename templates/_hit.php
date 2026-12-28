<?php
use BlogSite\View as V;
/** @var array<string,mixed> $it */
$isCurrent = ($current ?? '') !== '' && ($it['path'] ?? '') === $current;
?>
<li><a class="hit hit-<?= V::e($it['kind']) ?>" href="<?= V::e($it['url']) ?>" data-nav data-hit<?= $isCurrent ? ' aria-current="page"' : '' ?>>
  <span class="tile"><?= V::icon(['research' => 'radar', 'outside' => 'heart'][$it['kind']] ?? 'book') ?></span>
  <span class="hit-text"><span class="tag"><?= V::e($it['kindLabel']) ?><?= $it['test'] ? V::e(BlogSite\I18n::t('misc.test_suffix')) : '' ?></span><strong><?= V::e($it['title']) ?></strong><span class="meta"><?= V::e($it['meta']) ?></span></span>
</a></li>
