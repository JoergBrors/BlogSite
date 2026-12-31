<?php
use BlogSite\Mcp\Profiles;
use BlogSite\View as V;

$scopes = \BlogSite\Mcp\Tokens::SCOPES;
$profiles ??= [];
$personalScopes ??= ['articles:read'];
$effective ??= [];
$canEngineering ??= false;
$setupDue ??= false;
/** Werkzeuge nach Themen (ADR-UX-007: Hilfe einklappbar; ADR-UX-006: Eingaben im Dialog). */
$themeOf = Profiles::THEME_OF;
$themes = Profiles::THEMES;
$dlgHead = static function (string $id, string $title): string {
    return '<div class="overlay-head"><h2 id="' . $id . '-t">' . V::e($title) . '</h2><a class="icon-btn" href="#" data-dialog-close aria-label="Dialog schließen: ' . V::e($title) . '">' . V::icon('close') . '</a></div>';
};
?>
<h1>MCP-Plattform</h1>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newToken)): ?><p class="notice" role="status"><strong>Dein neues Token (nur jetzt sichtbar):</strong><br><code><?= V::e($newToken) ?></code></p><?php endif; ?>

<?php if ($manage && !empty($setupDue)): ?><p class="notice" role="status"><strong>Neue MCP-Funktionen:</strong> Berechtigungsprofile, Engineering-Freigabe je Client und eine Verbindungsdiagnose sind verfügbar. Bestehende Clients, Tokens und Freigaben bleiben unverändert; es werden keine Rechte automatisch erweitert. <a href="/admin/mcp-plattform/einrichtung">Einrichtung ansehen</a></p><?php endif; ?>
<p class="action-bar"><?php if ($manage): ?><a class="btn" href="/admin/mcp-plattform/einrichtung">Einrichtungsassistent …</a> <?php endif; ?><span class="meta">Verbindung prüfen: das MCP-Werkzeug <code>mcp_diagnose</code> zeigt dem eigenen Client seine effektiven Rechte, fehlende Berechtigungen und freigegebene Werkzeuge.</span></p>
<section aria-labelledby="verbindung">
<h2 id="verbindung">1. Verbindung für KI-Clients</h2>
<p class="lead">Endpunkt: <code><?= V::e($base) ?>/mcp</code> (Streamable HTTP). KI-Clients lesen veröffentlichte Artikel, beauftragen Entwürfe, Überarbeitungen und Reviews. <strong>Eingaben sind öffentlich freigegeben</strong>; BlogSite veröffentlicht nie automatisch, Ergebnisse prüft ein Mensch.</p>
<details class="help"><summary>Hilfe: Client verbinden</summary><div class="help-body"><p class="meta">Claude, ChatGPT und ähnliche Clients melden sich per OAuth an (PKCE S256); die Zustimmung erteilt eine angemeldete Person. Einfache Clients nutzen ein persönliches Token als <code>Authorization: Bearer …</code>. Welche Werkzeuge ein Client sieht, hängt vom Recht des Tokens (Scope), deiner Rolle und der Freigabe unter 3 ab. Schreibrechte (<code>drafts:write</code>) setzen die Rolle BlogSite.Author oder BlogSite.Editor voraus.</p></div></details>
</section>

