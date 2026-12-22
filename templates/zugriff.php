<?php
use BlogSite\Editorial\Access;
use BlogSite\View as V;

/** @var string $kind @var string $ref @var string $title @var string $back @var ?string $owner @var list<array<string,string>> $list @var array<string,list<array<string,string>>> $candidates */
$short = static fn(string $oid): string => '…' . substr($oid, -6);
$roleName = static fn(string $roles): string => implode(', ', array_map(static fn($r) => str_replace('BlogSite.', '', $r), array_filter(explode(',', $roles)))) ?: 'unbekannt';
?>
<h1>Zugriff verwalten</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => $kind === 'artikel' ? 'artikel' : 'entwuerfe']) ?>
<p><a href="<?= V::e($back) ?>">← Zurück</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead"><?= $kind === 'artikel' ? 'Artikel „' . V::e($title) . '“' : 'Entwurf <code>' . V::e($ref) . '</code>' ?>. Besitzer: <strong><?= $owner ? V::e($short($owner)) : 'nicht erfasst (nur Administratoren und Reviewer verwalten den Zugriff)' ?></strong>.</p>
<p class="meta">Administratoren und Reviewer haben auf alles Zugriff. Allen anderen gibst du hier gezielt <strong>Bearbeiten</strong> (Text ändern) oder <strong>Prüfen</strong> (freigeben oder zurückweisen). Wer mitbearbeitet hat, kann dieselbe Fassung nicht selbst freigeben. Benutzer erscheinen mit einer pseudonymen Kennung und ihren Rollen (es werden keine Namen gespeichert).</p>
<h2>Zugewiesen</h2>
<?php if (!$list): ?><p class="meta">Noch niemand zugewiesen.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Benutzer</th><th>Rollen</th><th>Darf</th><th>Aktion</th></tr></thead><tbody>
<?php foreach ($list as $a): ?>
  <tr><td><code><?= V::e($short($a['user_oid'])) ?></code></td><td><?= V::e($roleName($a['roles'])) ?></td><td><?= V::e(Access::ROLE_LABEL[$a['role']] ?? $a['role']) ?></td>
    <td><form method="post" action="/workspace/zugriff/<?= V::e($kind) ?>/<?= V::e($ref) ?>" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="op" value="remove"><input type="hidden" name="user" value="<?= V::e($a['user_oid']) ?>"><input type="hidden" name="role" value="<?= V::e($a['role']) ?>"><button class="btn" type="submit">Entfernen</button></form></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<h2>Jemanden zuweisen</h2>
<?php foreach (['edit' => 'Bearbeiten', 'review' => 'Prüfen'] as $role => $label): ?>
<form method="post" action="/workspace/zugriff/<?= V::e($kind) ?>/<?= V::e($ref) ?>" class="rd-assign">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="op" value="add"><input type="hidden" name="role" value="<?= V::e($role) ?>">
  <label for="as-<?= V::e($role) ?>"><?= V::e($label) ?> darf</label>
  <select class="field" id="as-<?= V::e($role) ?>" name="user" required><option value="">– Benutzer wählen –</option>
    <?php foreach ($candidates[$role] as $c): if ($owner !== null && $c['oid'] === $owner) { continue; } ?><option value="<?= V::e($c['oid']) ?>"><?= V::e($short($c['oid'])) ?> (<?= V::e($roleName($c['roles'])) ?>)</option><?php endforeach; ?></select>
  <button class="btn btn-primary" type="submit"><?= V::e($label) ?> zuweisen</button>
</form>
<?php endforeach; ?>
<p class="meta">Es erscheinen Benutzer, die sich schon einmal angemeldet haben und eine passende Rolle besitzen: Bearbeiten – Autor, Redakteur, Reviewer, Administrator; Prüfen – Redakteur, Reviewer, Publisher, Administrator.</p>
