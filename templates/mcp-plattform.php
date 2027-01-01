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

$tabsAll = ['uebersicht' => 'Übersicht', 'clients' => 'Clients und Verbindungen', 'berechtigungen' => 'Berechtigungen und Werkzeuggruppen', 'diagnose' => 'Verbindungsdiagnose', 'sicherheit' => 'Sicherheit und Richtlinien', 'tokens' => 'Tokens und Zugangshistorie'];
$tabs = $manage ? $tabsAll : array_intersect_key($tabsAll, ['uebersicht' => 1, 'tokens' => 1]);
$tab ??= 'uebersicht';
$u = static fn(string $t, array $x = []): string => '/admin/mcp-plattform?' . http_build_query(['tab' => $t] + $x);
$hid = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '"><input type="hidden" name="tab" value="' . V::e($tab) . '">';
$stateLabels = \BlogSite\Mcp\Diagnostics::LABELS;
$clients ??= [];
$checks ??= [];
$runtime ??= null;
$tf ??= ['kind' => '', 'status' => '', 'q' => '', 'client' => ''];
$tokenTotal ??= 0;
$tokenPage ??= 1;
$tokenPer ??= 25;
// Kennzahlen (nur Zählungen aus bereits geladenen Daten; keine externen Aufrufe)
$toolsOn = array_values(array_filter($tools, static fn($t) => $t['on']));
$engNames = array_values(array_map(static fn($t) => $t['name'], array_filter($tools, static fn($t) => $t['scope'] === 'engineering:propose'))); // die Engineering-Werkzeuge (Scope engineering:propose)
$engOn = count(array_filter($tools, static fn($t) => $t['on'] && in_array($t['name'], $engNames, true)));
$union = [];
foreach ($clients as $c) { if ((int) $c['enabled'] === 1) { $union = array_merge($union, $c['grantedScopes']); } }
$union = array_values(array_unique($union));
$effectiveTool = static fn(array $t): bool => $t['on'] && ($t['scope'] === '*' ? $union !== [] : in_array($t['scope'], $union, true));
$connected = count(array_filter($clients, static fn($c) => $c['connected']));
$reauth = count(array_filter($clients, static fn($c) => $c['reauth']));
?>
<h1>MCP-Plattform</h1>
<p class="meta lead">Verbindungen, Berechtigungen und KI-Integrationen</p>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<?= V::render('_flash', ['message' => $message ?? null, 'ok' => $ok ?? true, 'action' => $action ?? null]) ?>
<?php if (!empty($newToken)): ?><p class="notice" role="status"><strong>Dein neues Token (nur jetzt sichtbar):</strong><br><code><?= V::e($newToken) ?></code></p><?php endif; ?>
<p class="action-bar"><?php if ($manage): ?><a class="btn" href="/admin/mcp-plattform/einrichtung">Einrichtung …</a> <a class="btn" href="/admin/mcp-plattform/client-einrichten">Client verbinden</a> <?php endif; ?><a class="btn btn-primary" href="#dlg-token" data-dialog-open="dlg-token">Persönliches Token erzeugen …</a><?php if ($manage): ?> <a class="btn" href="#dlg-client" data-dialog-open="dlg-client">OAuth-Client anlegen …</a><?php endif; ?></p>
<nav class="mc-tabs" aria-label="Bereiche der MCP-Plattform"><?php foreach ($tabs as $tid => $tl): ?><a href="<?= V::e($u($tid)) ?>"<?= $tab === $tid ? ' aria-current="page"' : '' ?>><?= V::e($tl) ?></a><?php endforeach; ?></nav>

