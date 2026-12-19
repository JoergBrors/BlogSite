<?php
use BlogSite\View as V;

$items = ['admin' => ['/admin', 'Übersicht'], 'einstellungen' => ['/admin/einstellungen', 'Einstellungen'], 'verbindungen' => ['/admin/verbindungen', 'Verbindungen'], 'pool' => ['/admin/pool', 'Agent-Pool (veraltet)'],
    'agenten' => ['/admin/agenten', 'Zeitpläne und Jobs'], 'mcp' => ['/admin/agenten/mcp-quellen', 'MCP-Quellen'], 'benutzer' => ['/admin/benutzer', 'Benutzer']];
?>
<nav class="subnav" aria-label="Administration" style="display:flex;flex-wrap:wrap;gap:var(--space-2,8px);margin:0 0 var(--space-4,16px)">
  <?php foreach ($items as $k => [$href, $label]): ?>
    <a class="btn<?= $k === $active ? ' btn-primary' : '' ?>" href="<?= V::e($href) ?>"<?= $k === $active ? ' aria-current="page"' : '' ?>><?= V::e($label) ?></a>
  <?php endforeach; ?>
</nav>
