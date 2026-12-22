<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $rows @var bool $plainOk */
?>
<h1>Artikel</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'artikel']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Veröffentlichte Artikel. „Bearbeiten“ öffnet den Editor mit einer Kopie; erst nach Prüfung und Freigabe ersetzt sie den Artikel als neue Version. Bearbeiten dürfen Administratoren, Reviewer, der Besitzer des Artikels und Benutzer, denen der Besitzer den Artikel zugewiesen hat.</p>
<?php if (!$plainOk): ?><p class="notice" role="status">Bearbeiten im Editor braucht Klartext-Entwürfe (Einstellung „Verschlüsselung“).<?= $identity->can('admin') ? ' <a href="/admin/verschluesselung">Jetzt einstellen</a>.' : '' ?></p><?php endif; ?>
<?php if (!$rows): ?><p class="meta">Noch keine veröffentlichten Artikel.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Titel</th><th>Sprache</th><th>Veröffentlicht</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
  <tr><td><?= V::e($r['title']) ?><?= (int) $r['is_test_data'] === 1 ? ' <span class="meta">(Testdaten)</span>' : '' ?><br><span class="meta"><?= V::e($r['kind'] === 'research' ? 'Recherche' : 'Blog') ?> · <?= V::e($r['slug']) ?></span></td><td><?= V::e(strtoupper($r['lang'])) ?></td><td><?= V::e(V::dateTime($r['published_at'])) ?></td>
    <td><a href="/<?= $r['kind'] === 'research' ? 'recherche' : 'blog' ?>/<?= V::e($r['slug']) ?>">Ansehen</a>
      <?php if ($plainOk && $r['can_edit']): ?><form method="post" action="/workspace/artikel/<?= (int) $r['id'] ?>/bearbeiten" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Bearbeiten</button></form><?php endif; ?>
      <a href="/workspace/artikel/<?= (int) $r['id'] ?>/versionen">Versionen</a>
      <?php if ($r['can_manage']): ?><a href="/workspace/zugriff/artikel/<?= (int) $r['id'] ?>">Zugriff</a><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
