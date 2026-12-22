<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;

$kinds = ['openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'google' => 'Google', 'foundry' => 'Azure AI Foundry', 'research' => 'Recherche', 'crawler' => 'Crawler', 'mcp_gateway' => 'MCP-Gateway', 'source_watch' => 'Quellenbeobachtung', 'custom' => 'Individuell'];
?>
<h1>Neue Komponente</h1>
<?= V::render('_admin-nav', ['active' => 'komponenten']) ?>
<p><a href="/admin/komponenten">← Alle Komponenten</a></p>
<p class="lead">Schritt für Schritt: Typ und Name, Aufgabe, Zeitplan, Empfänger und Prüfung. Zugewiesen wird die Komponente danach an einer Runtime; bis dahin und bei fehlender Einrichtung läuft nichts und es entstehen keine Kosten.</p>
<p class="mc-help"><a href="/support/management-center">Hilfe: Management Center</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<form method="post" action="/admin/komponenten" class="stack" data-dirty>
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <section class="mc-panel" data-panel="typ" data-title="1 · Typ und Name">
    <p><label>Kennung (a–z, 0–9, Bindestrich) <input class="field" name="key" maxlength="27" pattern="[a-z0-9][a-z0-9\-]{1,26}" required></label></p>
    <p><label>Name <input class="field" name="name" maxlength="80" required></label></p>
    <p><label>Typ <select class="field" name="kind"><?php foreach (CS::KINDS as $k): ?><option value="<?= V::e($k) ?>"><?= V::e($kinds[$k] ?? $k) ?></option><?php endforeach; ?></select></label></p>
  </section>
  <?= V::render('_workload-fields', ['def' => ['provider' => 'mock'], 'providers' => $providers, 'recipientList' => $recipientList, 'mcpChoices' => $mcpChoices ?? [], 'mcpReported' => $mcpReported ?? [], 'knownSources' => $knownSources ?? [], 'modelChecks' => $modelChecks ?? []]) ?>
  <p class="mc-sticky"><button class="btn btn-primary" type="submit">Komponente anlegen</button> <a class="btn" href="/admin/komponenten">Abbrechen</a></p>
</form>
