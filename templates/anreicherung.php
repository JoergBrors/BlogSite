<?php
use BlogSite\View as V;
$ov = $ov ?? ['v2' => [], 'v1' => []];
$hidden = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '">';
$libIcons = ['article' => '▤', 'shield' => '◈', 'laptop' => '▭', 'cloud' => '☁', 'network' => '⌘', 'book' => '❖', 'scale' => '⚖', 'json' => '{}'];
?>
<h1>Anreicherung</h1>
<?= V::render('_admin-nav', ['active' => 'anreicherung']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="meta">Zentrale Verwaltung der regelbasierten Anreicherung (SchemaVersion 2). Die Regeln selbst pflegst du je Catalog im Reiter „Anreicherung“. Abgerufen wird ausschließlich am Agent.</p>

<section aria-labelledby="h-ov">
  <h2 id="h-ov">Catalogs mit Anreicherung</h2>
  <?php if (!$ov['v2']): ?>
    <p class="meta">Noch kein Catalog mit SchemaVersion 2. Lege unten aus einem V1-Catalog eine V2-Kopie an oder importiere eine V2-Datei.</p>
  <?php else: ?>
  <div class="table-wrap" role="region" aria-label="Catalogs mit Anreicherung" tabindex="0"><table class="checks">
    <thead><tr><th>Catalog</th><th>Sichtbarkeit</th><th>Anreicherung</th><th>Regeln aktiv</th><th>7 Tage ok / Fehler</th><th>Letzter Lauf</th></tr></thead>
    <tbody>
    <?php foreach ($ov['v2'] as $r): ?>
      <tr>
        <td><a href="/admin/catalogs/<?= V::e($r['key']) ?>?tab=anreicherung"><strong><?= V::e($r['name']) ?></strong></a><br><span class="meta"><?= V::e($r['key']) ?><?= $r['enabled'] ? '' : ' · Catalog aus' ?></span></td>
        <td><?= V::e($r['visibility']) ?></td>
        <td><strong><?= $r['on'] ? 'an' : 'aus' ?></strong></td>
        <td><?= (int) $r['active'] ?> von <?= (int) $r['rules'] ?></td>
        <td><?= (int) $r['ok'] ?> / <?= (int) $r['failed'] ?></td>
        <td><?= $r['last_at'] ? V::e(substr((string) $r['last_at'], 0, 16)) . ' UTC' : '<span class="meta">noch kein Lauf</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php if (!empty($summary)): ?>
<?= V::render('_enrich-monitor', ['en' => $summary, 'heading' => 'Monitoring (alle Catalogs)', 'sid' => '-central']) ?>
<?php endif; ?>

<section aria-labelledby="h-lib">
  <h2 id="h-lib">Lookup-Bibliothek</h2>
  <p class="meta">Wähle eine Vorlage und den V2-Catalog, in den sie übernommen werden soll. Der Assistent prüft sie; gespeichert wird erst danach, die Regel startet deaktiviert. Die Vorlage wird kopiert: Hosts, Limits und Extraktion passt du je Catalog an, sie stehen danach in dessen JSON-Definition. Die zentrale Vorlage bleibt unverändert.</p>
  <ul class="enr-lib">
  <?php foreach ($lib as $t): ?>
    <li class="enr-tile<?= $t['available'] ? '' : ' off' ?>">
      <span class="tile" aria-hidden="true"><?= V::e($libIcons[$t['icon']] ?? '•') ?></span>
      <strong><?= V::e($t['title']) ?></strong><span class="meta"><?= V::e($t['subtitle']) ?></span>
      <?php if ($t['available'] && $ov['v2']): ?>
      <form method="get" action="/admin/anreicherung/verwenden" class="inline">
        <input type="hidden" name="tpl" value="<?= V::e($t['id']) ?>">
        <select class="field" name="catalog" aria-label="Ziel-Catalog für <?= V::e($t['title']) ?>">
          <?php foreach ($ov['v2'] as $r): ?><option value="<?= V::e($r['key']) ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn" type="submit">Verwenden</button>
      </form>
      <?php elseif ($t['available']): ?><span class="meta">Zuerst einen V2-Catalog anlegen.</span>
      <?php else: ?><span class="meta">geplant</span><?php endif; ?>
      <?php if ($t['note'] !== ''): ?><span class="meta"><?= V::e($t['note']) ?></span><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
</section>

<section aria-labelledby="h-v1">
  <h2 id="h-v1">Catalogs mit SchemaVersion 1</h2>
  <?php if (!$ov['v1']): ?><p class="meta">Keine V1-Catalogs vorhanden.</p><?php else: ?>
  <p class="meta">Diese Catalogs laufen unverändert weiter. Mit einer V2-Kopie bekommst du einen eigenen Catalog mit Anreicherung; das Original bleibt erhalten.</p>
  <div class="table-wrap" role="region" aria-label="V1-Catalogs" tabindex="0"><table class="checks">
    <thead><tr><th>Catalog</th><th>Sichtbarkeit</th><?php if (!empty($canManage)): ?><th>Als V2-Kopie</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($ov['v1'] as $r): ?>
      <tr>
        <td><a href="/admin/catalogs/<?= V::e($r['key']) ?>"><strong><?= V::e($r['name']) ?></strong></a><br><span class="meta"><?= V::e($r['key']) ?></span></td>
        <td><?= V::e($r['visibility']) ?></td>
        <?php if (!empty($canManage)): ?>
        <td><form method="post" action="/admin/catalogs/v2-kopie" class="inline"><?= $hidden ?><input type="hidden" name="key" value="<?= V::e($r['key']) ?>">
          <input class="field" name="new_id" required maxlength="60" pattern="[a-z0-9][a-z0-9.\-]{2,59}" value="<?= V::e(substr($r['key'], 0, 55) . '-v2') ?>" aria-label="ID der V2-Kopie von <?= V::e($r['name']) ?>">
          <button class="btn" type="submit">Als V2-Kopie anlegen</button></form></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
