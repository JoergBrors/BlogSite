<?php
use BlogSite\Mcp\Diagnostics;
use BlogSite\View as V;

$titles = [1 => 'Client wählen', 2 => 'Rechte wählen', 3 => 'Verbinden', 4 => 'Prüfen'];
$self = '/admin/mcp-plattform/client-einrichten';
$q = static fn(array $extra): string => $self . '?' . http_build_query($extra);
$keep = ['client' => $kind, 'profile' => $profile];
?>
<h1>Client verbinden</h1>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<p class="lead">Der Assistent führt in vier Schritten durch die Verbindung eines KI-Clients. Er ändert nichts an BlogSite und zeigt keine Zugangsdaten; Rechte vergibst du erst auf der Zustimmungsseite des Clients.</p>
<ol class="cs-steps" aria-label="Schritte">
<?php foreach ($titles as $n => $t): ?><li<?= $n === $step ? ' aria-current="step"' : '' ?>><?= $n < $step ? '<a href="' . V::e($q($keep + ['schritt' => $n])) . '">' . V::e($t) . '</a>' : V::e($t) ?></li><?php endforeach; ?>
</ol>

<?php if ($step === 1): ?>
<form method="get" action="<?= V::e($self) ?>" class="stack">
  <input type="hidden" name="schritt" value="2"><input type="hidden" name="profile" value="<?= V::e($profile) ?>">
  <fieldset><legend>Welchen Client möchtest du verbinden?</legend>
  <?php foreach ($kinds as $id => $k): ?><p><label class="mc-check"><input type="radio" name="client" value="<?= V::e($id) ?>"<?= $id === $kind ? ' checked' : '' ?>> <?= V::e($k['label']) ?></label></p><?php endforeach; ?>
  </fieldset>
  <p><button class="btn btn-primary" type="submit">Weiter</button></p>
</form>

<?php elseif ($step === 2): ?>
<form method="get" action="<?= V::e($self) ?>" class="stack">
  <input type="hidden" name="schritt" value="3"><input type="hidden" name="client" value="<?= V::e($kind) ?>">
  <fieldset><legend>Was soll <?= V::e($kinds[$kind]['label']) ?> dürfen?</legend>
  <?php foreach ($profiles as $id => $p): if ($id === 'catalog_engineer' && empty($canEngineering)) { continue; } ?>
    <p><label class="mc-check"><input type="radio" name="profile" value="<?= V::e($id) ?>"<?= $id === $profile ? ' checked' : '' ?>> <strong><?= V::e((string) ($p['setupLabel'] ?? $p['label'])) ?></strong></label><br><span class="meta"><?= V::e((string) $p['description']) ?> Rechte: <?= V::e(implode(', ', $p['scopes'])) ?>.</span></p>
  <?php endforeach; ?>
  </fieldset>
  <p><a class="btn" href="<?= V::e($q($keep + ['schritt' => 1])) ?>">Zurück</a> <button class="btn btn-primary" type="submit">Weiter</button></p>
</form>

<?php elseif ($step === 3): ?>
<h2>Verbindungsdaten für <?= V::e($kinds[$kind]['label']) ?></h2>
<dl class="cs-endpoints"><?php foreach ($endpoints as $label => $url): ?><dt><?= V::e($label) ?></dt><dd><code><?= V::e($url) ?></code></dd><?php endforeach; ?></dl>
<h3>Vorgehen</h3>
<ol><?php foreach ($kinds[$kind]['steps'] as $s): ?><li><?= V::e($s) ?></li><?php endforeach; ?></ol>
<p class="meta">Die Bezeichnungen in fremden Oberflächen können abweichen. Rechte: <?= V::e($plan['scopes'] ? implode(', ', $plan['scopes']) : 'keine') ?>.
<?php if (in_array('engineering:propose', $plan['scopes'], true)): ?> Engineering braucht zusätzlich eine Freigabe je Client: Der Client verbindet sich zuerst einmal, danach gibst du ihn unter MCP-Plattform → Clients für Engineering frei und er autorisiert neu. Aktiviert wird nie etwas.<?php endif; ?></p>
<p><a class="btn" href="<?= V::e($q($keep + ['schritt' => 2])) ?>">Zurück</a> <a class="btn btn-primary" href="<?= V::e($q($keep + ['schritt' => 4])) ?>">Verbindung prüfen</a></p>

<?php else: ?>
<?php $overall = Diagnostics::overall($checks); ?>
<h2>Prüfung für <?= V::e($plan['label']) ?></h2>
<p class="notice" role="<?= $overall === 'READY' ? 'status' : 'alert' ?>"><strong>Gesamt: <?= V::e(Diagnostics::LABELS[$overall] ?? $overall) ?>.</strong> Die Prüfung liest nur den Zustand von BlogSite; ob der Client sich verbinden kann, zeigt erst sein erster Anmeldeversuch.</p>
<div class="table-scroll"><table class="checks"><thead><tr><th scope="col">Prüfung</th><th scope="col">Ergebnis</th><th scope="col">Hinweis und nächster Schritt</th></tr></thead><tbody>
<?php foreach ($checks as $c): ?><tr><td><?= V::e($c['label']) ?><?= $c['optional'] ? ' <span class="meta">(optional)</span>' : '' ?></td><td><?= V::e(Diagnostics::LABELS[$c['state']] ?? $c['state']) ?></td><td><?= V::e($c['detail']) ?><?= $c['action'] !== '' ? '<br><span class="meta">' . V::e($c['action']) . '</span>' : '' ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p><a class="btn" href="<?= V::e($q($keep + ['schritt' => 3])) ?>">Zurück</a> <a class="btn" href="/admin/mcp-plattform?tab=clients">Verbundene Clients ansehen</a> <a class="btn" href="/admin/mcp-plattform?tab=diagnose">Diagnose je Client</a> <a class="btn" href="/admin/mcp-plattform/einrichtung?profile=<?= V::e($profile) ?>">Profil anwenden</a></p>
<?php endif; ?>
<p><a href="/admin/mcp-plattform">Zurück zur MCP-Plattform</a></p>
