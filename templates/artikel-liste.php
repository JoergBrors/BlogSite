<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $rows @var bool $plainOk */
?>
<h1>Artikel</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'artikel']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Veröffentlichte Artikel. „Bearbeiten“ öffnet den Editor mit einer Kopie; erst nach Prüfung und Freigabe ersetzt sie den Artikel als neue Version. Bearbeiten dürfen Administratoren, Reviewer, der Besitzer des Artikels und Benutzer, denen der Besitzer den Artikel zugewiesen hat.</p>
<p class="back-bar"><a class="btn<?= $archive ? '' : ' btn-primary' ?>" href="/workspace/artikel">Veröffentlicht</a><a class="btn<?= $archive ? ' btn-primary' : '' ?>" href="/workspace/archiv">Archiv (<?= (int) $archivedCount ?>)</a></p>
<?php if ($archive): ?><p class="meta">Archivierte Artikel sind öffentlich nicht mehr sichtbar. Ihre Versionen bleiben erhalten; „Zurückholen“ veröffentlicht sie wieder.</p><?php endif; ?>
<?php if (!$plainOk): ?><p class="notice" role="status">Bearbeiten im Editor braucht Klartext-Entwürfe (Einstellung „Verschlüsselung“).<?= $identity->can('admin') ? ' <a href="/admin/verschluesselung">Jetzt einstellen</a>.' : '' ?></p><?php endif; ?>
<script src="/assets/js/article-overlay.js" defer></script>
<?php if (!$rows): ?><p class="meta"><?= $archive ? 'Das Archiv ist leer.' : 'Noch keine veröffentlichten Artikel.' ?></p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Titel</th><th>Sprache</th><th>Veröffentlicht</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
  <tr><td><?= V::e($r['title']) ?><?= (int) $r['is_test_data'] === 1 ? ' <span class="meta">(Testdaten)</span>' : '' ?><br><span class="meta"><?= V::e(['research' => 'KI-Recherche', 'outside' => 'Persönlicher Blog'][$r['kind']] ?? 'Technischer Blog') ?> · <?= V::e($r['slug']) ?></span></td><td><?= V::e(strtoupper($r['lang'])) ?></td><td><?= V::e(V::dateTime($r['published_at'])) ?></td>
    <td><?php if (!$archive): ?><a href="/workspace/artikel/<?= (int) $r['id'] ?>/ansicht" data-overlay data-title="<?= V::e($r['title']) ?>">Ansehen</a><?php endif; ?>
      <?php if (!$archive && $plainOk && $r['can_edit']): ?><form method="post" action="/workspace/artikel/<?= (int) $r['id'] ?>/bearbeiten" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Bearbeiten</button></form><?php endif; ?>
      <a href="/workspace/artikel/<?= (int) $r['id'] ?>/versionen">Versionen</a>
      <?php if ($canArchive): ?><form method="post" action="/workspace/artikel/<?= (int) $r['id'] ?>/<?= $archive ? 'reaktivieren' : 'archivieren' ?>" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit"><?= $archive ? 'Zurückholen' : 'Archivieren' ?></button></form><?php endif; ?>
      <?php if ($canArchive && !$archive): ?><form method="post" action="/workspace/artikel/<?= (int) $r['id'] ?>/verschieben" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><label class="sr-only" for="mv-<?= (int) $r['id'] ?>">Verschieben nach</label><select class="field" id="mv-<?= (int) $r['id'] ?>" name="area"><?php foreach (['blog' => 'Technischer Blog', 'recherche' => 'KI-Recherche', 'outside' => 'Persönlicher Blog'] as $av => $al): if ($av === \BlogSite\Editorial\Areas::area((string) $r['kind'])) { continue; } ?><option value="<?= V::e($av) ?>"><?= V::e($al) ?></option><?php endforeach; ?></select> <button class="btn" type="submit">Verschieben</button></form><?php endif; ?>
      <?php if ($r['can_manage']): ?><a href="/workspace/zugriff/artikel/<?= (int) $r['id'] ?>">Zugriff</a><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