<section aria-labelledby="zugang">
<h2 id="zugang">2. Zugang: Clients und Tokens</h2>
<p class="action-bar"><a class="btn btn-primary" href="#dlg-token" data-dialog-open="dlg-token">Persönliches Token erzeugen …</a><?php if ($manage): ?> <a class="btn" href="#dlg-client" data-dialog-open="dlg-client">OAuth-Client anlegen …</a><?php endif; ?></p>
<?php if ($manage): ?>
<h3>OAuth-Clients</h3>
<details class="help"><summary>Hilfe: OAuth-Clients</summary><div class="help-body"><p class="meta">Öffentliche Registrierung ist begrenzt (Tageslimit, nur bekannte Redirect-Hosts). Ein gesperrter Client kann keine neuen Anmeldungen starten; seine Zugriffe sind sofort widerrufen. <strong>Engineering</strong> (<code>engineering:propose</code>) erhält ein Client nur nach ausdrücklicher Freigabe hier und nur für Personen mit der Rolle Administrator oder Workload Administrator; Zugriffe dauern dann höchstens 15 Minuten und erneuern sich selbst, solange die Freigabe besteht. <code>catalog:admin</code> gibt es nie über OAuth. Wird die Freigabe entzogen, sind die betroffenen Zugriffe sofort wirkungslos. Eine neue Freigabe wirkt erst, wenn der Client die Verbindung neu autorisiert.</p></div></details>
<?php if ($clients): ?><div class="table-scroll"><table class="checks"><caption class="sr-only">OAuth-Clients mit Rechten und Status</caption><thead><tr><th scope="col">Client</th><th scope="col">Verbindung</th><th scope="col">Rechte</th><th scope="col">Werkzeuge</th><th scope="col">Nutzung</th><th scope="col">Engineering</th><th scope="col">Aktionen</th></tr></thead><tbody>
<?php foreach ($clients as $c): ?><tr><td><strong><?= V::e($c['name']) ?></strong><br><code><?= V::e($c['client_id']) ?></code><br><span class="meta"><?= V::e($c['source']) ?> · <?= V::e(implode(', ', (array) json_decode((string) $c['redirect_uris'], true))) ?></span></td>
  <td><?= !(int) $c['enabled'] ? 'gesperrt' : ($c['connected'] ? 'verbunden' : 'nicht verbunden') ?><?= $c['reauth'] ? '<br><strong>Neuautorisierung nötig</strong>' : '' ?></td>
  <td>gewährt: <?= V::e($c['grantedScopes'] ? implode(' ', $c['grantedScopes']) : '–') ?><?= $c['missingScopes'] ? '<br><span class="meta">fehlt: ' . V::e(implode(' ', $c['missingScopes'])) . '</span>' : '' ?></td>
  <td><?= (int) $c['toolsEffective'] ?> wirksam<br><span class="meta"><?= (int) $c['toolsGranted'] ?> freigegeben von <?= (int) $c['toolsPossible'] ?> möglichen</span></td>
  <td><?= V::e((string) ($c['lastUsed'] ?? '–')) ?><br><span class="meta">Zugriff gültig bis <?= V::e((string) ($c['expires'] ?? '–')) ?></span></td>
  <td><?= (int) $c['engineering_approved'] ? 'freigegeben' : 'nicht freigegeben' ?><?php if ($canEngineering): ?><form method="post" action="/admin/mcp-plattform/client-engineering" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="client" value="<?= V::e($c['client_id']) ?>"><input type="hidden" name="on" value="<?= (int) $c['engineering_approved'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $c['engineering_approved'] ? 'Entziehen' : 'Freigeben' ?></button></form><?php endif; ?></td>
  <td><form method="post" action="/admin/mcp-plattform/client-aus" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="client" value="<?= V::e($c['client_id']) ?>"><input type="hidden" name="on" value="<?= (int) $c['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $c['enabled'] ? 'Sperren und widerrufen' : 'Aktivieren' ?></button></form>
  <?php if ($c['connected']): ?><form method="post" action="/admin/mcp-plattform/client-neu" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="client" value="<?= V::e($c['client_id']) ?>"><button class="btn" type="submit">Neu autorisieren lassen</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php endif; ?>
