<?php
use BlogSite\View as V;

/** @var ?object $identity @var string $csrf @var string $content @var string $active */
$can = static fn(string $p): bool => $identity !== null && $identity->can($p);
$groups = [
    'Betrieb' => [
        ['admin', '/admin', 'Cockpit', '▣', 'control.view'],
        ['monitoring', '/admin/monitoring', 'Monitoring', '▤', 'control.view'],
        ['agenten', '/admin/agenten', 'Zeitpläne und Jobs', '◷', 'control.view'],
    ],
    'Agentenplattform' => [
        ['verbindungen', '/admin/verbindungen', 'Runtimes', '◇', 'control.view'],
        ['komponenten', '/admin/komponenten', 'Komponenten', '▦', 'control.view'],
        ['catalogs', '/admin/catalogs', 'Catalogs', '❖', 'control.view'],
        ['anreicherung', '/admin/anreicherung', 'Anreicherung', '◈', 'control.view'],
        ['wissen', '/admin/wissen', 'Wissensbestand', '❏', 'control.view'],
        ['adapter', '/admin/adapter', 'Adapter-Gesundheit', '✚', 'control.view'],
        ['freigaben', '/admin/freigaben', 'Freigaben', '✓', 'control.view'],
        ['empfaenger', '/admin/empfaenger', 'Empfängerschlüssel', '⚿', 'control.view'],
        ['provider', '/admin/provider', 'KI-Provider', '✦', 'control.view'],
        ['kostenmatrix', '/admin/kostenmatrix', 'Kostenmatrix', '€', 'control.view'],
        ['kurzlinks', '/admin/kurzlinks', 'Kurz-URL', '⛓', 'admin'],
        ['mcp', '/admin/agenten/mcp-quellen', 'MCP-Integrationen', '⌘', 'control.view'],
        ['azure', '/admin/azure', 'Azure und Gruppen', '☁', 'control.view'],
        ['pruefungen', '/admin/pruefungen', 'Prüfungen', '✔', 'control.view'],
        ['mcp-plattform', '/admin/mcp-plattform', 'MCP-Plattform', '⇄', 'personal.area'],
    ],
    'Redaktion' => [
        ['workspace', '/workspace', 'Redaktion', '▤', 'personal.area'],
        ['neutext', '/workspace/entwuerfe/neu', 'Neuer Text', '✎', 'draft.create'],
    ],
    'Sicherheit' => [
        ['benutzer', '/admin/benutzer', 'Benutzer und Rollen', '♙', 'admin'],
        ['iam', '/admin/identity-access', 'Identity und Access', '⚿', 'admin'],
        ['agentbenutzer', '/admin/agent-benutzer', 'Agent-Benutzer', '♙', 'agentusers.manage'],
        ['sicherheit', '/audit', 'Audit-Protokoll', '▤', 'audit.read'],
        ['nutzung', '/admin/nutzung', 'Reichweite und Nutzung', '▥', 'audit.read'],
    ],
    'System' => [
        ['system', '/admin/system', 'Systemzustand', '●', 'admin'],
        ['einstellungen', '/admin/einstellungen', 'Einstellungen', '⚙', 'admin'],
        ['verschluesselung', '/admin/verschluesselung', 'Verschlüsselung', '⚿', 'admin'],
        ['updates', '/support/updates', 'Updates und Deployments', '↻', 'control.view'],
        ['support', '/support', 'Support', '?', 'personal.area'],
    ],
];
foreach (V::$extraNav as $g => $items) { foreach ($items as $i) { $groups[$g][] = $i; } }
?>
<div class="mc-shell" data-collapsed="false" data-open="false">
  <aside class="mc-side" id="mc-side" aria-label="Management Center">
    <a class="mc-brand" href="/admin"><span class="brand-mark" aria-hidden="true"><?= V::icon('book') ?></span><span class="lbl">Management Center</span></a>
    <nav class="mc-nav" aria-label="Administration">
      <?php foreach ($groups as $title => $items): $vis = array_values(array_filter($items, static fn($i) => $can($i[4]))); if (!$vis) { continue; } ?>
        <h2><?= V::e($title) ?></h2>
        <?php foreach ($vis as [$k, $href, $label, $ic]): ?>
          <a href="<?= V::e($href) ?>"<?= $k === $active ? ' aria-current="page"' : '' ?> title="<?= V::e($label) ?>"><span class="ic" aria-hidden="true"><?= V::e($ic) ?></span><span class="lbl"><?= V::e($label) ?></span></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="mc-foot">
      <div class="row"><span class="mc-status ok" title="Anwendung erreichbar">● <span class="lbl">Systemstatus: online</span></span></div>
      <button type="button" class="mc-btn" data-mc="theme"><span aria-hidden="true">◐</span> <span class="lbl">Design: System</span></button>
      <button type="button" class="mc-btn" data-mc="collapse" aria-label="Seitenleiste ein- oder ausklappen"><span aria-hidden="true">⇤</span><span class="lbl"> Einklappen</span></button>
      <?php if ($identity !== null): ?>
        <span class="lbl mc-help"><?= V::e($identity->name) ?></span>
        <form method="post" action="/auth/logout"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="mc-btn" type="submit"><span aria-hidden="true">⎋</span><span class="lbl"> Abmelden</span></button></form>
      <?php endif; ?>
    </div>
  </aside>
  <main id="main" class="mc-main" tabindex="-1">
    <div class="mc-top"><button type="button" class="mc-btn mc-menu" data-mc="menu" aria-expanded="false" aria-controls="mc-side">☰ Menü</button></div>
    <?= $content ?>
  </main>
</div>
