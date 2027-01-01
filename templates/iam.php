<?php
use BlogSite\Auth\{Authorization, IamConfig};
use BlogSite\View as V;

$short = static fn(string $r): string => preg_replace('/^BlogSite\./', '', $r);
$u = static fn(string $t): string => '/admin/identity-access?tab=' . $t;
$roles = IamConfig::grantable();
$perms = Authorization::permissions();
$labels = ['personal.area' => 'Persönlicher Bereich', 'draft.create' => 'Entwürfe anlegen', 'content.edit' => 'Inhalte bearbeiten', 'review.perform' => 'Prüfen', 'editorial.all' => 'Redaktionelle Aufsicht', 'publish' => 'Veröffentlichen', 'admin' => 'Administration', 'audit.read' => 'Audit lesen', 'agent.submit' => 'Agent-Einreichung', 'agent.results.read' => 'Agent-Ergebnisse lesen', 'freigabe.view' => 'Freigaben ansehen', 'control.view' => 'Control Plane ansehen', 'runtime.manage' => 'Runtimes verwalten', 'workload.manage' => 'Workloads, Catalogs und Anreicherung verwalten', 'workload.operate' => 'Workloads betreiben', 'mcp.manage' => 'MCP-Clients und Werkzeuge verwalten', 'security.manage' => 'Sicherheitseinstellungen', 'agentusers.manage' => 'Agent-Benutzer verwalten', 'iam.manage' => 'Identity und Access ändern'];
$cfgRoles = static fn(string $p): array => IamConfig::effectiveRoles($p, $cfg);
$me = $identity->oid; // Namen werden nicht gespeichert; nur die eigene Person zeigt den Namen aus der Sitzung
$who = static fn(string $oid): string => $oid === $me && $identity->name !== '' ? $identity->name . ' (du)' : '';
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
<p class="meta">Die Standardrollen (BlogSite.*) werden unverändert übernommen. Hier erscheinen zusätzliche App-Rollenwerte aus Entra, die bei einer Anmeldung aufgetreten sind und keiner internen Rolle zugeordnet waren. Du wählst nur aus, freie Eingabe gibt es nicht. Die Zuordnung gilt bei der nächsten Anmeldung der Person.</p>
<?php $mrows = []; foreach ($seen as $sx) { $mrows[$sx['claim']] = $sx; } foreach ($cfg['map'] as $k => $v) { $mrows[$k] = $mrows[$k] ?? ['claim' => $k, 'last_seen' => '', 'logins' => 0]; } ?>
<?php if (!$mrows): ?><p class="notice" role="status">Bisher ist kein zusätzlicher Entra-Rollenwert aufgetreten. Sobald sich eine Person mit einer App-Rolle anmeldet, die nicht zu den Standardrollen gehört, erscheint sie hier zur Auswahl.</p><?php else: ?>
<form method="post" action="/admin/identity-access/mapping" class="iam-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="table-scroll" tabindex="0" role="region" aria-label="Rollen-Mapping"><table class="checks"><thead><tr><th>Entra-Rollenwert</th><th>Zuletzt gesehen</th><th>Anmeldungen</th><th>Interne Rolle</th></tr></thead><tbody>
  <?php foreach ($mrows as $k => $m): $cur = $cfg['map'][$k] ?? ''; ?>
    <tr><td><code><?= V::e($k) ?></code><input type="hidden" name="claim[]" value="<?= V::e($k) ?>"></td>
      <td><?= $m['last_seen'] !== '' ? V::e(V::dateTime($m['last_seen'])) : '–' ?></td><td><?= (int) $m['logins'] ?></td>
      <td><label><span class="sr-only">Interne Rolle für <?= V::e($k) ?></span><select class="field" name="role[]"<?= $manage ? '' : ' disabled' ?>><option value="">– nicht zuordnen –</option><?php foreach (array_diff($roles, [Authorization::ADMIN]) as $r): ?><option value="<?= V::e($r) ?>"<?= $cur === $r ? ' selected' : '' ?>><?= V::e($short($r)) ?></option><?php endforeach; ?></select></label></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php if ($manage): ?><label>Begründung (Pflicht, 5 bis 200 Zeichen) <input class="field" name="note" required minlength="5" maxlength="200"></label>
  <p><button class="btn btn-primary" type="submit">Mapping speichern</button></p><?php endif; ?>
