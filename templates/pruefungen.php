<?php
use BlogSite\View as V;
?>
<h1>Prüfungen</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'pruefungen']) ?>
<p class="lead">Eingereichte Entwürfe anderer Autoren. Klartext-Entwürfe liest du direkt im Browser. Bei verschlüsselten lädst du das Chiffrat, importierst es in deiner Autoren-App (der Autor muss für dich verschlüsselt haben), prüfst den Text und bestätigst die dort angezeigte Prüfsumme.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$items): ?><p class="meta">Keine Entwürfe zur Prüfung.</p>
<?php if (!empty($ownInReview)): ?><p class="notice" role="status"><strong><?= (int) $ownInReview ?> eigener Entwurf<?= $ownInReview === 1 ? '' : 'e' ?></strong> wartet<?= $ownInReview === 1 ? '' : 'en' ?> auf Prüfung. Das Vier-Augen-Prinzip verbietet, eigene Entwürfe selbst zu prüfen: Eine andere Person mit Prüfrecht (Reviewer oder Administrator) oder ein Benutzer, dem du die Prüfung unter „Entwürfe → Zugriff“ zugewiesen hast, muss freigeben. Du kannst den Entwurf unter „Entwürfe“ auch zurückziehen.<?php if ($identity->can('admin')): ?> Als Administrator kannst du das Vier-Augen-Prinzip unter <a href="/admin/einstellungen">Einstellungen → Sicherheit</a> ausschalten.<?php endif; ?></p><?php endif; ?>
<?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>ID</th><th>Version</th><th>Eingereichte Prüfsumme</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($items as $d): ?>
    <tr>
      <td><code><?= V::e($d['id']) ?></code></td><td><?= (int) $d['version_no'] ?></td><td><code><?= V::e(substr((string) $d['manifest_hash'], 0, 16)) ?>…</code></td>
      <td>
        <?php if (!empty($reviewOff)): ?><span class="meta">Prüfen ist in den Verschlüsselungs-Einstellungen gesperrt.</span>
        <?php elseif ((int) ($d['is_plain'] ?? 0) === 1): ?><a class="btn btn-primary" href="/workspace/pruefungen/<?= V::e($d['id']) ?>/ansicht">Text prüfen und freigeben</a>
        <?php else: ?>
        <a href="/workspace/pruefungen/<?= V::e($d['id']) ?>/chiffrat">Chiffrat laden</a>
        <form method="post" action="/workspace/pruefungen/<?= V::e($d['id']) ?>/freigeben" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
          <input class="field" name="hash" placeholder="Geprüfte Prüfsumme (64 Hex)" size="20" required pattern="[0-9a-fA-F]{64}" aria-label="Prüfsumme aus der Autoren-App">
          <button class="btn btn-primary" type="submit">Freigeben</button>
        </form>
        <?php endif; ?>
        <form method="post" action="/workspace/pruefungen/<?= V::e($d['id']) ?>/ablehnen" class="inline">
          <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Ablehnen</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<p class="meta">Eigene Entwürfe kannst du nicht prüfen (Vier-Augen-Prinzip). Jede Änderung nach der Einreichung macht eine Freigabe ungültig.</p>
<p><a href="/workspace">← Arbeitsbereich</a></p>