<?php if ($tab === 'uebersicht'): ?>
<section aria-labelledby="ueberblick">
<h2 id="ueberblick" class="sr-only">Übersicht</h2>
<?php if ($manage): ?>
<ul class="mc-kpis">
  <li><a class="mc-kpi" href="<?= V::e($u('clients')) ?>"><strong><?= $connected ?></strong><span>Verbundene Clients</span></a></li>
  <li><a class="mc-kpi<?= $reauth ? ' is-attention' : '' ?>" href="<?= V::e($u('clients')) ?>"><strong><?= $reauth ?></strong><span>Neuautorisierungen nötig</span></a></li>
  <li><a class="mc-kpi" href="<?= V::e($u('berechtigungen')) ?>"><strong><?= count($toolsOn) ?></strong><span>Werkzeuge freigegeben (von <?= count($tools) ?>)</span></a></li>
  <li><a class="mc-kpi<?= $engOn === 0 ? ' is-attention' : '' ?>" href="<?= V::e($u('berechtigungen')) ?>"><strong><?= $engOn ?> / <?= count($engNames) ?></strong><span>Engineering freigegeben</span></a></li>
  <li><a class="mc-kpi<?= $runtime && $runtime['state'] !== 'READY' ? ' is-attention' : '' ?>" href="<?= V::e($u('diagnose')) ?>"><strong><?= V::e($runtime ? ($stateLabels[$runtime['state']] ?? $runtime['state']) : '–') ?></strong><span>Runtime (Engineering)</span></a></li>
</ul>
<?php $todo = []; foreach ($clients as $c) { if ($c['reauth']) { $todo[] = [$c['name'] . ': Neuautorisierung erforderlich', $u('clients')]; } } if ($runtime && $runtime['state'] !== 'READY') { $todo[] = ['Runtime: ' . ($stateLabels[$runtime['state']] ?? $runtime['state']), $u('diagnose')]; } if (!empty($setupDue)) { $todo[] = ['Neue MCP-Funktionen: Profile und Diagnose prüfen', '/admin/mcp-plattform/einrichtung']; } ?>
<h3>Handlungsbedarf</h3>
<?php if (!$todo): ?><p class="meta">Nichts zu tun.</p><?php else: ?><ul class="mc-todo"><?php foreach ($todo as [$t, $h]): ?><li><a href="<?= V::e($h) ?>"><?= V::e($t) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
<?php else: ?><p class="meta"><a href="<?= V::e($u('tokens')) ?>">Meine Zugänge</a> verwalten oder ein persönliches Token erzeugen. Freigegebene Werkzeuge: <?= count($toolsOn) ?> von <?= count($tools) ?>.</p><?php endif; ?>
<h3>Verbindung für KI-Clients</h3>
<p class="lead">Endpunkt: <code><?= V::e($base) ?>/mcp</code> <button class="btn" type="button" data-copy="<?= V::e($base) ?>/mcp" hidden>Kopieren</button></p>
<p class="meta">KI-Clients lesen veröffentlichte Artikel und beauftragen Entwürfe. <strong>Eingaben sind öffentlich freigegeben</strong>; BlogSite veröffentlicht nie automatisch, Ergebnisse prüft ein Mensch.</p>
<details class="help"><summary>Hilfe: Client verbinden</summary><div class="help-body"><p class="meta">Claude, ChatGPT und ähnliche Clients melden sich per OAuth an (PKCE S256); die Zustimmung erteilt eine angemeldete Person. Einfache Clients nutzen ein persönliches Token als <code>Authorization: Bearer …</code>. Welche Werkzeuge ein Client sieht, entscheiden Berechtigungen (Scopes), Freigaben und Rolle der Person. Die Diagnose zeigt es je Client.</p></div></details>
</section>

<?php elseif ($tab === 'clients' && $manage): ?>
<section aria-labelledby="clients">
<h2 id="clients">Clients und Verbindungen</h2>
<?php if (!$clients): ?><p class="mc-empty">Noch kein OAuth-Client. Mit „OAuth-Client anlegen …“ oder über die Einrichtung starten.</p><?php endif; ?>
<div class="mc-clients">
<?php foreach ($clients as $c):
  $wanted = array_values(array_unique(array_merge($c['grantedScopes'], $c['missingScopes'])));
  $status = !(int) $c['enabled'] ? 'gesperrt' : ($c['reauth'] ? 'Neuautorisierung nötig' : ($c['connected'] ? 'verbunden' : 'nicht verbunden'));
  $approved = (int) $c['engineering_approved'] === 1; $cid = (string) $c['client_id']; ?>
