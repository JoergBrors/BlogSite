<?php
use BlogSite\Auth\{Authorization, IamConfig};
use BlogSite\View as V;

$short = static fn(string $r): string => preg_replace('/^BlogSite\./', '', $r);
$u = static fn(string $t): string => '/admin/identity-access?tab=' . $t;
$roles = IamConfig::grantable();
$perms = Authorization::permissions();
$labels = ['personal.area' => 'Persönlicher Bereich', 'draft.create' => 'Entwürfe anlegen', 'content.edit' => 'Inhalte bearbeiten', 'review.perform' => 'Prüfen', 'editorial.all' => 'Redaktionelle Aufsicht', 'publish' => 'Veröffentlichen', 'admin' => 'Administration', 'audit.read' => 'Audit lesen', 'agent.submit' => 'Agent-Einreichung', 'agent.results.read' => 'Agent-Ergebnisse lesen', 'freigabe.view' => 'Freigaben ansehen', 'control.view' => 'Control Plane ansehen', 'runtime.manage' => 'Runtimes verwalten', 'workload.manage' => 'Workloads, Catalogs und Anreicherung verwalten', 'workload.operate' => 'Workloads betreiben', 'mcp.manage' => 'MCP-Clients und Werkzeuge verwalten', 'security.manage' => 'Sicherheitseinstellungen', 'agentusers.manage' => 'Agent-Benutzer verwalten', 'iam.manage' => 'Identity und Access ändern'];
$cfgRoles = static fn(string $p): array => IamConfig::effectiveRoles($p, $cfg);
?>
<h1>Identity und Access</h1>
<p class="meta lead">Rollenzuordnung, Berechtigungen und Client-Rechte an einer Stelle</p>
<?= V::render('_admin-nav', ['active' => 'iam']) ?>
<?= V::render('_flash', ['message' => $message ?? null, 'ok' => $ok ?? true, 'action' => null]) ?>
<nav class="mc-tabs" aria-label="Bereiche von Identity und Access"><?php foreach ($tabs as $tid => $tl): ?><a href="<?= V::e($u($tid)) ?>"<?= $tab === $tid ? ' aria-current="page"' : '' ?>><?= V::e($tl) ?></a><?php endforeach; ?></nav>
<?php if (!$manage): ?><p class="notice" role="status">Nur ansehen: Änderungen darf ausschließlich ein Administrator (Berechtigung iam.manage) vornehmen.</p><?php endif; ?>

<?php if ($tab === 'uebersicht'): ?>
<section aria-labelledby="iam-ueber">
<h2 id="iam-ueber" class="section-title">So wird entschieden</h2>
<ol class="meta">
  <li>Microsoft Entra ID liefert Identität und App-Rollen. Rollen werden nur dort vergeben.</li>
  <li>Das Rollen-Mapping ordnet zusätzliche Entra-Werte einer internen Rolle zu (Standardrollen bleiben fest).</li>
  <li>Die Berechtigungsmatrix legt fest, welche interne Rolle welche Berechtigung hat. Jede Prüfung läuft serverseitig an einer Stelle.</li>
  <li>Für MCP-Clients gilt zusätzlich: Freigabe des Clients je Scope und ausdrückliche Zustimmung der Person.</li>
</ol>
<ul class="mc-kpis">
  <li><a class="mc-kpi" href="<?= V::e($u('historie')) ?>"><strong><?= $active ? 'Revision ' . (int) $active['id'] : 'Standard' ?></strong><span><?= $active ? 'aktive Konfiguration' : 'keine eigene Konfiguration, Code-Standard gilt' ?></span></a></li>
  <li><a class="mc-kpi" href="<?= V::e($u('mapping')) ?>"><strong><?= count($cfg['map']) ?></strong><span>zusätzliche Rollenzuordnungen</span></a></li>
  <li><a class="mc-kpi" href="<?= V::e($u('matrix')) ?>"><strong><?= count($cfg['grants']) ?></strong><span>abweichende Berechtigungen</span></a></li>
  <li><a class="mc-kpi" href="<?= V::e($u('benutzer')) ?>"><strong><?= count($users) ?></strong><span>bekannte Benutzer</span></a></li>
</ul>
<p class="meta">Fest im Code und nicht änderbar: Redaktionelle Rechte (Vier-Augen-Prinzip), Administration, Identity und Access, Agent-Einreichung. Dem Administrator kann keine Control-Plane-Berechtigung entzogen werden, und die Administratorrolle lässt sich nie per Mapping vergeben (Schutz vor Aussperrung und Selbstprivilegierung).</p>
</section>
<?php endif; ?>

