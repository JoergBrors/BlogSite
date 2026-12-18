<?php use BlogSite\View as V; ?>
<h1>Agenten-Ergebnisse</h1>
<p class="lead">Ergebnisse externer Agenten liegen als age-Chiffrat vor. Der Server kann sie nicht lesen. Lade das Chiffrat, importiere es in deiner lokalen Autoren-App (Import, nur mit deinem Schlüssel) und prüfe den Text. Veröffentlicht wird erst nach Review und Freigabe durch Menschen.</p>
<?php if (!$results): ?><p class="meta">Noch keine Ergebnisse.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>ID</th><th>Agent</th><th>Eingegangen</th><th>Größe</th><th>Prüfsumme</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($results as $r): ?>
    <tr><td><code><?= (int) $r['id'] ?></code></td><td><?= V::e($r['agent_key']) ?></td><td><?= V::e(V::dateTime($r['created_at'])) ?></td><td><?= number_format((int) $r['bytes'] / 1024, 1, ',', '.') ?> KB</td><td><code><?= V::e(substr($r['cipher_sha256'], 0, 12)) ?>…</code></td>
      <td><a href="/workspace/agenten/<?= (int) $r['id'] ?>/chiffrat">Chiffrat laden</a></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<p><a href="/workspace">← Arbeitsbereich</a></p>