<article class="mc-card mc-client" id="c-<?= V::e(substr($cid, 0, 12)) ?>" aria-labelledby="ch-<?= V::e(substr($cid, 0, 12)) ?>">
  <header class="mc-client-head"><h3 id="ch-<?= V::e(substr($cid, 0, 12)) ?>"><?= V::e($c['name']) ?></h3><span class="mc-badge<?= $c['reauth'] || !(int) $c['enabled'] ? ' is-attention' : '' ?>"><?= V::e($status) ?></span></header>
  <dl class="mc-facts">
    <div><dt>Typ</dt><dd>OAuth · <?= V::e($c['source']) ?></dd></div>
    <div><dt>Engineering-Freigabe</dt><dd><?= $approved ? 'Erteilt' : 'Nicht erteilt' ?></dd></div>
    <div><dt>Wirksame Berechtigungen</dt><dd><?= $c['connected'] ? count($c['grantedScopes']) . ' / ' . max(count($wanted), count($c['grantedScopes'])) . ' Scopes' : 'noch keine' ?></dd></div>
    <div><dt>Werkzeuge wirksam</dt><dd><?= (int) $c['toolsEffective'] ?> (<?= (int) $c['toolsGranted'] ?> freigegeben)</dd></div>
    <div><dt>Letzte Nutzung</dt><dd><?= V::e((string) ($c['lastUsed'] ?? '–')) ?></dd></div>
  </dl>
  <?php if ($c['reauth']): ?><p class="mc-next"><strong>Nächster Schritt:</strong> Der Client muss neu autorisieren; die Zustimmungsseite bietet Engineering ausdrücklich an.</p><?php elseif (!$approved && $canEngineering): ?><p class="mc-next"><strong>Nächster Schritt (optional):</strong> Engineering freigeben, wenn dieser Client Catalog-Entwürfe erstellen soll.</p><?php endif; ?>
  <div class="mc-actions">
    <?php if ($canEngineering && !$approved): ?><form method="post" action="/admin/mcp-plattform/client-engineering" class="inline"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cid) ?>"><input type="hidden" name="on" value="1"><button class="btn btn-primary" type="submit">Engineering freigeben</button></form><?php endif; ?>
    <?php if ($canEngineering): $adm = array_filter(explode(',', (string) ($c['admin_scopes'] ?? ''))); ?>
    <form method="post" action="/admin/mcp-plattform/client-admin-scopes" class="stack mc-admin-scopes"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cid) ?>">
      <fieldset><legend>Administrative Scopes freigeben (je Client, nie pauschal)</legend>
        <?php foreach (Profiles::ADMIN_CLIENT_SCOPES as $as): ?><label class="mc-check"><input type="checkbox" name="admin_scope[]" value="<?= V::e($as) ?>"<?= in_array($as, $adm, true) ? ' checked' : '' ?>> <?= V::e($as) ?> – <?= V::e(Profiles::SCOPE_PLAIN[$as][0]) ?></label><?php endforeach; ?>
      </fieldset>
      <button class="btn" type="submit">Freigaben speichern</button>
    </form>
    <?php endif; ?>
    <?php if ($c['connected']): ?><form method="post" action="/admin/mcp-plattform/client-neu" class="inline"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cid) ?>"><button class="btn" type="submit">Neu autorisieren lassen</button></form><?php endif; ?>
    <a class="btn" href="<?= V::e($u('diagnose')) ?>#d-<?= V::e(substr($cid, 0, 12)) ?>">Verbindung prüfen</a>
    <a class="btn" href="<?= V::e($u('tokens', ['client' => $cid])) ?>">Zugänge verwalten</a>
  </div>
  <details class="mc-menu"><summary>Weitere Aktionen (Sicherheit)</summary>
    <?php if ($canEngineering && $approved): ?><form method="post" action="/admin/mcp-plattform/client-engineering" class="mc-confirm"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cid) ?>"><input type="hidden" name="on" value="0"><label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Ja, Engineering entziehen (Zugänge mit diesem Scope werden sofort widerrufen)</label><button class="btn" type="submit">Engineering entziehen</button></form><?php endif; ?>
    <form method="post" action="/admin/mcp-plattform/client-aus" class="mc-confirm"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cid) ?>"><input type="hidden" name="on" value="<?= (int) $c['enabled'] ? '0' : '1' ?>"><label class="mc-check"><input type="checkbox" name="confirm" value="1" required> <?= (int) $c['enabled'] ? 'Ja, Client sperren (Zugriffe sofort widerrufen)' : 'Ja, Client wieder entsperren' ?></label><button class="btn" type="submit"><?= (int) $c['enabled'] ? 'Client sperren' : 'Entsperren' ?></button></form>
  </details>
  <details class="mc-tech"><summary>Technische Details</summary>
    <dl class="mc-facts">
      <div><dt>Client-ID</dt><dd><code><?= V::e($cid) ?></code> <button class="btn" type="button" data-copy="<?= V::e($cid) ?>" hidden>Kopieren</button></dd></div>
      <div><dt>Redirect-URIs</dt><dd><?php foreach ((array) json_decode((string) $c['redirect_uris'], true) as $ru): ?><code><?= V::e((string) $ru) ?></code> <button class="btn" type="button" data-copy="<?= V::e((string) $ru) ?>" hidden>Kopieren</button><br><?php endforeach; ?></dd></div>
      <div><dt>Gewährte Scopes</dt><dd><?= V::e($c['grantedScopes'] ? implode(' ', $c['grantedScopes']) : '–') ?></dd></div>
      <div><dt>Es fehlen</dt><dd><?= V::e($c['missingScopes'] ? implode(' ', $c['missingScopes']) : '–') ?></dd></div>
      <div><dt>Zugriff gültig bis</dt><dd><?= V::e((string) ($c['expires'] ?? '–')) ?></dd></div>
    </dl>
  </details>