<?php if ($tab === 'mapping'): ?>
<section aria-labelledby="iam-map">
<h2 id="iam-map" class="section-title">Rollen-Mapping</h2>
<p class="meta">Die acht Standardrollen (BlogSite.*) werden unverändert übernommen. Hier ordnest du zusätzliche App-Rollenwerte aus Entra einer internen Rolle zu. Die Änderung gilt bei der nächsten Anmeldung der Person.</p>
<form method="post" action="/admin/identity-access/mapping" class="iam-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="table-scroll" tabindex="0" role="region" aria-label="Rollen-Mapping"><table class="checks"><thead><tr><th>Entra-Rollenwert</th><th>Interne Rolle</th></tr></thead><tbody>
  <?php $rows = []; foreach ($cfg['map'] as $k => $v) { $rows[] = [$k, $v]; } for ($i = 0; $i < 3; $i++) { $rows[] = ['', '']; } foreach ($rows as $n => [$k, $v]): ?>
    <tr><td><label><span class="sr-only">Entra-Rollenwert <?= $n + 1 ?></span><input class="field" name="claim[]" value="<?= V::e($k) ?>" maxlength="64" pattern="[A-Za-z0-9._\-]{2,64}"<?= $manage ? '' : ' disabled' ?>></label></td>
      <td><label><span class="sr-only">Interne Rolle <?= $n + 1 ?></span><select class="field" name="role[]"<?= $manage ? '' : ' disabled' ?>><?php foreach (array_diff($roles, [Authorization::ADMIN]) as $r): ?><option value="<?= V::e($r) ?>"<?= $v === $r ? ' selected' : '' ?>><?= V::e($short($r)) ?></option><?php endforeach; ?></select></label></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php if ($manage): ?><label>Begründung (Pflicht, 5 bis 200 Zeichen) <input class="field" name="note" required minlength="5" maxlength="200"></label>
  <p><button class="btn btn-primary" type="submit">Mapping speichern</button></p><?php endif; ?>
</form>
</section>
<?php endif; ?>

<?php if ($tab === 'matrix'): ?>
<section aria-labelledby="iam-matrix">
<h2 id="iam-matrix" class="section-title">Berechtigungsmatrix</h2>
<p class="meta">Häkchen = Rolle hat die Berechtigung. Gesperrte Zeilen sind fest im Code. Markierte Zellen weichen vom Standard ab. Der Administrator behält seine Control-Plane-Rechte immer.</p>
<form method="post" action="/admin/identity-access/matrix" class="iam-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="table-scroll" tabindex="0" role="region" aria-label="Berechtigungsmatrix"><table class="checks"><thead><tr><th>Berechtigung</th><?php foreach ($roles as $r): ?><th><?= V::e($short($r)) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($perms as $p): $edit = in_array($p, IamConfig::EDITABLE, true); $eff = $cfgRoles($p); $base = Authorization::defaultRolesFor($p); ?>
    <tr><td><strong><?= V::e($labels[$p] ?? $p) ?></strong><br><code><?= V::e($p) ?></code><?= $edit ? '' : ' <span class="meta">(fest im Code)</span>' ?></td>
    <?php foreach ($roles as $r): $on = in_array($r, $eff, true); $floor = $r === Authorization::ADMIN && in_array($r, $base, true); $diff = $on !== in_array($r, $base, true); ?>
      <td<?= $diff ? ' class="iam-diff"' : '' ?>><?php if ($edit && $manage && !$floor): ?><label><span class="sr-only"><?= V::e($short($r)) ?>: <?= V::e($labels[$p] ?? $p) ?></span><input type="checkbox" name="grant[<?= V::e($p) ?>][]" value="<?= V::e($r) ?>"<?= $on ? ' checked' : '' ?>></label><?php else: ?><span aria-label="<?= $on ? 'ja' : 'nein' ?>"><?= $on ? '✓' : '–' ?></span><?php endif; ?></td>
    <?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php if ($manage): ?><label>Begründung (Pflicht, 5 bis 200 Zeichen) <input class="field" name="note" required minlength="5" maxlength="200"></label>
  <p><button class="btn btn-primary" type="submit">Matrix speichern</button></p><?php endif; ?>
</form>
</section>
<?php endif; ?>

<?php if ($tab === 'benutzer'): ?>
<section aria-labelledby="iam-user">
<h2 id="iam-user" class="section-title">Benutzer und effektive Berechtigungen</h2>
<p class="meta">Stand der letzten Anmeldung. Die Berechtigungen werden mit der aktuellen Matrix berechnet.</p>
<?php if (!$users): ?><p class="meta">Keine Benutzer bekannt.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Benutzer"><table class="checks"><thead><tr><th>Kennung</th><th>Rollen</th><th>Effektive Berechtigungen</th></tr></thead><tbody>
<?php foreach ($users as $x): $has = array_values(array_filter($perms, static fn($p) => Authorization::can($x['roles'], $p))); ?>
  <tr><td><code><?= V::e($x['oid']) ?></code></td><td><?= $x['roles'] ? V::e(implode(', ', array_map($short, $x['roles']))) : '–' ?></td><td><?= V::e(implode(', ', $has) ?: '–') ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($tab === 'clients'): ?>