</form>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($tab === 'matrix'): ?>
<section aria-labelledby="iam-matrix">
<h2 id="iam-matrix" class="section-title">Berechtigungsmatrix</h2>
<p class="meta">Welche Rolle darf was. Schalter sind änderbar, ein Haken ist fest. Umrandete Zellen weichen vom Standard ab. Der Administrator behält seine Control-Plane-Rechte immer; Zeilen mit „fest“ sind im Code verankert.</p>
<ul class="iam-legend" aria-label="Legende"><li><span class="iam-state is-on" aria-hidden="true">✓</span> erlaubt (fest)</li><li><span class="iam-state is-off" aria-hidden="true">–</span> nicht erlaubt (fest)</li><li><span class="iam-diff-sample" aria-hidden="true"></span> weicht vom Standard ab</li></ul>
<?php
$groups = ['Redaktion und Arbeitsbereich' => ['personal.area', 'draft.create', 'content.edit', 'review.perform', 'editorial.all', 'publish', 'freigabe.view', 'agent.results.read', 'agent.submit'],
    'Control Plane' => ['control.view', 'runtime.manage', 'workload.manage', 'workload.operate', 'mcp.manage', 'agentusers.manage'],
    'Sicherheit und Identität' => ['security.manage', 'audit.read', 'admin', 'iam.manage']];
$listed = array_merge(...array_values($groups));
$rest = array_values(array_diff($perms, $listed));
if ($rest) { $groups['Weitere'] = $rest; }
?>
<form method="post" action="/admin/identity-access/matrix" class="iam-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="table-scroll iam-scroll" tabindex="0" role="region" aria-label="Berechtigungsmatrix"><table class="checks iam-matrix"><thead><tr><th scope="col">Berechtigung</th><?php foreach ($roles as $r): ?><th scope="col"><?= V::e($short($r)) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($groups as $gname => $gperms): ?>
    <tr class="iam-group"><th scope="colgroup" colspan="<?= count($roles) + 1 ?>"><?= V::e($gname) ?></th></tr>
    <?php foreach ($gperms as $p): if (!in_array($p, $perms, true)) { continue; } $edit = in_array($p, IamConfig::EDITABLE, true); $eff = $cfgRoles($p); $base = Authorization::defaultRolesFor($p); ?>
    <tr><th scope="row"><span class="iam-perm"><?= V::e($labels[$p] ?? $p) ?><?= $edit ? '' : ' <span class="mc-status">fest</span>' ?></span><code class="iam-code"><?= V::e($p) ?></code></th>
    <?php foreach ($roles as $r): $on = in_array($r, $eff, true); $floor = $r === Authorization::ADMIN && in_array($r, $base, true); $diff = $on !== in_array($r, $base, true); ?>
      <td<?= $diff ? ' class="iam-diff"' : '' ?>><?php if ($edit && $manage && !$floor): ?><label class="iam-toggle"><input type="checkbox" name="grant[<?= V::e($p) ?>][]" value="<?= V::e($r) ?>"<?= $on ? ' checked' : '' ?>><span class="sr-only"><?= V::e($short($r)) ?>: <?= V::e($labels[$p] ?? $p) ?></span></label><?php else: ?><span class="iam-state <?= $on ? 'is-on' : 'is-off' ?>" role="img" aria-label="<?= $on ? 'erlaubt' : 'nicht erlaubt' ?>"><?= $on ? '✓' : '–' ?></span><?php endif; ?></td>
    <?php endforeach; ?></tr>
    <?php endforeach; ?>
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
<p class="meta">Stand der letzten Anmeldung. Die Berechtigungen werden mit der aktuellen Matrix berechnet. Dieser Server speichert keine Namen; nur deine eigene Zeile zeigt den Namen aus deiner Sitzung.</p>
<?php if (!$users): ?><p class="meta">Keine Benutzer bekannt.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Benutzer"><table class="checks"><thead><tr><th>Kennung</th><th>Rollen</th><th>Effektive Berechtigungen</th></tr></thead><tbody>
<?php foreach ($users as $x): $has = array_values(array_filter($perms, static fn($p) => Authorization::can($x['roles'], $p))); ?>
  <tr><td><?php if ($who($x['oid']) !== ''): ?><strong><?= V::e($who($x['oid'])) ?></strong><br><?php endif; ?><code><?= V::e($x['oid']) ?></code></td><td><?= $x['roles'] ? V::e(implode(', ', array_map($short, $x['roles']))) : '–' ?></td><td><?= V::e(implode(', ', $has) ?: '–') ?></td></tr>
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
<p class="meta">Rein lesend: Es wird nichts geändert und kein Zugang erzeugt. Wähle eine bekannte Person oder direkt Rollen, dazu eine Berechtigung und/oder einen MCP-Client.</p>
<form method="get" action="/admin/identity-access" class="iam-form">
  <input type="hidden" name="tab" value="simulator"><input type="hidden" name="sim" value="1">
  <label>Person (bekannt aus Anmeldungen) <select class="field" name="user"><option value="">– Rollen unten direkt wählen –</option><?php foreach ($users as $x): ?><option value="<?= V::e($x['oid']) ?>"<?= $sim && $sim['user'] === $x['oid'] ? ' selected' : '' ?>><?= V::e(($who($x['oid']) !== '' ? $who($x['oid']) : substr($x['oid'], 0, 8) . '…') . ' · ' . ($x['roles'] ? implode(', ', array_map($short, $x['roles'])) : 'keine Rollen')) ?></option><?php endforeach; ?></select></label>
  <fieldset><legend>oder Rollen direkt wählen</legend><div class="iam-checks"><?php foreach ($roles as $r): ?><label><input type="checkbox" name="roles[]" value="<?= V::e($r) ?>"<?= $sim && in_array($r, $sim['roles'], true) && $sim['user'] === '' ? ' checked' : '' ?>> <?= V::e($short($r)) ?></label><?php endforeach; ?></div></fieldset>
  <label>Berechtigung prüfen <select class="field" name="perm"><option value="">– keine –</option><?php foreach ($perms as $p): ?><option value="<?= V::e($p) ?>"<?= $sim && $sim['perm'] === $p ? ' selected' : '' ?>><?= V::e(($labels[$p] ?? $p) . ' (' . $p . ')') ?></option><?php endforeach; ?></select></label>
  <label>MCP-Client prüfen <select class="field" name="client"><option value="">– keiner –</option><?php foreach ($clients as $c): ?><option value="<?= V::e($c['client_id']) ?>"<?= $sim && $sim['client'] === $c['client_id'] ? ' selected' : '' ?>><?= V::e($c['name']) ?></option><?php endforeach; ?></select></label>
  <p><button class="btn btn-primary" type="submit">Simulieren</button></p>