</article>
<?php endforeach; ?>
</div>
</section>

<?php elseif ($tab === 'berechtigungen' && $manage): ?>
<section aria-labelledby="werkzeuge">
<h2 id="werkzeuge">Berechtigungen und Werkzeuggruppen</h2>
<p class="meta">Freigegeben gilt global. Wirksam ist ein Werkzeug nur, wenn zusätzlich mindestens ein aktiver Client den nötigen Scope hat (Details je Client unter „Clients und Verbindungen“). Lesewerkzeuge sind standardmäßig an; Veröffentlichen, Löschen, Rollen und Zugangsdaten gibt es über MCP nie.</p>
<p class="fld"><label for="tool-filter">Werkzeuge suchen</label> <input class="field mc-short" id="tool-filter" type="search" data-tool-filter autocomplete="off" placeholder="Name, Scope oder Thema"></p>
<?php foreach ($themes as $th => $thDesc):
  $inGroup = array_values(array_filter($tools, static fn($t) => ($themeOf[$t['name']] ?? 'Sonstige') === $th));
  if (!$inGroup) { continue; }
  $nOn = count(array_filter($inGroup, static fn($t) => $t['on'])); $nEff = count(array_filter($inGroup, $effectiveTool));
  $grpPriv = array_filter(Profiles::toolsInGroup($th), static fn($n) => in_array(\BlogSite\Mcp\McpServer::catalog()[$n][2], Profiles::PRIVILEGED, true)); ?>
