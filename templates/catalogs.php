<?php
use BlogSite\View as V;
?>
<h1>Catalogs</h1>
<?= V::render('_admin-nav', ['active' => 'catalogs']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Ein Catalog beschreibt, woher Informationen kommen, wie sie verarbeitet werden und wie lange Ergebnisse aufbewahrt werden. Er enthält weder Zugangsdaten noch Code. Neue Catalogs und ihre Quellen sind zunächst deaktiviert. Abruf und Verarbeitung laufen am Agent; auf dem Server liegen Definition, Ergebnisse und Historie. Ergebnisse werden nie automatisch veröffentlicht.</p></div></details>
<?php if (empty($catalogs)): ?><p class="meta">Noch keine Catalogs angelegt.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Name</th><th>Kategorie</th><th>Sichtbarkeit</th><th>Version</th><th>Aufbewahrung</th><th>Ergebnisse</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($catalogs as $c): ?>
    <tr>
      <td><a href="/admin/catalogs/<?= V::e($c['catalog_key']) ?>"><strong><?= V::e($c['name']) ?></strong></a><br><span class="meta"><code><?= V::e($c['catalog_key']) ?></code></span></td>
      <td><?= V::e($c['category']) ?></td>
      <td><?= $c['visibility'] === 'public' ? 'öffentlich' : 'privat (keine Ergebnisse auf dem Server)' ?></td>
      <td><?= (int) $c['current_version'] ?></td>
      <td><?= (int) $c['retention_days'] ?> Tage</td>
      <td><?= (int) $c['records'] ?></td>
      <td><?= $c['enabled'] ? 'aktiv' : 'deaktiviert' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<?php if (!empty($canManage) && !empty($templates)): ?>
<h2>Template-Bibliothek</h2>
<p class="meta">Mitgelieferte Vorlagen mit real geprüften Quellen (Stand siehe <code>docs/CATALOG-SOURCES.md</code>). Beim Übernehmen bleiben Catalog und alle Quellen deaktiviert; Nutzungsbedingungen und Abruflimits der Anbieter prüfst du vor dem Aktivieren.</p>
<table class="checks">
  <thead><tr><th>Vorlage</th><th>Quellen</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($templates as $t): ?>
    <tr><td><strong><?= V::e($t['name']) ?></strong><br><span class="meta"><?= V::e($t['description']) ?></span></td><td><?= count($t['sources']) ?></td>
      <td><form method="post" action="/admin/catalogs/vorlage" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="key" value="<?= V::e($t['id']) ?>"><button class="btn" type="submit">Übernehmen</button></form></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<?php if (!empty($canManage)): ?>
<h2>Catalog importieren oder anlegen</h2>
<form method="post" action="/admin/catalogs/import" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Definition (JSON, <code>.catalog.json</code>)<br><textarea class="field" name="json" rows="12" cols="80" required maxlength="300000" placeholder='{"id":"mein-catalog","name":"Mein Catalog","sources":[{"id":"quelle-a","type":"rss","url":"https://example.org/feed.xml","trust":"official"}]}'></textarea></label></p>
  <p class="meta">Zugangsdaten, Skripte und Befehle werden abgelehnt. Quellen starten deaktiviert.</p>
  <button class="btn btn-primary" type="submit">Speichern</button>
</form>
<?php endif; ?>
<p><a href="/admin">← Administration</a></p>
