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

<h2>Neue Komponente</h2>
<form method="post" action="/admin/komponenten" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Kennung (a–z, 0–9, Bindestrich) <input class="field" name="key" maxlength="27" pattern="[a-z0-9][a-z0-9\-]{1,26}" required></label></p>
  <p><label>Name <input class="field" name="name" maxlength="80" required></label></p>
  <p><label>Typ <select class="field" name="kind"><?php foreach (CS::KINDS as $k): ?><option value="<?= V::e($k) ?>"><?= V::e($kinds[$k] ?? $k) ?></option><?php endforeach; ?></select></label></p>
  <?= V::render('_workload-fields', ['def' => ['provider' => 'mock'], 'providers' => $providers]) ?>
  <p><button class="btn btn-primary" type="submit">Komponente anlegen</button></p>
</form>

<h2>Komponenten</h2>
<?php if (!$items): ?><p class="meta">Noch keine Komponenten.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Name</th><th>Typ</th><th>Runtime</th><th>Version</th><th>Status</th></tr></thead>
  <tbody><?php foreach ($items as $w): ?>
    <tr>
      <td><strong><a href="/admin/komponenten/<?= V::e($w['workload_key']) ?>"><?= V::e($w['name']) ?></a></strong><br><span class="meta"><code><?= V::e($w['workload_key']) ?></code></span></td>
      <td><?= V::e($kinds[$w['kind']] ?? $w['kind']) ?></td>
      <td><?= $w['active_conn'] ? V::e($names[(int) $w['active_conn']] ?? '#' . $w['active_conn']) : ($w['pending_conn'] ? 'Übergabe an ' . V::e($names[(int) $w['pending_conn']] ?? '') : '<span class="meta">nicht zugewiesen</span>') ?></td>
      <td><?= (int) $w['current_version'] ?></td>
      <td><?php $hi = \BlogSite\Connect\Hints::health(json_decode((string) ($w['definition'] ?? ''), true) ?: []); ?><?= (int) $w['enabled'] ? ($hi ? '<strong>⚠ Einrichtung erforderlich</strong><br><span class="meta">' . V::e(\BlogSite\Connect\Hints::label($hi[0])) . '</span>' : 'aktiv') : 'deaktiviert' ?></td>
    </tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
