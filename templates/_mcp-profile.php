<?php
use BlogSite\View as V;

/** Gemeinsame Profilauswahl für Setup-Assistent und MCP-Plattform (eine Registry: BlogSite\Mcp\Profiles).
 *  Erwartet: $profiles, $selected, $plan, $checks, $current, $csrf, $applyAction, $viewAction, $applyHidden (name=>value), $base */
$stateText = ['READY' => 'bereit', 'CONFIGURATION_REQUIRED' => 'Konfiguration nötig', 'SCOPE_MISSING' => 'Scope fehlt', 'ROLE_MISSING' => 'App-Rolle fehlt', 'CLIENT_APPROVAL_REQUIRED' => 'Client-Freigabe nötig', 'TOOL_DISABLED' => 'Werkzeug aus', 'REAUTH_REQUIRED' => 'Neuautorisierung nötig', 'RUNTIME_UNAVAILABLE' => 'Runtime nicht erreichbar', 'VERSION_MISMATCH' => 'Version zu alt', 'BLOCKED' => 'blockiert'];
$overall = \BlogSite\Mcp\Diagnostics::overall($checks);
?>
<form method="get" action="<?= V::e($viewAction) ?>" class="stack">
  <fieldset><legend>Wofür soll MCP genutzt werden?</legend>
  <?php foreach ($profiles as $id => $p): ?>
    <p><label class="mc-check"><input type="radio" name="profile" value="<?= V::e($id) ?>"<?= $id === $selected ? ' checked' : '' ?>> <strong><?= V::e((string) ($p['setupLabel'] ?? $p['label'])) ?></strong></label><br><span class="meta"><?= V::e($p['description']) ?></span></p>
  <?php endforeach; ?>
  </fieldset>
  <p><button class="btn" type="submit">Zusammenfassung anzeigen</button></p>
</form>

<h3>Zusammenfassung: <?= V::e($plan['label']) ?></h3>
<ul>
  <li><strong>Rechte (Scopes):</strong> <?= V::e($plan['scopes'] ? implode(', ', $plan['scopes']) : 'keine') ?></li>
  <li><strong>Zulässige Anmeldung:</strong> <?= V::e($plan['auth'] ? implode(', ', array_map(static fn($a) => $a === 'oauth' ? 'OAuth' : 'persönliches Token', $plan['auth'])) : 'keine') ?></li>
  <li><strong>Werkzeugfreigaben:</strong> <?= count($plan['enable']) ?> werden eingeschaltet, <?= count($plan['already']) ?> sind schon an<?= $plan['disable'] ? ', ' . count($plan['disable']) . ' werden ausgeschaltet' : '' ?>. Andere Freigaben bleiben unverändert.</li>
  <?php foreach ($plan['roles'] as $scope => $rs): ?><li><strong>App-Rolle für <?= V::e($scope) ?>:</strong> <?= V::e(implode(' oder ', $rs)) ?></li><?php endforeach; ?>
  <?php foreach ($plan['restrictions'] as $r): ?><li>Grenze: <?= V::e($r) ?></li><?php endforeach; ?>
  <?php foreach ($plan['runtime'] as $r): ?><li>Voraussetzung: <?= V::e($r) ?></li><?php endforeach; ?>
</ul>
<?php if ($plan['enable']): ?><details class="help"><summary>Diese Werkzeuge werden eingeschaltet</summary><div class="help-body"><p class="meta"><?= V::e(implode(', ', $plan['enable'])) ?></p></div></details><?php endif; ?>

<h3>Prüfungen</h3>
<p class="<?= $overall === 'READY' ? 'notice' : 'notice' ?>" role="<?= $overall === 'READY' ? 'status' : 'alert' ?>"><strong>Gesamt: <?= V::e($stateText[$overall] ?? $overall) ?>.</strong> <?= $overall === 'READY' ? 'Alle nachweisbaren Voraussetzungen sind erfüllt.' : 'Es fehlen Voraussetzungen; die Einrichtung ist trotzdem möglich, das Profil wirkt aber erst, wenn sie erfüllt sind.' ?></p>
<div class="table-scroll"><table class="checks"><thead><tr><th scope="col">Prüfung</th><th scope="col">Ergebnis</th><th scope="col">Hinweis und nächste Schritte</th></tr></thead><tbody>
<?php foreach ($checks as $c): ?><tr><td><?= V::e($c['label']) ?><?= $c['optional'] ? ' <span class="meta">(optional)</span>' : '' ?></td><td><?= V::e($stateText[$c['state']] ?? $c['state']) ?></td><td><?= V::e($c['detail']) ?><?= $c['action'] !== '' ? '<br><span class="meta">' . V::e($c['action']) . '</span>' : '' ?></td></tr><?php endforeach; ?>
</tbody></table></div>

<?php if ($plan['external']): ?>
<h3>Aufgaben außerhalb von BlogSite</h3>
<ol><?php foreach ($plan['external'] as $t): ?><li><strong><?= V::e($t['title']) ?></strong><br><span class="meta"><?= V::e($t['how']) ?></span></li><?php endforeach; ?></ol>
<?php endif; ?>

<form method="post" action="<?= V::e($applyAction) ?>" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="profile" value="<?= V::e($selected) ?>">
  <?php foreach ($applyHidden as $k => $v): ?><input type="hidden" name="<?= V::e($k) ?>" value="<?= V::e($v) ?>"><?php endforeach; ?>
  <?php if ($plan['needsConfirm']): ?><p class="notice" role="alert"><?= $selected === 'off' ? 'Alle MCP-Werkzeugfreigaben werden ausgeschaltet.' : 'Dieses Profil nutzt erhöhte Rechte. Es werden nur Werkzeugfreigaben geändert; Tokens, Clients und Rollen vergibt niemand automatisch.' ?></p>
  <label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Ich habe die Zusammenfassung gelesen und bestätige die Änderung ausdrücklich.</label><?php endif; ?>
  <p><button class="btn btn-primary" type="submit" name="act" value="apply">Profil anwenden</button><?= $applyExtra ?? '' ?></p>
</form>