<section aria-labelledby="iam-clients">
<h2 id="iam-clients" class="section-title">MCP-Clients und freigegebene Scopes</h2>
<p class="meta">Die Freigabe je Client und Scope pflegst du unter MCP-Plattform → OAuth-Clients. Hier siehst du den Stand. Ein Client erhält nie automatisch Administratorrechte; jeder erhöhte Scope braucht zusätzlich die Einzelzustimmung der Person.</p>
<?php if (!$clients): ?><p class="meta">Keine OAuth-Clients.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="MCP-Clients"><table class="checks"><thead><tr><th>Client</th><th>Aktiv</th><th>Freigegebene erhöhte Scopes</th></tr></thead><tbody>
<?php foreach ($clients as $c): ?><tr><td><?= V::e($c['name']) ?></td><td><?= (int) $c['enabled'] === 1 ? 'ja' : 'nein' ?></td><td><?= V::e(implode(', ', $c['approved']) ?: 'keine') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<p><a class="btn" href="/admin/mcp-plattform">MCP-Plattform öffnen</a></p>
</section>
<?php endif; ?>

<?php if ($tab === 'simulator'): ?>
<section aria-labelledby="iam-sim">
<h2 id="iam-sim" class="section-title">Berechtigungssimulator</h2>
<p class="meta">Rein lesend: Es wird nichts geändert und kein Zugang erzeugt.</p>
<form method="get" action="/admin/identity-access" class="iam-form">
  <input type="hidden" name="tab" value="simulator">
  <fieldset><legend>Rollen der Person</legend><?php foreach ($roles as $r): ?><label class="inline-check"><input type="checkbox" name="roles[]" value="<?= V::e($r) ?>"<?= $sim && in_array($r, $sim['roles'], true) ? ' checked' : '' ?>> <?= V::e($short($r)) ?></label> <?php endforeach; ?></fieldset>
  <label>Berechtigung <select class="field" name="perm"><option value="">– keine –</option><?php foreach ($perms as $p): ?><option value="<?= V::e($p) ?>"<?= $sim && $sim['perm'] === $p ? ' selected' : '' ?>><?= V::e(($labels[$p] ?? $p) . ' (' . $p . ')') ?></option><?php endforeach; ?></select></label>
  <label>MCP-Client <select class="field" name="client"><option value="">– keiner –</option><?php foreach ($clients as $c): ?><option value="<?= V::e($c['client_id']) ?>"<?= $sim && $sim['client'] === $c['client_id'] ? ' selected' : '' ?>><?= V::e($c['name']) ?></option><?php endforeach; ?></select></label>
  <p><button class="btn btn-primary" type="submit">Simulieren</button></p>
</form>
<?php if ($sim): ?>
  <?php if ($sim['explain']): ?><p class="<?= $sim['explain']['allowed'] ? 'meta' : 'notice' ?>" role="status"><strong><?= $sim['explain']['allowed'] ? 'Erlaubt' : 'Verweigert' ?>:</strong> <?= V::e($sim['explain']['reason']) ?><?= $sim['explain']['locked'] ? ' (fest im Code)' : '' ?></p><?php endif; ?>
  <?php if ($sim['scopes'] !== null): ?><div class="table-scroll" tabindex="0" role="region" aria-label="Scopes"><table class="checks"><thead><tr><th>Scope</th><th>Ergebnis</th><th>Grund</th></tr></thead><tbody>
  <?php foreach ($sim['scopes'] as $s): ?><tr><td><code><?= V::e($s['scope']) ?></code></td><td><?= $s['ok'] ? 'möglich' : 'ausgeschlossen' ?></td><td><?= V::e($s['reason']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($tab === 'historie'): ?>
<section aria-labelledby="iam-hist">
<h2 id="iam-hist" class="section-title">Versionshistorie</h2>
<?php if (!$history): ?><p class="meta">Noch keine eigene Konfiguration: Es gelten die Standardwerte.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Revisionen"><table class="checks"><thead><tr><th>Revision</th><th>Zeitpunkt</th><th>Von</th><th>Begründung</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($history as $h): ?><tr><td><?= (int) $h['id'] ?></td><td><?= V::e(V::dateTime($h['created_at'])) ?></td><td><code><?= V::e($h['created_by']) ?></code></td><td><?= V::e($h['note']) ?></td><td><?= (int) $h['active'] === 1 ? 'aktiv' : '' ?></td>
  <td><?php if ($manage && (int) $h['active'] !== 1): ?><form method="post" action="/admin/identity-access/rollback"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="revision" value="<?= (int) $h['id'] ?>"><button class="btn" type="submit">Wiederherstellen</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>
<p><a href="/admin">← Administration</a></p>
