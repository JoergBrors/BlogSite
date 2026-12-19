<?php
declare(strict_types=1);

use BlogSite\View as V;

/** @var string $mode index|page|downloads  @var array $entries @var ?array $doc @var ?array $dl @var string $q @var ?array $results */
$groups = ['guides' => V::t('support.guides'), 'reference' => V::t('support.reference')];
?>
<main class="plain support" id="reader" tabindex="-1">
  <p><a href="/" data-nav>← <?= V::t('home.go') ?></a></p>
<?php if ($mode === 'page'): ?>
  <p><a href="/support"><?= V::t('support.back') ?></a></p>
  <h1 data-focus tabindex="-1"><?= V::e($doc['title']) ?></h1>
  <?= $doc['html'] /* beim Build aus eigenem Markdown erzeugt (Roh-HTML entfernt) */ ?>
<?php elseif ($mode === 'downloads'): ?>
  <p><a href="/support"><?= V::t('support.back') ?></a></p>
  <h1 data-focus tabindex="-1"><?= V::t('support.downloads') ?></h1>
  <?php if ($dl === null): ?>
    <p class="notice" role="status"><?= V::t('support.dl_none') ?></p>
  <?php else: ?>
    <p><?= V::t('support.dl_version') ?>: <strong><?= V::e($dl['version']) ?></strong><?= $dl['commit'] !== '' ? ' · <code>' . V::e(substr($dl['commit'], 0, 12)) . '</code>' : '' ?><?= $dl['connectApi'] !== '' ? ' · ' . V::t('support.dl_compat') . ': ' . V::e($dl['connectApi']) : '' ?></p>
    <?php if (!$dl['compatible']): ?>
    <p class="notice" role="alert"><?= V::t('support.dl_incompatible') ?></p>
    <?php else: ?>
    <?php if ($dl['image'] !== null): ?>
    <h2><?= V::t('support.dl_image') ?></h2>
    <p><code><?= V::e('docker pull ' . $dl['image']) ?></code></p>
    <p class="meta"><?= V::t('support.dl_platforms') ?>: <?= V::e(implode(', ', $dl['platforms'])) ?><?= $dl['compose'] !== null ? ' · Compose: ' . V::e($dl['compose']) : '' ?></p>
    <?php endif; ?>
    <p><?= V::t('support.dl_verify') ?></p>
    <div class="table-wrap" role="region" aria-label="<?= V::t('support.downloads') ?>" tabindex="0"><table>
      <thead><tr><th>Datei</th><th><?= V::t('support.dl_sha') ?></th></tr></thead>
      <tbody>
      <?php foreach ($dl['files'] as $f): ?>
        <tr><td><?= $f['url'] !== null ? '<a href="' . V::e($f['url']) . '" rel="noopener noreferrer">' . V::e($f['name']) . '</a>' : V::e($f['name']) . ' <span class="meta">(' . V::t('support.dl_nolink') . ')</span>' ?></td><td><code><?= V::e($f['sha256']) ?></code></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  <?php endif; ?>
<?php else: ?>
  <h1 data-focus tabindex="-1"><?= V::t('support.title') ?></h1>
  <p><?= V::t('support.lead') ?></p>
  <form action="/support" method="get" role="search" class="search-form">
    <label class="sr-only" for="sq"><?= V::t('support.search') ?></label>
    <input id="sq" name="q" type="search" value="<?= V::e($q) ?>" maxlength="80" placeholder="<?= V::t('support.search') ?>" autocomplete="off">
    <button class="btn btn-primary" type="submit"><?= V::t('support.search_go') ?></button>
  </form>
  <?php if ($results !== null): ?>
    <h2><?= V::t('support.results') ?></h2>
    <?php if (!$results): ?><p><?= V::t('support.none') ?></p><?php else: ?>
    <ul class="app-list"><?php foreach ($results as $r): ?><li><a href="/support/<?= V::e($r['slug']) ?>"><strong><?= V::e($r['title']) ?></strong></a><br><span class="meta"><?= V::e($r['snippet']) ?></span></li><?php endforeach; ?></ul>
    <?php endif; ?>
  <?php else: ?>
    <?php foreach ($groups as $g => $label): ?>
    <h2><?= $label ?></h2>
    <ul class="app-list">
      <?php foreach ($entries as $e): if ($e['group'] !== $g) { continue; } ?><li><a href="/support/<?= V::e($e['slug']) ?>"><strong><?= V::e($e['title']) ?></strong></a></li><?php endforeach; ?>
      <?php if ($g === 'guides'): ?><li><a href="/support/downloads"><strong><?= V::t('support.downloads') ?></strong></a></li><?php endif; ?>
    </ul>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>
  <?= V::render('_footer', []) ?>
</main>
