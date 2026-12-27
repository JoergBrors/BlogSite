<?php
use BlogSite\Catalog\CatalogImport;
use BlogSite\View as V;
?>
<h1>Import prüfen</h1>
<?= V::render('_admin-nav', ['active' => 'catalogs']) ?>
<p class="meta">Modus: <strong><?= V::e(CatalogImport::MODES[$post['mode']] ?? $post['mode']) ?></strong>. Es wird noch nichts gespeichert. Importierte Catalogs und alle Quellen bleiben deaktiviert; Zugangsdaten und Code sind nicht Teil eines Catalogs.</p>
<?php foreach ($plans as $p): $d = $p['definition']; ?>
  <section>
    <h2><?= V::e($d['name']) ?> <span class="meta"><code><?= V::e($d['id']) ?></code> · Version <?= V::e($d['version']) ?> · <?= $d['visibility'] === 'public' ? 'öffentlich' : 'privat' ?> · <?= count($d['sources']) ?> Quellen</span></h2>
    <ul><?php foreach ($p['diff'] as $line): ?><li><?= V::e($line) ?></li><?php endforeach; ?></ul>
    <?php foreach ($p['warnings'] as $w): ?><p class="notice" role="status"><?= V::e($w) ?></p><?php endforeach; ?>
    <details class="help"><summary>Quellen</summary><ul><?php foreach ($d['sources'] as $s): ?><li><strong><?= V::e($s['name']) ?></strong> (<?= V::e($s['type']) ?>, <?= V::e($s['trust']) ?>) <code><?= V::e($s['url']) ?></code></li><?php endforeach; ?></ul></details>
  </section>
<?php endforeach; ?>
<form method="post" action="/admin/catalogs/import" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <input type="hidden" name="format" value="<?= V::e($post['format']) ?>"><input type="hidden" name="mode" value="<?= V::e($post['mode']) ?>">
  <input type="hidden" name="imp_id" value="<?= V::e($post['imp_id']) ?>"><input type="hidden" name="imp_name" value="<?= V::e($post['imp_name']) ?>"><input type="hidden" name="new_id" value="<?= V::e($post['new_id']) ?>">
  <input type="hidden" name="raw" value="<?= V::e($post['raw']) ?>">
  <button class="btn btn-primary" type="submit">Importieren</button> <a class="btn" href="/admin/catalogs">Abbrechen</a>
</form>