</form>
<?php if ($sim): ?>
  <p class="meta">Angenommene Rollen: <strong><?= V::e($sim['roles'] ? implode(', ', array_map($short, $sim['roles'])) : 'keine') ?></strong></p>
  <?php if (!$sim['explain'] && $sim['scopes'] === null): ?><p class="notice" role="status">Wähle zusätzlich eine Berechtigung oder einen MCP-Client, die geprüft werden soll.</p><?php endif; ?>
  <?php if ($sim['explain']): ?><p class="<?= $sim['explain']['allowed'] ? 'meta' : 'notice' ?>" role="status"><strong><?= $sim['explain']['allowed'] ? 'Erlaubt' : 'Verweigert' ?>:</strong> <?= V::e($sim['explain']['reason']) ?><?= $sim['explain']['locked'] ? ' (fest im Code)' : '' ?></p><?php endif; ?>
  <?php if ($sim['scopes'] !== null): ?><div class="table-scroll" tabindex="0" role="region" aria-label="Scopes"><table class="checks"><thead><tr><th>Scope</th><th>Ergebnis</th><th>Grund</th></tr></thead><tbody>
  <?php foreach ($sim['scopes'] as $sx): ?><tr><td><code><?= V::e($sx['scope']) ?></code></td><td><span class="mc-status <?= $sx['ok'] ? 'ok' : 'bad' ?>"><?= $sx['ok'] ? 'möglich' : 'ausgeschlossen' ?></span></td><td><?= V::e($sx['reason']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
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