<h3>Tokens und Anmeldungen</h3>
<details class="help"><summary>Hilfe: Tokens</summary><div class="help-body"><p class="meta">BlogSite speichert nur einen Hash. Rollenänderungen wirken erst bei neuen Tokens – daher die kurze Laufzeit. Widerruf gilt sofort.</p></div></details>
<?php if (!$tokens): ?><p class="meta">Keine Tokens.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Art</th><th>Bezeichnung / Client</th><?php if ($manage): ?><th>Besitzer</th><?php endif; ?><th>Rechte (erteilt / wirksam)</th><th>Ablauf</th><th>Zuletzt</th><th></th></tr></thead><tbody>
<?php foreach ($tokens as $t): ?><tr><td><?= V::e($t['kind']) ?></td><td><?= V::e((string) ($t['label'] ?? $t['client_id'])) ?></td><?php if ($manage): ?><td><code><?= V::e(substr((string) $t['owner_oid'], 0, 8)) ?></code></td><?php endif; ?>
  <td><?= V::e($t['scopes']) ?><?php if (isset($effective[(int) $t['id']]) && array_diff(explode(' ', (string) $t['scopes']), $effective[(int) $t['id']])): ?><br><span class="meta">wirksam: <?= V::e($effective[(int) $t['id']] ? implode(' ', $effective[(int) $t['id']]) : 'nichts (App-Rolle fehlt)') ?></span><?php endif; ?></td><td><?= V::e($t['expires_at']) ?></td><td><?= V::e((string) $t['last_used_at']) ?: '–' ?></td>
  <td><?php if ($t['revoked_at'] === null): ?><form method="post" action="/admin/mcp-plattform/token-widerruf" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><button class="btn" type="submit">Widerrufen</button></form><?php else: ?>widerrufen<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>

<?php if ($manage): ?>
<section aria-labelledby="werkzeuge">
<h2 id="werkzeuge">3. Werkzeuge nach Themen</h2>
<details class="help"><summary>Hilfe: Freigabe</summary><div class="help-body"><p class="meta">Lesewerkzeuge sind standardmäßig an. Schreibende Werkzeuge schaltest du bewusst frei. Veröffentlichen, Löschen, Rollen und Zugangsdaten gibt es über MCP nie.</p></div></details>
<?php foreach ($themes as $th => $thDesc): ?>
<h3><?= V::e($th) ?></h3><p class="meta"><?= V::e($thDesc) ?></p>
<?php $grpPriv = array_filter(\BlogSite\Mcp\Profiles::toolsInGroup($th), static fn($n) => in_array(\BlogSite\Mcp\McpServer::catalog()[$n][2], \BlogSite\Mcp\Profiles::PRIVILEGED, true)); ?>
<form method="post" action="/admin/mcp-plattform/werkzeuggruppe" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="group" value="<?= V::e($th) ?>">
  <?php if ($grpPriv): ?><label class="mc-check"><input type="checkbox" name="confirm" value="1"> Erhöhte Rechte bestätigen (zum Einschalten)</label> <?php endif; ?>
  <button class="btn" type="submit" name="on" value="1">Gruppe einschalten</button> <button class="btn" type="submit" name="on" value="0">Gruppe ausschalten</button></form>