<details class="mc-group" data-tool-group>
  <summary><strong><?= V::e($th) ?></strong> <span class="mc-badge"><?= $nOn ?> von <?= count($inGroup) ?> freigegeben</span> <span class="mc-badge"><?= $nEff ?> wirksam</span></summary>
  <p class="meta"><?= V::e($thDesc) ?></p>
  <form method="post" action="/admin/mcp-plattform/werkzeuggruppe" class="inline"><?= $hid ?><input type="hidden" name="group" value="<?= V::e($th) ?>">
    <?php if ($grpPriv): ?><label class="mc-check"><input type="checkbox" name="confirm" value="1"> Erhöhte Rechte bestätigen (zum Einschalten)</label> <?php endif; ?>
    <button class="btn" type="submit" name="on" value="1">Gruppe einschalten</button> <button class="btn" type="submit" name="on" value="0">Gruppe ausschalten</button></form>
  <div class="table-scroll"><table class="checks"><caption class="sr-only">Werkzeuge: <?= V::e($th) ?></caption><thead><tr><th scope="col">Werkzeug</th><th scope="col">Scope</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($inGroup as $t): ?><tr data-tool-row data-search="<?= V::e(strtolower($t['name'] . ' ' . $t['scope'] . ' ' . $th)) ?>"><td><code><?= V::e($t['name']) ?></code><br><span class="meta"><?= V::e($t['desc']) ?></span></td><td><?= V::e($t['scope']) ?></td>
    <td><form method="post" action="/admin/mcp-plattform/werkzeug" class="inline"><?= $hid ?><input type="hidden" name="tool" value="<?= V::e($t['name']) ?>"><input type="hidden" name="on" value="<?= $t['on'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $t['on'] ? 'Aktiv – abschalten' : 'Aus – einschalten' ?></button></form></td></tr><?php endforeach; ?>
  </tbody></table></div>
</details>
<?php endforeach; ?>
</section>

<?php elseif ($tab === 'diagnose' && $manage): ?>
<section aria-labelledby="diagnose">
<h2 id="diagnose">Verbindungsdiagnose</h2>
<p class="meta">Soll-Ist je Client: Profil → erlaubte → gewährte Scopes → wirksame Werkzeuge. Ein Zustand „Bereit“ erscheint nur mit Nachweis. Technische Codes stehen in Klammern.</p>
<?php foreach ($clients as $c): $approved = (int) $c['engineering_approved'] === 1; $cid = (string) $c['client_id'];
  $state = !(int) $c['enabled'] ? ['BLOCKED', 'Client gesperrt.'] : (!$c['connected'] ? ['UNKNOWN', 'Noch keine Verbindung hergestellt.'] : ($c['reauth'] ? ['REAUTH_REQUIRED', 'Engineering ist freigegeben, aber der Zugang enthält den Scope nicht.'] : ($c['toolsEffective'] === 0 ? ['TOOL_DISABLED', 'Keine Werkzeuge wirksam.'] : ['READY', 'Gewährte Scopes und freigegebene Werkzeuge nachgewiesen.']))); ?>
<article class="mc-card" id="d-<?= V::e(substr($cid, 0, 12)) ?>">
  <h3><?= V::e($c['name']) ?> <span class="mc-badge<?= $state[0] === 'READY' ? '' : ' is-attention' ?>"><?= V::e($stateLabels[$state[0]] ?? $state[0]) ?></span></h3>
  <p class="meta"><?= V::e($state[1]) ?> (<?= V::e($state[0]) ?>)</p>
  <table class="checks"><thead><tr><th scope="col">Stufe</th><th scope="col">Stand</th></tr></thead><tbody>
    <tr><th scope="row">Administrativ erlaubt</th><td><?= V::e(implode(' ', array_merge(\BlogSite\Mcp\Tokens::oauthScopes(), $approved ? Profiles::CLIENT_APPROVED : []))) ?><?= $approved ? '' : ' <span class="meta">(Engineering nicht freigegeben)</span>' ?></td></tr>
    <tr><th scope="row">Gewährt (Zugänge)</th><td><?= V::e($c['grantedScopes'] ? implode(' ', $c['grantedScopes']) : 'keine') ?></td></tr>
    <tr><th scope="row">Es fehlen</th><td><?= V::e($c['missingScopes'] ? implode(' ', $c['missingScopes']) : '–') ?></td></tr>
    <tr><th scope="row">Werkzeuge</th><td><?= (int) $c['toolsEffective'] ?> wirksam, <?= (int) $c['toolsGranted'] ?> freigegeben von <?= (int) $c['toolsPossible'] ?> möglichen</td></tr>
  </tbody></table>
