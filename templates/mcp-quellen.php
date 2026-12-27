<?php
use BlogSite\View as V;
?>
<h1>MCP-Quellen</h1>
<?= V::render('_admin-nav', ['active' => 'mcp']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<h2>Freigegebene Server</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Agenten dürfen nur hier freigegebene, aktive Server nennen – und nur die aufgeführten Werkzeuge. Hier stehen keine Zugangsdaten; sie bleiben in der externen Runtime. Ausgaben von MCP-Servern gelten als unvertrauenswürdig.</p></div></details>
<?php if (empty($mcp)): ?><p class="meta">Keine MCP-Server freigegeben.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Name</th><th>URL</th><th>Erlaubte Werkzeuge</th><th>Status</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($mcp as $m): ?>
    <tr><td><strong><?= V::e($m['name']) ?></strong><br><span class="meta"><?= V::e($m['description']) ?></span></td><td><code><?= V::e($m['url']) ?></code></td><td><?= V::e(implode(', ', $m['tools'])) ?></td><td><?= $m['enabled'] ? 'aktiv' : 'deaktiviert' ?></td>
      <td>
        <form method="post" action="/admin/agenten/mcp/<?= (int) $m['id'] ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= $m['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $m['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
        <form method="post" action="/admin/agenten/mcp/<?= (int) $m['id'] ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Löschen</button></form>
      </td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<h2>1. Beim Agent abfragen</h2>
<p class="meta">Der Agent prüft den Server von seinem Netz aus: erkennt die Anmeldeart (keine, OAuth mit Discovery, Schlüssel) und listet – wenn ohne Anmeldung möglich – die Werkzeuge. Das Ergebnis erscheint nach der nächsten Synchronisation hier; danach Seite neu laden.</p>
<?php if (empty($runtimes)): ?><p class="meta">Noch keine Runtime verbunden.</p><?php else: ?>
<form method="post" action="/admin/pruefungen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="type" value="mcp"><input type="hidden" name="back" value="mcp">
  <p><label>Name (Kennung für die Freigabe)<br><input class="field" name="name" required pattern="[a-z0-9][a-z0-9-]{1,39}" size="24"></label></p>
  <p><label>URL (https)<br><input class="field" name="url" type="url" required size="50" placeholder="https://mcp.example.org/mcp"></label></p>
  <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label>
     <button class="btn" type="submit">Beim Agent abfragen</button></p>
</form>
<?php endif; ?>
<?php if (!empty($probeRows)): ?>
<table class="checks">
  <thead><tr><th>Server</th><th>Runtime</th><th>Ergebnis</th><th>Anmeldung</th><th>Werkzeuge</th></tr></thead>
  <tbody>
  <?php $auth = ['none' => 'keine', 'oauth' => 'OAuth (am Agent anmelden)', 'key' => 'Schlüssel/Bearer (lokal am Agent)']; foreach ($probeRows as $pr): $d = $pr['data']; ?>
    <tr><td><code><?= V::e($pr['target']) ?></code></td><td><?= V::e($pr['runtime']) ?></td>
      <td><?= $pr['done'] ? V::e(($pr['code'] ?? '') . ' – ' . $pr['hint']) : 'wartet auf den Agent' ?></td>
      <td><?= V::e($auth[$d['a'] ?? ''] ?? '–') ?><?= !empty($d['dcr']) ? ' · Selbstregistrierung möglich' : '' ?></td>
      <td><?= isset($d['t']) ? count((array) $d['t']) : '–' ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
<h2>2. Server freigeben</h2>
<form method="post" action="/admin/agenten/mcp">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name<br><input class="field" name="name" required pattern="[a-z0-9][a-z0-9-]{1,39}" size="24"></label></p>
  <p><label>URL (https, öffentlicher Hostname)<br><input class="field" name="url" type="url" required size="50" placeholder="https://mcp.example.org/v1"></label></p>
  <p><label>Beschreibung<br><input class="field" name="description" maxlength="200" size="50"></label></p>
  <?php $byServer = []; foreach (($reported ?? []) as $k => $rts) { [$sv, $tl] = explode('/', $k, 2); $byServer[$sv][$tl] = $rts; } ?>
  <?php if ($byServer): ?>
  <fieldset><legend>Werkzeuge aus der Runtime-Abfrage</legend>
    <p class="meta">Von einer Runtime gemeldet. Es zählen nur Werkzeuge des Servers, dessen Name oben steht (Name = Server-Kennung der Runtime). Standard: nichts erlaubt.</p>
    <?php foreach ($byServer as $sv => $tls): ?>
      <p><strong><?= V::e($sv) ?></strong><br>
      <?php foreach ($tls as $tl => $rts): ?><label><input type="checkbox" name="tools_pick[]" value="<?= V::e($sv . '/' . $tl) ?>"> <?= V::e($tl) ?></label> <?php endforeach; ?></p>
    <?php endforeach; ?>
  </fieldset>
  <?php endif; ?>
  <p><label>Weitere Werkzeuge (kommagetrennt<?= $byServer ? ', optional' : ', Pflicht' ?>)<br><input class="field" name="tools" <?= $byServer ? '' : 'required' ?> size="50" placeholder="search, fetch_page"></label></p>
  <p class="meta">Anmeldung: Zugangsdaten und OAuth-Anmeldung (Discovery, PKCE) erledigt immer der Agent lokal – hier werden nie Tokens oder Schlüssel eingetragen. Eine Anmeldung an der Runtime ist nötig, bevor Werkzeuge gemeldet werden können; „Prüfungen“ → „MCP-Server und Werkzeuge erkennen“ fragt sie ab.</p>
  <button class="btn btn-primary" type="submit">Server freigeben</button>
</form>

<p><a href="/admin">← Administration</a></p>