<div class="table-scroll"><table class="checks"><caption class="sr-only">Werkzeuge: <?= V::e($th) ?></caption><thead><tr><th scope="col">Werkzeug</th><th scope="col">Scope</th><th scope="col">Status</th></tr></thead><tbody>
<?php foreach ($tools as $t): if (($themeOf[$t['name']] ?? 'Sonstige') !== $th) { continue; } ?><tr><td><code><?= V::e($t['name']) ?></code><br><span class="meta"><?= V::e($t['desc']) ?></span></td><td><?= V::e($t['scope']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/werkzeug" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="tool" value="<?= V::e($t['name']) ?>"><input type="hidden" name="on" value="<?= $t['on'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $t['on'] ? 'Aktiv – abschalten' : 'Aus – einschalten' ?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endforeach; ?>
</section>

<section aria-labelledby="auftraege">
<h2 id="auftraege">4. Aufträge und Verarbeitungsgruppe</h2>
<?php $mcpGroup = array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0] ?? null; ?>
<?php if (!$mcpGroup): ?><p class="notice" role="status">Aufträge sind ausgeschaltet: Die schreibenden Werkzeuge liefern „nicht eingerichtet“. Zum Einschalten eine Gruppe und eine Komponente festlegen.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) !== '' && !in_array($mcpGroup['mcp_component'], array_column($components ?? [], 'workload_key'), true) && isset($components)): ?><p class="notice" role="alert"><strong>Die Komponente „<?= V::e($mcpGroup['mcp_component']) ?>“ gibt es nicht mehr.</strong> Die Runtime bricht deshalb jeden Auftrag mit „unknown_component“ ab. Wähle über „Verarbeitungsgruppe festlegen …“ eine vorhandene Komponente.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) === ''): ?><p class="notice" role="alert"><strong>Keine Komponente eingetragen.</strong> Die Gruppe „<?= V::e($mcpGroup['name']) ?>“ nimmt Aufträge an, aber die Runtime bricht jeden mit „unknown_component“ ab. Trage über „Verarbeitungsgruppe festlegen“ die Kennung der Komponente ein.</p>
<?php endif; ?>
<p class="action-bar"><a class="btn" href="#dlg-gruppe" data-dialog-open="dlg-gruppe">Verarbeitungsgruppe festlegen …</a></p>
<p class="meta">Zustände: <?= V::e(implode(', ', array_map(static fn($k, $v) => "$k $v", array_keys($counts), $counts)) ?: 'noch keine Aufträge') ?></p>
<?php if ($jobs): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Auftrag</th><th>Zustand</th><th>Versuche</th><th>Angelegt</th><th></th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr><td><code><?= V::e(substr($j['id'], 0, 10)) ?></code> <?= V::e($j['operation']) ?><br><span class="meta"><?= V::e($j['grp']) ?></span></td><td><?= V::e($j['state']) ?><?= $j['code'] ? ' (' . V::e($j['code']) . ')' : '' ?></td><td><?= (int) $j['send_attempts'] ?></td><td><?= V::e($j['created_at']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/job" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="job" value="<?= V::e($j['id']) ?>">
    <?php if (in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="resend" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (in_array($j['state'], ['failed', 'poison'], true) && !in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="retry" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (!in_array($j['state'], ['done', 'failed', 'poison'], true)): ?><button class="btn" name="act" value="cancel" type="submit">Abbrechen</button><?php endif; ?></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>

<dialog id="dlg-token" class="overlay overlay-dialog" aria-labelledby="dlg-token-t">
  <form method="post" action="/admin/mcp-plattform/token" autocomplete="off">
    <?= $dlgHead('dlg-token', 'Persönliches Token erzeugen') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-token-label">Bezeichnung (Pflicht)</label><input class="field" id="dlg-token-label" name="label" maxlength="60" required></div>
      <div class="fld"><label for="dlg-token-days">Gültig in Tagen (1 bis 30, mit Administrator-Scope höchstens 7)</label><input class="field mc-short" id="dlg-token-days" name="days" type="number" min="1" max="30" value="7"></div>
      <div class="fld"><label for="dlg-token-profile">Berechtigungsprofil (optional, ersetzt die Einzelrechte)</label><select class="field" id="dlg-token-profile" name="profile"><option value="">– Einzelrechte wählen –</option>
        <?php foreach ($profiles as $pid => $pr): if ($pr['scopes'] === [] || !in_array('personal', $pr['auth'], true) || array_diff($pr['scopes'], $personalScopes)) { continue; } ?><option value="<?= V::e($pid) ?>"><?= V::e($pr['label']) ?> (<?= V::e(implode(', ', $pr['scopes'])) ?>)</option><?php endforeach; ?></select>
        <small class="hint">Angezeigt werden nur Profile, für die deine App-Rolle ausreicht. Erhöhte Rechte (<code>engineering:propose</code>, <code>catalog:admin</code>) gelten höchstens 7 Tage.</small></div>
      <fieldset><legend>Einzelrechte (rollenabhängig)</legend>
        <?php foreach ($personalScopes as $sc): ?><label class="mc-check"><input type="checkbox" name="scope[]" value="<?= V::e($sc) ?>"<?= $sc === 'articles:read' ? ' checked' : '' ?>> <strong><?= V::e($sc) ?></strong> – <?= V::e($scopes[$sc]) ?></label><?php endforeach; ?>
        <?php foreach (array_diff(array_keys($scopes), $personalScopes) as $sc): ?><p class="meta"><code><?= V::e($sc) ?></code> nicht verfügbar: dafür fehlt deiner Anmeldung die App-Rolle (<?= V::e(implode(' oder ', \BlogSite\Auth\Authorization::rolesFor(\BlogSite\Mcp\Profiles::permissionFor($sc)))) ?>).</p><?php endforeach; ?></fieldset>
      <p class="hint">Das Token wird nach dem Erzeugen nur einmal angezeigt.</p>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Token erzeugen</button></div>
  </form>
</dialog>
<?php if ($manage): ?>
<dialog id="dlg-client" class="overlay overlay-dialog" aria-labelledby="dlg-client-t">
  <form method="post" action="/admin/mcp-plattform/client" autocomplete="off">
    <?= $dlgHead('dlg-client', 'OAuth-Client anlegen') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-client-name">Name (Pflicht)</label><input class="field" id="dlg-client-name" name="name" maxlength="80" required></div>
      <div class="fld"><label for="dlg-client-uris">Redirect-URIs (Pflicht, https, eine je Zeile)</label><textarea class="field" id="dlg-client-uris" name="uris" rows="3" required></textarea></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Client anlegen</button></div>
  </form>
</dialog>
<dialog id="dlg-gruppe" class="overlay overlay-dialog" aria-labelledby="dlg-gruppe-t">
  <form method="post" action="/admin/mcp-plattform/gruppe" autocomplete="off">
    <?= $dlgHead('dlg-gruppe', 'Verarbeitungsgruppe für MCP-Aufträge') ?>
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <div class="dlg-body">
      <div class="fld"><label for="dlg-gruppe-g">Verarbeitungsgruppe</label><select class="field" id="dlg-gruppe-g" name="group"><option value="">– keine (Aufträge aus) –</option><?php foreach ($groups as $g): ?><option value="<?= (int) $g['id'] ?>"<?= (int) $g['mcp_enabled'] ? ' selected' : '' ?>><?= V::e($g['name']) ?><?= $g['queue_name'] ? '' : ' (ohne Queue)' ?></option><?php endforeach; ?></select></div>
      <div class="fld"><label class="mc-check"><input type="checkbox" name="encrypt" value="1"<?= (int) ((array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0]['mcp_plain'] ?? 1)) === 1 ? '' : ' checked' ?>> Ergebnisse mit age verschlüsseln</label>
        <small class="hint">Aus (derzeit Standard): Ergebnisse öffentlicher MCP-Aufträge liegen als Klartext in BlogSite und sind dort direkt lesbar. Ein: wie bisher nur als Chiffrat, lokal zu entschlüsseln. Gilt nie für private Inhalte (ADR-CONNECT-013).</small></div>
      <div class="fld"><label for="dlg-gruppe-c">Komponente (Pflicht, sobald eine Gruppe gewählt ist)</label><?php $curC = (string) (array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0]['mcp_component'] ?? ''); $keys = array_column($components ?? [], 'workload_key'); ?><select class="field" id="dlg-gruppe-c" name="component" aria-describedby="dlg-gruppe-c-h"><option value="">– keine –</option><?php foreach ($components ?? [] as $cc): ?><option value="<?= V::e($cc['workload_key']) ?>"<?= $cc['workload_key'] === $curC ? ' selected' : '' ?>><?= V::e($cc['name']) ?> (<?= V::e($cc['workload_key']) ?>)</option><?php endforeach; ?><?php if ($curC !== '' && !in_array($curC, $keys, true)): ?><option value="<?= V::e($curC) ?>" selected><?= V::e($curC) ?> (existiert nicht mehr)</option><?php endif; ?></select>
        <small id="dlg-gruppe-c-h" class="hint">Eine Komponente, die der Runtime in der Gruppe zugewiesen ist (Neue: unter „Komponenten“ → Assistent). Ohne Komponente werden Aufträge nicht ausgeführt; BlogSite speichert die Gruppe dann nicht.</small></div>
    </div>
    <div class="dlg-foot"><a class="btn" href="#" data-dialog-close>Abbrechen</a><button class="btn btn-primary" type="submit">Speichern</button></div>
  </form>
</dialog>
<?php endif; ?>