</article>
<?php endforeach; ?>
<h3>System und Engineering-Voraussetzungen</h3>
<div class="table-scroll"><table class="checks"><thead><tr><th scope="col">Prüfung</th><th scope="col">Ergebnis</th><th scope="col">Hinweis</th></tr></thead><tbody>
<?php foreach ($checks as $ck): ?><tr><td><?= V::e($ck['label']) ?><?= $ck['optional'] ? ' <span class="meta">(optional)</span>' : '' ?></td><td><?= V::e($stateLabels[$ck['state']] ?? $ck['state']) ?> <span class="meta">(<?= V::e($ck['state']) ?>)</span></td><td><?= V::e($ck['detail']) ?><?= $ck['action'] !== '' ? '<br><span class="meta">' . V::e($ck['action']) . '</span>' : '' ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="meta">Das MCP-Werkzeug <code>mcp_diagnose</code> zeigt dem eigenen Client dieselben Angaben zu seinem Zugang.</p>
</section>

<?php elseif ($tab === 'sicherheit' && $manage): ?>
<section aria-labelledby="sicherheit">
<h2 id="sicherheit">Sicherheit und Richtlinien</h2>
<ul class="mc-policy">
  <li>Engineering (<code>engineering:propose</code>) nur mit administrativer Clientfreigabe, App-Rolle und ausdrücklicher Zustimmung; Zugriffsdauer 15 Minuten.</li>
  <li><code>catalog:admin</code> gibt es nur für persönliche Tokens, nie über OAuth.</li>
  <li>Bestehende Tokens werden nie erweitert; Änderungen gelten erst nach neuer Autorisierung.</li>
  <li>MCP veröffentlicht nie und aktiviert keine Catalogs; Freigaben erfolgen durch Menschen im Cockpit.</li>
