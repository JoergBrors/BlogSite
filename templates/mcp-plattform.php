<?php
use BlogSite\View as V;

$scopes = \BlogSite\Mcp\Tokens::SCOPES;
?>
<h1>MCP-Plattform</h1>
<?= V::render('_admin-nav', ['active' => 'mcp-plattform']) ?>
<p class="lead">BlogSite stellt unter <code><?= V::e($base) ?>/mcp</code> einen MCP-Server bereit. KI-Clients lesen veröffentlichte Artikel und können Entwürfe beauftragen. <strong>Eingaben sind öffentlich freigegeben</strong>; BlogSite veröffentlicht nie automatisch, Entwürfe prüft ein Mensch.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newToken)): ?><p class="notice" role="status"><strong>Dein neues Token (nur jetzt sichtbar):</strong><br><code><?= V::e($newToken) ?></code></p><?php endif; ?>

<h2>Persönliches Token</h2>
<form method="post" action="/admin/mcp-plattform/token" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Bezeichnung <input class="field" name="label" maxlength="60" required></label>
     <label>Gültig (Tage, höchstens 90) <input class="field mc-short" name="days" type="number" min="1" max="90" value="30"></label></p>
  <fieldset><legend>Rechte</legend>
    <label class="mc-check"><input type="checkbox" name="scope[]" value="articles:read" checked> <?= V::e($scopes['articles:read']) ?></label>
    <?php if ($canWrite): ?><label class="mc-check"><input type="checkbox" name="scope[]" value="drafts:write"> <?= V::e($scopes['drafts:write']) ?></label><?php endif; ?></fieldset>
  <p><button class="btn btn-primary" type="submit">Token erzeugen</button></p>
</form>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Das Token trägst du im MCP-Client als <code>Authorization: Bearer …</code> ein. BlogSite speichert nur einen Hash. Rollenänderungen wirken erst bei neuen Tokens – daher die kurze Laufzeit.</p></div></details>

<h2>Tokens und Anmeldungen</h2>
<?php if (!$tokens): ?><p class="meta">Keine Tokens.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Art</th><th>Bezeichnung / Client</th><?php if ($manage): ?><th>Besitzer</th><?php endif; ?><th>Rechte</th><th>Ablauf</th><th>Zuletzt</th><th></th></tr></thead><tbody>
<?php foreach ($tokens as $t): ?><tr><td><?= V::e($t['kind']) ?></td><td><?= V::e((string) ($t['label'] ?? $t['client_id'])) ?></td><?php if ($manage): ?><td><code><?= V::e(substr((string) $t['owner_oid'], 0, 8)) ?></code></td><?php endif; ?>
  <td><?= V::e($t['scopes']) ?></td><td><?= V::e($t['expires_at']) ?></td><td><?= V::e((string) $t['last_used_at']) ?: '–' ?></td>
  <td><?php if ($t['revoked_at'] === null): ?><form method="post" action="/admin/mcp-plattform/token-widerruf" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>"><button class="btn" type="submit">Widerrufen</button></form><?php else: ?>widerrufen<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>

<?php if ($manage): ?>
<h2>Werkzeuge</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Lesewerkzeuge sind standardmäßig an. Schreibende Werkzeuge schaltest du bewusst frei. Veröffentlichen, Löschen, Rollen und Zugangsdaten gibt es über MCP nie.</p></div></details>
<div class="table-scroll"><table class="checks"><thead><tr><th>Werkzeug</th><th>Scope</th><th>Status</th></tr></thead><tbody>
<?php foreach ($tools as $t): ?><tr><td><code><?= V::e($t['name']) ?></code><br><span class="meta"><?= V::e($t['desc']) ?></span></td><td><?= V::e($t['scope']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/werkzeug" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="tool" value="<?= V::e($t['name']) ?>"><input type="hidden" name="on" value="<?= $t['on'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $t['on'] ? 'Aktiv – abschalten' : 'Aus – einschalten' ?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div>

<h2>OAuth-Clients</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Clients wie Claude oder ChatGPT melden sich per OAuth (PKCE S256) an; die Zustimmung erteilt eine angemeldete Person. Öffentliche Registrierung ist begrenzt (Tageslimit, nur bekannte Redirect-Hosts).</p></div></details>
<form method="post" action="/admin/mcp-plattform/client" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="80" required></label></p>
  <p><label>Redirect-URIs (https, eine je Zeile) <textarea class="field" name="uris" rows="2" required></textarea></label></p>
  <p><button class="btn" type="submit">Client anlegen</button></p>
</form>
<?php if ($clients): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Client</th><th>Herkunft</th><th>Status</th></tr></thead><tbody>
<?php foreach ($clients as $c): ?><tr><td><strong><?= V::e($c['name']) ?></strong><br><code><?= V::e($c['client_id']) ?></code><br><span class="meta"><?= V::e(implode(', ', (array) json_decode((string) $c['redirect_uris'], true))) ?></span></td><td><?= V::e($c['source']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/client-aus" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="client" value="<?= V::e($c['client_id']) ?>"><input type="hidden" name="on" value="<?= (int) $c['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $c['enabled'] ? 'Sperren' : 'Aktivieren' ?></button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>

<h2>Aufträge (Gruppe)</h2>
<form method="post" action="/admin/mcp-plattform/gruppe" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Verarbeitungsgruppe für MCP-Aufträge <select class="field" name="group"><option value="">– keine (Aufträge aus) –</option><?php foreach ($groups as $g): ?><option value="<?= (int) $g['id'] ?>"<?= (int) $g['mcp_enabled'] ? ' selected' : '' ?>><?= V::e($g['name']) ?><?= $g['queue_name'] ? '' : ' (ohne Queue)' ?></option><?php endforeach; ?></select></label>
     <label>Komponente (Kennung) <input class="field" name="component" maxlength="28" value="<?= V::e((string) (array_values(array_filter($groups, static fn($g) => (int) $g['mcp_enabled']))[0]['mcp_component'] ?? '')) ?>"></label>
     <button class="btn" type="submit">Speichern</button></p>
</form>
<p class="meta">Zustände: <?= V::e(implode(', ', array_map(static fn($k, $v) => "$k $v", array_keys($counts), $counts)) ?: 'noch keine Aufträge') ?></p>
<?php if ($jobs): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Auftrag</th><th>Zustand</th><th>Versuche</th><th>Angelegt</th><th></th></tr></thead><tbody>
<?php foreach ($jobs as $j): ?><tr><td><code><?= V::e(substr($j['id'], 0, 10)) ?></code> <?= V::e($j['operation']) ?><br><span class="meta"><?= V::e($j['grp']) ?></span></td><td><?= V::e($j['state']) ?><?= $j['code'] ? ' (' . V::e($j['code']) . ')' : '' ?></td><td><?= (int) $j['send_attempts'] ?></td><td><?= V::e($j['created_at']) ?></td>
  <td><form method="post" action="/admin/mcp-plattform/job" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="job" value="<?= V::e($j['id']) ?>">
    <?php if (in_array($j['code'], ['send_failed', 'send_pending'], true)): ?><button class="btn" name="act" value="resend" type="submit">Erneut senden</button><?php endif; ?>
    <?php if (!in_array($j['state'], ['done', 'failed', 'poison'], true)): ?><button class="btn" name="act" value="cancel" type="submit">Abbrechen</button><?php endif; ?></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php endif; ?>
