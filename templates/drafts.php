<?php
use BlogSite\View as V;
?>
<h1><?= !empty($plainUpload) ? 'Entwürfe' : 'Verschlüsselte Entwürfe' ?></h1>
<?php if (!empty($plainUpload)): ?><p class="lead">Verschlüsselte Entwürfe (age-Chiffrat) kann der Server nicht lesen. <strong>Klartext ist erlaubt</strong> (Einstellung „Verschlüsselung“): hochgeladenes Markdown oder Paket wird im Server gespeichert und ist für Reviewer und Publisher lesbar.</p>
<?php else: ?><p class="lead">Hier liegen ausschließlich age-Chiffrate. Der Server kann sie nicht lesen und kennt keine Titel. Verschlüsselt wird lokal in der Autoren-App.</p><?php endif; ?>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'entwuerfe']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<h2><?= !empty($plainUpload) ? 'Entwurf hochladen' : 'Chiffrat hochladen' ?></h2>
<?php if (!empty($uploadOff)): ?><p class="notice" role="status">Das Hochladen ist in den Verschlüsselungs-Einstellungen gesperrt.</p><?php else: ?>
<form method="post" action="/workspace/entwuerfe" enctype="multipart/form-data" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label for="draft">Datei aus der Autoren-App („Chiffrat für Upload“, Endung .age)</label>
  <input id="draft" name="draft" type="file" accept="<?= !empty($plainUpload) ? '.age,.md,.json' : '.age' ?>" required class="field">
  <?php if (!empty($plainUpload)): ?><p class="meta">Auch erlaubt: Markdown (<code>.md</code>, mit Frontmatter) oder Paket (<code>.json</code>) im Klartext. Die Prüfsumme berechnet der Server.</p><?php endif; ?>
  <p class="meta">Heißt die Datei <code>entwurf-&lt;ID&gt;.age</code>, wird der vorhandene Entwurf mit dieser ID aktualisiert (neue Version). Sonst entsteht ein neuer Entwurf. Maximal 12 MB (inklusive Bilder).</p>
  <button class="btn btn-primary" type="submit">Hochladen</button>
</form>
<?php endif; ?>

<?php
$isArch = static fn(array $d): bool => ($d['status'] ?? '') === 'ARCHIVED';
$archived = [];
foreach ([['Eigener Entwurf', $drafts], ['Zugewiesen', $assigned ?? []], ['Von anderen', $others ?? []]] as [$src, $rowsIn]) {
    foreach ($rowsIn as $d) { if ($isArch($d)) { $d['_src'] = $src; $archived[] = $d; } }
}
$drafts = array_values(array_filter($drafts, static fn(array $d): bool => !$isArch($d)));
$assigned = array_values(array_filter($assigned ?? [], static fn(array $d): bool => !$isArch($d)));
$others = array_values(array_filter($others ?? [], static fn(array $d): bool => !$isArch($d)));
?>
<h2>Deine Entwürfe</h2>
<?php if (!$drafts): ?><p class="meta">Noch keine Entwürfe.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>ID</th><th>Status</th><th>Version</th><th>Größe</th><th>Geändert (UTC)</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($drafts as $d): ?>
    <tr>
      <td><code><?= V::e($d['id']) ?></code></td><td><?= V::e($d['status']) ?><?= (int) ($d['is_plain'] ?? 0) === 1 ? ' <span class="meta">(Klartext)</span>' : '' ?></td><td><?= (int) $d['version_no'] ?></td>
      <td><?= V::e(number_format((int) $d['size'] / 1024, 1, ',', '.')) ?> KB</td><td><?= V::e($d['updated_at']) ?></td>
      <td>
        <?php if ((int) ($d['is_plain'] ?? 0) === 1 && $d['status'] === 'DRAFT'): ?><a class="btn" href="/workspace/entwuerfe/<?= V::e($d['id']) ?>/bearbeiten">Bearbeiten</a><?php endif; ?>
        <?php if ((int) ($d['is_plain'] ?? 0) !== 1): ?><a href="/workspace/entwuerfe/<?= V::e($d['id']) ?>/chiffrat">Chiffrat laden</a><?php endif; ?>
        <a href="/workspace/zugriff/entwurf/<?= V::e($d['id']) ?>">Zugriff</a>
        <?php $act = fn(string $a, string $label, bool $hash = false) => print('<form method="post" action="/workspace/entwuerfe/' . V::e($d['id']) . '/' . $a . '" class="inline"><input type="hidden" name="csrf" value="' . V::e($csrf) . '">' . (($hash && (int) ($d['is_plain'] ?? 0) !== 1) ? '<input class="field" name="hash" placeholder="Prüfsumme (64 Hex)" size="20" required pattern="[0-9a-fA-F]{64}" aria-label="Prüfsumme aus der Autoren-App">' : '') . '<button class="btn" type="submit">' . V::e($label) . '</button></form>'); ?>
        <?php if ($d['status'] === 'DRAFT'): $act('einreichen', 'Zur Prüfung einreichen', true); $act('loeschen', 'Löschen');
        elseif (in_array($d['status'], ['IN_REVIEW', 'APPROVED'], true)): $act('zurueckziehen', 'Zurückziehen');
        elseif ($d['status'] === 'PUBLISHED'): $act('neufassung', 'Neue Fassung'); endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<?php
