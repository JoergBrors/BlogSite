<?php
use BlogSite\Editorial\Versions as Vs;
use BlogSite\View as V;

/** @var array<string,mixed> $article @var list<array<string,mixed>> $list */
$base = '/workspace/artikel/' . (int) $article['id'];
?>
<h1>Versionen: <?= V::e($article['title']) ?></h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'artikel']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Jede Veröffentlichung und jede Wiederherstellung legt eine neue Version an. Eine Wiederherstellung ersetzt nichts: Sie kopiert den damaligen Stand als neue Version („Wiederherstellung von vN“), alle bisherigen Versionen bleiben erhalten.</p>
<p class="back-bar"><a class="btn btn-primary" href="/workspace/artikel">← Zurück zur Artikelübersicht</a><?php if ($diff !== null || $view !== null): ?><a class="btn" href="<?= $base ?>/versionen">← Zurück zum Verlauf</a><?php endif; ?></p>

<?php if ($diff !== null): ?>
  <h2>Vergleich v<?= (int) $from ?> → v<?= (int) $to ?></h2>
  <?php $nAdd = count(array_filter($diff, static fn(array $r): bool => $r['op'] === '+')); $nDel = count(array_filter($diff, static fn(array $r): bool => $r['op'] === '-')); ?>
  <p class="diff-summary"><span class="add">+ <?= $nAdd ?> Zeilen neu</span><span class="del">− <?= $nDel ?> Zeilen entfernt</span><?php if (!$nAdd && !$nDel): ?><span class="meta">Kein Unterschied im Text.</span><?php endif; ?></p>
  <div class="table-scroll"><table class="checks diff"><caption class="meta">Zeilenweise; „−“ entfernt, „+“ neu. <a href="<?= $base ?>/vergleich?von=<?= (int) $from ?>&amp;nach=<?= (int) $to ?>&amp;voll=1">Alles anzeigen</a></caption>
  <tbody>
  <?php foreach ($diff as $r): ?>
    <tr class="diff-<?= $r['op'] === '+' ? 'add' : ($r['op'] === '-' ? 'del' : 'same') ?>"><td class="meta"><?= $r['a'] ?? '' ?></td><td class="meta"><?= $r['b'] ?? '' ?></td><td aria-label="<?= $r['op'] === '+' ? 'neu' : ($r['op'] === '-' ? 'entfernt' : 'unverändert') ?>"><code><?= $r['op'] === '=' || $r['op'] === '~' ? '&nbsp;' : V::e($r['op'] === '-' ? '−' : '+') ?></code></td><td><pre class="diff-line"><?= V::e($r['text']) ?></pre></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php elseif ($view !== null): ?>
  <h2>Version <?= V::e(Vs::label($view)) ?><?= (int) $view['is_current'] === 1 ? ' (aktuell)' : '' ?></h2>
  <p class="meta">Veröffentlicht <?= V::e(V::dateTime($view['published_at'])) ?> · Prüfsumme <code><?= V::e(substr((string) $view['manifest_hash'], 0, 16)) ?>…</code></p>
  <p>
    <?php if ((int) $view['is_current'] !== 1): ?><a class="btn" href="<?= $base ?>/vergleich?von=<?= (int) $view['version_no'] ?>&amp;nach=<?= (int) $list[0]['version_no'] ?>">Mit aktueller Version vergleichen</a>
      <?php if ($canRestore): ?><form method="post" action="/workspace/veroeffentlichen/artikel/<?= (int) $article['id'] ?>/version/<?= (int) $view['version_no'] ?>/wiederherstellen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="back" value="versionen"><button class="btn btn-primary" type="submit">Als neue Version wiederherstellen</button></form><?php endif; ?>
    <?php endif; ?>
  </p>
  <article class="reader"><?= \BlogSite\Markdown::toHtml((string) $view['body_md']) ?></article>
<?php endif; ?>

<h2>Verlauf</h2>
<form method="get" action="<?= $base ?>/vergleich" class="inline">
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Version</th><th>Veröffentlicht</th><th>Aktionen</th><th>von</th><th>nach</th></tr></thead><tbody>
  <?php foreach ($list as $i => $v): ?>
    <tr><td><strong><?= V::e(Vs::label($v)) ?></strong><?= (int) $v['is_current'] === 1 ? ' <span class="meta">aktuell</span>' : '' ?></td><td><?= V::e(V::dateTime($v['published_at'])) ?></td>
      <td><a href="<?= $base ?>/versionen?v=<?= (int) $v['version_no'] ?>">Ansehen</a><?php if (isset($list[$i + 1])): ?> · <a href="<?= $base ?>/vergleich?von=<?= (int) $list[$i + 1]['version_no'] ?>&amp;nach=<?= (int) $v['version_no'] ?>">Änderungen</a><?php endif; ?></td>
      <td><input type="radio" name="von" value="<?= (int) $v['version_no'] ?>" aria-label="Vergleich von <?= (int) $v['version_no'] ?>"<?= $i === 1 ? ' checked' : '' ?>></td>
      <td><input type="radio" name="nach" value="<?= (int) $v['version_no'] ?>" aria-label="Vergleich nach <?= (int) $v['version_no'] ?>"<?= $i === 0 ? ' checked' : '' ?>></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php if (count($list) > 1): ?><button class="btn" type="submit">Gewählte Versionen vergleichen</button><?php endif; ?>
</form>
