<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

$names = [];
foreach ($runtimes as $r) { $names[(int) $r['id']] = $r['name']; }
$kinds = ['openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'google' => 'Google', 'foundry' => 'Azure AI Foundry', 'research' => 'Recherche', 'crawler' => 'Crawler', 'mcp_gateway' => 'MCP-Gateway', 'source_watch' => 'Quellenbeobachtung', 'custom' => 'Individuell'];
?>
<h1>Komponenten</h1>
<?= V::render('_admin-nav', ['active' => 'komponenten']) ?>
<p class="lead">Eine Komponente ist eine fachliche Aufgabe (z. B. Recherche mit einem KI-Anbieter). Sie braucht kein eigenes Zertifikat: Du legst sie hier an und weist sie einer Runtime zu. Die Runtime führt sie lokal aus; BlogSite plant und startet nichts.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<p><a class="btn btn-primary" href="/admin/komponenten/neu">Neue Komponente (Assistent)</a> <a class="btn" href="/admin/komponenten/vorlagen">Vorlagen: Import, Export, Einreichungen</a></p>

<h2><?= !empty($archive) ? 'Archivierte Komponenten' : 'Komponenten' ?></h2>
<p><?= !empty($archive) ? '<a href="/admin/komponenten">← Aktive Komponenten</a>' : '<a href="/admin/komponenten?archiv=1">Archivierte anzeigen</a>' ?></p>
<?php if (!$items): ?><p class="meta">Noch keine Komponenten.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Name</th><th>Typ</th><th>Runtime</th><th>Version</th><th>Status</th><?php if (empty($archive)): ?><th>Lauf</th><?php endif; ?></tr></thead>
  <tbody><?php foreach ($items as $w): ?>
    <tr>
      <td><strong><a href="/admin/komponenten/<?= V::e($w['workload_key']) ?>"><?= V::e($w['name']) ?></a></strong><br><span class="meta"><code><?= V::e($w['workload_key']) ?></code></span></td>
      <td><?= V::e($kinds[$w['kind']] ?? $w['kind']) ?></td>
      <td><?= $w['active_conn'] ? V::e($names[(int) $w['active_conn']] ?? '#' . $w['active_conn']) : ($w['pending_conn'] ? 'Übergabe an ' . V::e($names[(int) $w['pending_conn']] ?? '') : '<span class="meta">nicht zugewiesen</span>') ?></td>
      <td><?= (int) $w['current_version'] ?></td>
      <td><?php $hi = \BlogSite\Connect\Hints::health(json_decode((string) ($w['definition'] ?? ''), true) ?: []); ?><?= (int) $w['enabled'] ? ($hi ? '<strong>⚠ Einrichtung erforderlich</strong><br><span class="meta">' . V::e(\BlogSite\Connect\Hints::label($hi[0])) . '</span>' : 'aktiv') : 'deaktiviert' ?></td>
      <?php if (empty($archive)): ?><td><?php $dp = $deploy[$w['workload_key']] ?? null; if ($dp === null): ?><span class="meta">nicht zugewiesen</span><?php elseif (!(int) $w['enabled']): ?><span class="meta">deaktiviert</span><?php elseif (!$dp['ok']): ?><span class="meta" id="dp-<?= V::e($w['workload_key']) ?>">⚠ <?= V::e($dp['reason']) ?></span><?php if ($dp['conn'] > 0): ?><form method="post" action="/admin/komponenten/<?= V::e($w['workload_key']) ?>/synchronisieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Agent jetzt synchronisieren</button></form><?php endif; ?><?php else: ?><form method="post" action="/admin/komponenten/<?= V::e($w['workload_key']) ?>/ausfuehren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Jetzt ausführen</button></form><?php endif; ?></td><?php endif; ?>
    </tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