$short = static fn(string $oid): string => '…' . substr($oid, -6);
foreach ([['Mir zugewiesen', $assigned ?? [], 'Entwürfe anderer, bei denen du Bearbeiten oder Prüfen darfst.'], ['Alle Entwürfe anderer', $others ?? [], 'Administratoren und Reviewer sehen und bearbeiten alle Entwürfe.']] as [$title, $list, $help]):
    if (!$list) { continue; } ?>
<h2><?= V::e($title) ?></h2><p class="meta"><?= V::e($help) ?></p>
<div class="table-scroll"><table class="checks"><thead><tr><th>ID</th><th>Besitzer</th><th>Status</th><th>Version</th><th>Geändert (UTC)</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($list as $d): ?>
  <tr><td><code><?= V::e($d['id']) ?></code></td><td><span class="meta" title="Pseudonyme Kennung"><?= V::e($short((string) $d['author_oid'])) ?></span></td><td><?= V::e($d['status']) ?><?= (int) $d['is_plain'] === 1 ? ' <span class="meta">(Klartext)</span>' : ' <span class="meta">(verschlüsselt)</span>' ?></td><td><?= (int) $d['version_no'] ?></td><td><?= V::e($d['updated_at']) ?></td>
    <td><?php if ((int) $d['is_plain'] === 1 && $d['status'] === 'DRAFT'): ?><a class="btn" href="/workspace/entwuerfe/<?= V::e($d['id']) ?>/bearbeiten">Bearbeiten</a><?php endif; ?>
      <?php if (!empty($d['roles']) && str_contains((string) $d['roles'], 'review') && $d['status'] === 'IN_REVIEW'): ?><a class="btn" href="/workspace/pruefungen">Prüfen</a><?php endif; ?>
      <?php if ($identity->can('editorial.all')): ?><a href="/workspace/zugriff/entwurf/<?= V::e($d['id']) ?>">Zugriff</a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endforeach; ?>
<?php if ($archived): ?>
<h2>Archiv (<?= count($archived) ?>) <a class="meta" href="/workspace/archiv">Zum Archiv</a></h2>
<details><summary>Archivierte Entwürfe anzeigen</summary>
<div class="table-scroll"><table class="checks"><thead><tr><th>ID</th><th>Herkunft</th><th>Version</th><th>Geändert (UTC)</th><th>Aktionen</th></tr></thead><tbody>
<?php foreach ($archived as $d): ?>
  <tr><td><code><?= V::e($d['id']) ?></code></td><td><?= V::e($d['_src']) ?></td><td><?= (int) $d['version_no'] ?></td><td><?= V::e($d['updated_at']) ?></td><td><a href="/workspace/zugriff/entwurf/<?= V::e($d['id']) ?>">Zugriff</a></td></tr>
<?php endforeach; ?></tbody></table></div>
</details>
<?php endif; ?>
<p><a href="/workspace">← Arbeitsbereich</a></p>