</ul>
<h3>Aufträge und Verarbeitungsgruppe</h3>
<?php $mcpGroup = array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0] ?? null; ?>
<?php if (!$mcpGroup): ?><p class="notice" role="status">Aufträge sind ausgeschaltet: Die schreibenden Werkzeuge liefern „nicht eingerichtet“. Zum Einschalten eine Gruppe und eine Komponente festlegen.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) !== '' && !in_array($mcpGroup['mcp_component'], array_column($components ?? [], 'workload_key'), true) && isset($components)): ?><p class="notice" role="alert"><strong>Die Komponente „<?= V::e($mcpGroup['mcp_component']) ?>“ gibt es nicht mehr.</strong> Die Runtime bricht Aufträge ab. Wähle unter „Verarbeitungsgruppe festlegen“ eine vorhandene Komponente.</p>
<?php elseif (trim((string) ($mcpGroup['mcp_component'] ?? '')) === ''): ?><p class="notice" role="alert"><strong>Keine Komponente eingetragen.</strong> Die Gruppe „<?= V::e($mcpGroup['name']) ?>“ nimmt Aufträge an, aber die Runtime bricht jeden mit „unknown_component“ ab. Trage über „Verarbeitungsgruppe festlegen“ eine Komponente ein.</p>
<?php endif; ?>
<p class="action-bar"><a class="btn" href="#dlg-gruppe" data-dialog-open="dlg-gruppe">Verarbeitungsgruppe festlegen …</a></p>
<p class="meta">Zustände: <?= V::e(implode(', ', array_map(static fn($k, $v) => "$k $v", array_keys($counts), $counts)) ?: 'noch keine Aufträge') ?></p>
<?php if ($jobs): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Auftrag</th><th>Zustand</th><th>Versuche</th><th>Angelegt</th><th></th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr><td><code><?= V::e(substr($j['id'], 0, 10)) ?></code> <?= V::e($j['operation']) ?><br><span class="meta"><?= V::e($j['grp']) ?></span></td><td><?= V::e($j['state']) ?><?= $j['code'] ? ' (' . V::e($j['code']) . ')' : '' ?></td><td><?= (int) $j['send_attempts'] ?></td><td><?= V::e($j['created_at']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/job" class="inline"><?= $hid ?><input type="hidden" name="job" value="<?= V::e($j['id']) ?>">
    <?php if (in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="resend" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (in_array($j['state'], ['failed', 'poison'], true) && !in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="retry" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (!in_array($j['state'], ['done', 'failed', 'poison'], true)): ?><button class="btn" name="act" value="cancel" type="submit">Abbrechen</button><?php endif; ?></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>

<?php elseif ($tab === 'tokens'): ?>
<section aria-labelledby="zugaenge">
<h2 id="zugaenge">Tokens und Zugangshistorie</h2>
<p class="meta">BlogSite speichert nur einen Hash; Token-Werte erscheinen hier nie, persönliche Tokens nur einmal bei der Erstellung. Rollenänderungen wirken erst bei neuen Tokens. Widerruf gilt sofort.</p>
<form method="get" action="/admin/mcp-plattform" class="mc-filter"><input type="hidden" name="tab" value="tokens">
  <div class="fld"><label for="tf-q">Suche</label><input class="field" id="tf-q" name="q" type="search" maxlength="60" value="<?= V::e($tf['q']) ?>"></div>
  <div class="fld"><label for="tf-kind">Art</label><select class="field" id="tf-kind" name="kind"><?php foreach (['' => 'alle', 'personal' => 'Persönliche Tokens', 'access' => 'OAuth Access Tokens', 'refresh' => 'OAuth Refresh Tokens'] as $k => $l): ?><option value="<?= $k ?>"<?= $tf['kind'] === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></div>
  <div class="fld"><label for="tf-status">Status</label><select class="field" id="tf-status" name="status"><?php foreach (['' => 'alle', 'active' => 'aktiv', 'expired' => 'abgelaufen', 'revoked' => 'widerrufen'] as $k => $l): ?><option value="<?= $k ?>"<?= $tf['status'] === $k ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></div>
  <div class="fld"><button class="btn" type="submit">Filtern</button> <a class="btn" href="<?= V::e($u('tokens')) ?>">Zurücksetzen</a></div>
</form>
<?php $pages = max(1, (int) ceil($tokenTotal / $tokenPer)); $keepQ = array_filter($tf, static fn($v) => $v !== ''); ?>
<?php if (!empty($clientPanel)): $cp = $clientPanel; ?>
<section class="mc-panel" aria-labelledby="cp-t">
  <h3 id="cp-t">Sammelaktionen für <?= V::e($cp['name'] ?? 'diesen Client') ?></h3>
  <p class="meta">Client <code><?= V::e($cp['id']) ?></code>: <strong><?= (int) $cp['counts']['active'] ?></strong> aktiv, <strong><?= (int) $cp['counts']['expired'] ?></strong> abgelaufen, <strong><?= (int) $cp['counts']['revoked'] ?></strong> widerrufen (<?= (int) $cp['counts']['total'] ?> gesamt). Token-Werte werden nie angezeigt. <a href="<?= V::e($u('tokens')) ?>">Filter aufheben</a></p>
  <form method="post" action="/admin/mcp-plattform/token-client-widerruf" class="mc-confirm"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cp['id']) ?>">
    <p class="meta">Widerruft alle aktiven Zugänge dieses Clients sofort. Der Client bleibt aktiviert und muss sich neu autorisieren.</p>
    <label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Ich bestätige den Widerruf aller <?= (int) $cp['counts']['active'] ?> aktiven Zugänge dieses Clients.</label>
    <button class="btn" type="submit"<?= $cp['counts']['active'] === 0 ? ' disabled' : '' ?>>Alle Zugänge widerrufen</button></form>
  <form method="post" action="/admin/mcp-plattform/token-client-bereinigen" class="mc-confirm"><?= $hid ?><input type="hidden" name="client" value="<?= V::e($cp['id']) ?>">
    <p class="meta">Löscht abgelaufene und widerrufene Zugänge, deren Ende länger als die gewählte Frist zurückliegt. Aktive Zugänge bleiben unberührt; gelöschte Einträge sind aus der Historie weg.</p>
    <div class="fld"><label for="cp-days">Älter als</label><select class="field" id="cp-days" name="days"><?php foreach ($cp['purgeable'] as $d => $n): ?><option value="<?= (int) $d ?>"<?= (int) $d === 30 ? ' selected' : '' ?>><?= (int) $d ?> Tage (<?= (int) $n ?> Einträge)</option><?php endforeach; ?></select></div>
    <label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Ich bestätige das endgültige Löschen dieser Einträge.</label>
    <button class="btn" type="submit">Abgelaufene bereinigen</button></form>
</section>
<?php endif; ?>
<p class="meta"><?= (int) $tokenTotal ?> Einträge<?= $pages > 1 ? ', Seite ' . $tokenPage . ' von ' . $pages : '' ?></p>
<?php if (!$tokens): ?><p class="mc-empty">Keine Zugänge für diese Auswahl.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><caption class="sr-only">Zugänge und Zugangshistorie</caption><thead><tr><th scope="col">Art</th><th scope="col">Bezeichnung / Client</th><?php if ($manage): ?><th scope="col">Besitzer</th><?php endif; ?><th scope="col">Rechte (erteilt / wirksam)</th><th scope="col">Ablauf</th><th scope="col">Zuletzt</th><th scope="col">Status</th></tr></thead><tbody>
<?php foreach ($tokens as $t): $act = $t['revoked_at'] === null && strtotime((string) $t['expires_at'] . ' UTC') > time(); ?><tr><td><?= V::e(['personal' => 'persönlich', 'access' => 'OAuth Access', 'refresh' => 'OAuth Refresh'][$t['kind']] ?? $t['kind']) ?></td><td><?= V::e((string) ($t['label'] ?? $t['client_id'])) ?></td><?php if ($manage): ?><td><code><?= V::e(substr((string) $t['owner_oid'], 0, 8)) ?></code></td><?php endif; ?>
  <td><?= V::e($t['scopes']) ?><?php if (isset($effective[(int) $t['id']]) && array_diff(explode(' ', (string) $t['scopes']), $effective[(int) $t['id']])): ?><br><span class="meta">wirksam: <?= V::e($effective[(int) $t['id']] ? implode(' ', $effective[(int) $t['id']]) : 'nichts (App-Rolle fehlt)') ?></span><?php endif; ?></td><td><?= V::e((string) $t['expires_at']) ?></td><td><?= V::e((string) ($t['last_used_at'] ?? '–')) ?></td>
  <td><?php if ($act): ?><form method="post" action="/admin/mcp-plattform/token-widerruf" class="inline"><?= $hid ?><?php foreach ($keepQ as $k => $v): ?><input type="hidden" name="<?= V::e($k) ?>" value="<?= V::e($v) ?>"><?php endforeach; ?><input type="hidden" name="page" value="<?= (int) $tokenPage ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><button class="btn" type="submit">Widerrufen</button></form><?php else: ?><?= $t['revoked_at'] !== null ? 'widerrufen' : 'abgelaufen' ?><?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php if ($pages > 1): ?><nav class="mc-pager" aria-label="Seiten"><?php if ($tokenPage > 1): ?><a class="btn" href="<?= V::e($u('tokens', $keepQ + ['page' => $tokenPage - 1])) ?>">Zurück</a><?php endif; ?> <?php if ($tokenPage < $pages): ?><a class="btn" href="<?= V::e($u('tokens', $keepQ + ['page' => $tokenPage + 1])) ?>">Weiter</a><?php endif; ?></nav><?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>
<script src="/assets/js/mcp-cockpit.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/mcp-cockpit.js') ?>" defer></script>

<dialog id="dlg-token" class="overlay overlay-dialog" aria-labelledby="dlg-token-t">
  <form method="post" action="/admin/mcp-plattform/token" autocomplete="off">
    <?= $dlgHead('dlg-token', 'Persönliches Token erzeugen') ?>
    <?= $hid ?>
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
    <?= $hid ?>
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
    <?= $hid ?>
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
