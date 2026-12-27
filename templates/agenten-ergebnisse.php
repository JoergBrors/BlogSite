<?php
use BlogSite\Agents\ReviewTasks;
use BlogSite\View as V;

$label = ['open' => 'offen', 'adopted' => 'als Entwurf übernommen', 'dismissed' => 'verworfen'];
$limit = gmdate('Y-m-d H:i:s', time() - ReviewTasks::ASSIGNMENT_HOURS * 3600);
$mine = static fn($t) => $t['assigned_to'] === $identity->oid;
$active = static fn($t) => $t['assigned_to'] && $t['assigned_at'] >= $limit;
?>
<h1>Agenten-Ergebnisse</h1>
<p class="lead">Ergebnisse externer Agenten liegen als age-Chiffrat vor; der Server kann sie nicht lesen. <strong>Als Entwurf übernehmen</strong> legt eine Kopie des Chiffrats als dein Entwurf an (du bist dann Autor, die Prüfung übernimmt eine andere Person). Lokal öffnest du ihn mit deinem Schlüssel in der Autoren-App. Veröffentlicht wird erst nach Prüfung, Freigabe und Veröffentlichung durch Menschen.</p>
<?php if (array_filter($tasks, static fn($t) => (int) ($t['is_plain'] ?? 0) === 1)): ?><p class="meta">Ergebnisse mit dem Zeichen <strong>Klartext</strong> sind nicht verschlüsselt (Einstellung der Komponente, nur solange die Verschlüsselungs-Richtlinie Klartext erlaubt). „Als Entwurf übernehmen“ legt dafür einen Klartext-Entwurf an, nicht verschlüsselt.</p><?php endif; ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$tasks): ?><p class="meta">Noch keine Ergebnisse.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Aufgabe</th><th>Art</th><th>Agent</th><th>Eingegangen</th><th>Größe</th><th>Status</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($tasks as $t): ?>
    <tr>
      <td><code><?= (int) $t['id'] ?></code></td><td><?= V::e(['article.draft.request' => 'Entwurf', 'article.revise.request' => 'Überarbeitung', 'article.review.request' => 'Review'][(string) ($t['job_op'] ?? '')] ?? 'Lauf') ?></td><td><?= V::e($t['agent_key']) ?><?= (int) ($t['is_plain'] ?? 0) === 1 ? ' <span class="badge">Klartext</span>' : '' ?></td><td><?= V::e(V::dateTime($t['created_at'])) ?></td><td><?= number_format((int) $t['bytes'] / 1024, 1, ',', '.') ?> KB</td>
      <td><?= V::e($label[$t['state']] ?? $t['state']) ?><?= $t['draft_id'] ? ' <code>' . V::e($t['draft_id']) . '</code>' : '' ?><?= $t['dismiss_code'] ? ' (' . V::e($t['dismiss_code'] === 'geprueft' ? 'Review abgearbeitet' : $t['dismiss_code']) . ')' : '' ?>
        <?php if ($t['state'] === 'open' && $t['assigned_to']): ?><br><span class="meta"><?= $mine($t) ? 'dir zugewiesen' : ($active($t) ? 'einer anderen Person zugewiesen' : 'Zuweisung abgelaufen') ?></span><?php endif; ?></td>
      <td>
        <a href="/workspace/agenten/<?= (int) $t['id'] ?>">Ansehen</a> <a href="/workspace/agenten/<?= (int) $t['result_id'] ?>/chiffrat"><?= (int) ($t['is_plain'] ?? 0) === 1 ? 'Text laden' : 'Chiffrat laden' ?></a>
        <?php if ($t['state'] === 'open' && $mine($t)): ?>
        <form method="post" action="/workspace/agenten/<?= (int) $t['id'] ?>/freigeben" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Zuweisung zurückgeben</button></form>
        <?php elseif ($t['state'] === 'open' && !$active($t)): ?>
        <form method="post" action="/workspace/agenten/<?= (int) $t['id'] ?>/zuweisen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Mir zuweisen</button></form>
        <?php endif; ?>
        <?php if ($t['state'] === 'open' && ($mine($t) || !$active($t))): ?>
        <form method="post" action="/workspace/agenten/<?= (int) $t['id'] ?>/uebernehmen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn btn-primary" type="submit">Als Entwurf übernehmen</button></form>
        <form method="post" action="/workspace/agenten/<?= (int) $t['id'] ?>/verwerfen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
          <select class="field" name="code" aria-label="Grund"><?php foreach (ReviewTasks::DISMISS_CODES as $c): if ($c === 'geprueft') { continue; } ?><option><?= V::e($c) ?></option><?php endforeach; ?></select>
          <button class="btn" type="submit">Verwerfen</button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<p><a href="/workspace">← Arbeitsbereich</a></p>
