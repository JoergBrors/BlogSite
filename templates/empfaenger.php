<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

/** @var list<array<string,mixed>> $items */
?>
<h1>Empfängerschlüssel</h1>
<?= V::render('_admin-nav', ['active' => 'empfaenger']) ?>
<p class="lead">Hier stehen nur <strong>öffentliche</strong> age-Schlüssel (<code>age1…</code>). Damit verschlüsselt die Runtime Ergebnisse, bevor sie BlogSite erreichen. Der private Schlüssel bleibt bei dir und wird nie hier eingegeben.</p>
<p class="mc-help"><a href="/support/management-center">Hilfe: Empfängerschlüssel</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if ($canManage): ?>
<h2>Empfänger hinzufügen</h2>
<form method="post" action="/admin/empfaenger" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="80" required></label></p>
  <p><label>Öffentlicher Schlüssel <input class="field" name="public_key" maxlength="100" placeholder="age1…" required></label></p>
  <p><button class="btn btn-primary" type="submit">Hinzufügen</button></p>
</form>
<?php endif; ?>
<h2>Vorhandene Empfänger</h2>
<?php if (!$items): ?><p class="meta">Noch keine Empfänger. Ohne Empfänger zeigt eine Komponente „Einrichtung erforderlich“.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Name</th><th>Fingerabdruck</th><th>Status</th><th>Verwendet von</th><?php if ($canManage): ?><th>Aktionen</th><?php endif; ?></tr></thead>
  <tbody><?php foreach ($items as $r): ?>
    <tr>
      <td><strong><?= V::e($r['name']) ?></strong></td>
      <td><code><?= V::e(CS::fingerprint($r['public_key'])) ?></code></td>
      <td><?= $r['status'] === 'active' ? 'aktiv' : 'stillgelegt' ?></td>
      <td><?= $r['used_by'] ? V::e(implode(', ', $r['used_by'])) : '<span class="meta">–</span>' ?></td>
      <?php if ($canManage): ?><td>
        <?php if ($r['status'] === 'active'): ?>
        <form method="post" action="/admin/empfaenger/<?= (int) $r['id'] ?>/stilllegen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Stilllegen</button></form>
        <details><summary>Ersetzen (Rotation)</summary>
          <form method="post" action="/admin/empfaenger/<?= (int) $r['id'] ?>/rotieren" class="stack">
            <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
            <p><label>Neuer Name <input class="field" name="name" maxlength="80" required></label></p>
            <p><label>Neuer öffentlicher Schlüssel <input class="field" name="public_key" maxlength="100" placeholder="age1…" required></label></p>
            <p><button class="btn" type="submit">Ersetzen und Komponenten aktualisieren</button></p>
          </form>
        </details>
        <?php endif; ?>
      </td><?php endif; ?>
    </tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
