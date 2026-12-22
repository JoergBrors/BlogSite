<?php
use BlogSite\View as V;
?>
<h1>Veröffentlichung</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'veroeffentlichen']) ?>
<p class="lead">Erst mit dem Veröffentlichungspaket gelangt der Klartext auf den Server. Das Paket muss exakt der freigegebenen Fassung entsprechen (gleiche Prüfsumme), sonst wird es abgelehnt.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$items): ?><p class="meta">Keine freigegebenen oder veröffentlichten Entwürfe.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>ID</th><th>Status</th><th>Version</th><th>Freigegebene Prüfsumme</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($items as $d): ?>
    <tr>
      <td><code><?= V::e($d['id']) ?></code></td><td><?= V::e($d['status']) ?></td><td><?= (int) $d['version_no'] ?></td><td><code><?= V::e(substr((string) $d['approved_hash'], 0, 16)) ?>…</code></td>
      <td>
      <?php if ($d['status'] === 'APPROVED' && !empty($publishOff)): ?><span class="meta">Gesperrt (Verschlüsselungs-Einstellungen).</span>
      <?php elseif ($d['status'] === 'APPROVED' && (int) ($d['is_plain'] ?? 0) === 1 && !empty($publishPlain)): ?>
        <form method="post" action="/workspace/veroeffentlichen/<?= V::e($d['id']) ?>/publizieren" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn btn-primary" type="submit">Veröffentlichen (Klartext-Entwurf)</button>
        </form>
      <?php elseif ($d['status'] === 'APPROVED'): ?>
        <form method="post" action="/workspace/veroeffentlichen/<?= V::e($d['id']) ?>/publizieren" enctype="multipart/form-data" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
          <input class="field" type="file" name="package" accept=".md,.json,text/markdown,application/json" required aria-label="Veröffentlichungspaket (.md oder .json mit Bildern)">
          <button class="btn btn-primary" type="submit">Veröffentlichen</button>
        </form>
      <?php else: ?>
        <form method="post" action="/workspace/veroeffentlichen/<?= V::e($d['id']) ?>/archivieren" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Archivieren</button>
        </form>
      <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<h2>Frühere Versionen wiederherstellen</h2>
<?php if (empty($versions)): ?><p class="meta">Keine veröffentlichten Artikel.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Artikel</th><th>Version</th><th>Veröffentlicht</th><th>Aktion</th></tr></thead>
  <tbody>
  <?php foreach ($versions as $v): ?>
    <tr><td><?= V::e($v['title']) ?> <span class="meta">(<?= V::e($v['slug']) ?>)</span></td><td><?= V::e(\BlogSite\Editorial\Versions::label($v)) ?></td><td><?= V::e(V::dateTime($v['published_at'])) ?></td>
      <td><a href="/workspace/artikel/<?= (int) $v['article_id'] ?>/versionen?v=<?= (int) $v['version_no'] ?>">Ansehen</a> · <a href="/workspace/artikel/<?= (int) $v['article_id'] ?>/versionen">Verlauf</a> ·
      <?php if ((int) $v['is_current'] === 1): ?><span class="meta">aktuell</span><?php else: ?>
        <form method="post" action="/workspace/veroeffentlichen/artikel/<?= (int) $v['article_id'] ?>/version/<?= (int) $v['version_no'] ?>/wiederherstellen" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Wiederherstellen</button>
        </form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="meta">Wiederhergestellt wird exakt der damals freigegebene Inhalt. Archivierte Artikel bleiben archiviert.</p>
<?php endif; ?>
<p><a href="/workspace">← Arbeitsbereich</a></p>
