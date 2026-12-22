<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $items */
$fmt = static fn(int $b): string => number_format($b / 1024, 1, ',', '.') . ' KB';
?>
<h1>Archiv</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'archiv']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Archivierte Artikel und Entwürfe. Beim Archivieren werden Texte, Medien und Entwurfsdaten als gzip-Paket abgelegt (verschlüsselte Entwürfe bleiben age-Chiffrat); Artikel lassen sich zurückholen. Bereits komprimierte Bilder sparen kaum Platz, Texte deutlich.</p>
<?php if (!$items): ?><p class="meta">Das Archiv ist leer.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Element</th><th>Art</th><th>Archiviert (UTC)</th><th>Größe</th><th>Aktionen</th></tr></thead><tbody>
  <?php foreach ($items as $i): ?>
    <tr><td><?= $i['kind'] === 'article' ? V::e($i['title']) : '<code>' . V::e($i['ref']) . '</code>' ?></td><td><?= $i['kind'] === 'article' ? 'Artikel' : 'Entwurf' ?></td><td><?= V::e($i['archived_at']) ?></td>
      <td><?= V::e($fmt((int) $i['gz_bytes'])) ?> <span class="meta">(roh <?= V::e($fmt((int) $i['raw_bytes'])) ?>)</span></td>
      <td><a href="/workspace/archiv/<?= (int) $i['id'] ?>/download">Paket (.gz)</a>
        <?php if ($i['kind'] === 'article'): ?><a href="/workspace/artikel/<?= (int) $i['ref'] ?>/versionen">Versionen</a>
          <?php if ($canRestore): ?><form method="post" action="/workspace/artikel/<?= (int) $i['ref'] ?>/reaktivieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Zurückholen</button></form><?php endif; ?>
        <?php else: ?><a href="/workspace/zugriff/entwurf/<?= V::e($i['ref']) ?>">Zugriff</a><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
