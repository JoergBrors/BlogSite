<?php
use BlogSite\View as V;
?>
<h1>Klartext prüfen</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'pruefungen']) ?>
<p class="lead">Entwurf <code><?= V::e($item['id']) ?></code>, Version <?= (int) $item['version_no'] ?>. Dieser Entwurf liegt im Klartext auf dem Server (Einstellung „Verschlüsselung“). Prüfsumme: <code><?= V::e($item['manifest_hash']) ?></code></p>
<pre class="rv-text" tabindex="0" aria-label="Text des Entwurfs"><?= V::e($item['text']) ?></pre>
<?php if (!empty($item['images'])): ?><p class="meta">Der Entwurf enthält <?= count($item['images']) ?> Bild(er); sie sind Teil der freigegebenen Fassung (Prüfsumme).</p><?php foreach ($item['images'] as $img): ?><p><img src="/workspace/bild/<?= V::e(substr(basename($img), 0, 64)) ?>?entwurf=<?= V::e($item['id']) ?>" alt="" class="rv-img"></p><?php endforeach; ?><?php endif; ?>
<form method="post" action="/workspace/pruefungen/<?= V::e($item['id']) ?>/freigeben" class="action-bar">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="hash" value="<?= V::e($item['manifest_hash']) ?>">
  <button class="btn btn-primary" type="submit">Freigeben</button>
</form>
<form method="post" action="/workspace/pruefungen/<?= V::e($item['id']) ?>/ablehnen" class="action-bar">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Ablehnen</button>
</form>
<p class="meta">Die Freigabe gilt nur für genau diesen Text (Prüfsumme). Wurde er inzwischen geändert, wird sie abgelehnt.</p>
<p><a href="/workspace/pruefungen">← Prüfaufgaben</a></p>
