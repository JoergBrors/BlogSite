<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $mcp @var array<string,list<string>> $reported @var list<array<string,mixed>> $probeRows @var list<array<string,mixed>> $runtimes */
$authL = ['none' => 'ohne Anmeldung', 'oauth' => 'OAuth', 'key' => 'Schlüssel/Bearer'];
$approved = [];
foreach ($mcp as $m) { $approved[(string) $m['name']] = $m; }
$repTools = []; // vom Agent nach lokaler Anmeldung gemeldete Werkzeuge je Servername
foreach (($reported ?? []) as $k => $rts) { [$sv, $tl] = explode('/', (string) $k, 2); $repTools[$sv][$tl] = $rts; }
$cand = []; // jüngste Prüfung je Servername (probeRows sind neueste zuerst)
foreach ($probeRows as $pr) { if (($pr['name'] ?? '') !== '' && !isset($cand[$pr['name']])) { $cand[$pr['name']] = $pr; } }
$names = array_values(array_unique(array_merge(array_keys($cand), array_keys($approved))));
sort($names);
$rows = []; $waiting = []; $waitConn = 0;
foreach ($names as $n) {
    $a = $approved[$n] ?? null; $pr = $cand[$n] ?? null; $d = $pr['data'] ?? [];
    $found = array_map(static fn($t) => explode('/', (string) $t, 2)[1] ?? (string) $t, array_values((array) ($d['t'] ?? [])));
    foreach (array_keys($repTools[$n] ?? []) as $t) { if (!in_array($t, $found, true)) { $found[] = $t; } }
    $state = 'unknown'; $text = ''; $hint = '';
    if ($a) { $state = $a['enabled'] ? 'live' : 'off'; $text = $a['enabled'] ? 'Freigegeben und aktiv' : 'Freigegeben, aber deaktiviert'; }
    elseif ($pr && !$pr['done']) { $state = 'wait'; $text = 'Wartet auf den Agent'; $hint = 'Der Agent holt die Prüfung bei der nächsten Synchronisation ab (etwa alle 20 Sekunden).'; }
    elseif ($found) { $state = 'ready'; $text = ($pr['code'] ?? '') === 'auth_required' ? 'Angemeldet – Werkzeuge gefunden' : 'Erreichbar – Werkzeuge gefunden'; }
    elseif ($pr && ($pr['code'] ?? '') === 'auth_required') { $state = 'auth'; $text = 'Wartet auf Anmeldung am Agent'; $hint = ($d['a'] ?? '') === 'oauth' ? 'OAuth: in der lokalen Oberfläche des Agents anmelden (Tokens bleiben dort).' : 'Schlüssel/Bearer: lokal am Agent hinterlegen.'; $waiting[] = $n; $waitConn = (int) $pr['conn']; }
    elseif ($pr && ($pr['code'] ?? '') === 'ok') { $state = 'empty'; $text = 'Erreichbar, aber keine Werkzeuge gemeldet'; }
    elseif ($pr) { $state = 'error'; $text = 'Prüfung fehlgeschlagen'; $hint = (string) $pr['hint']; }
    $rows[] = ['name' => $n, 'a' => $a, 'pr' => $pr, 'state' => $state, 'text' => $text, 'hint' => $hint, 'found' => $found, 'auth' => $authL[$d['a'] ?? ''] ?? '–'];
}
?>
<h1>MCP-Quellen</h1>
<?= V::render('_admin-nav', ['active' => 'mcp']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<details class="help"><summary>So funktioniert es</summary><div class="help-body">
  <ol class="meta"><li>Name und Adresse des MCP-Servers eintragen und „Prüfen“ wählen. Der Agent fragt den Server von seinem Netz aus ab.</li>
  <li>Ohne Anmeldung zeigt die Liste sofort die Werkzeuge. Verlangt der Server eine Anmeldung, meldest du dich lokal am Agent an (OAuth oder Schlüssel); diese Seite prüft dann selbständig weiter und listet die Werkzeuge, sobald der Agent sie meldet.</li>
  <li>Werkzeuge ankreuzen und „Freigeben“ wählen. Agenten dürfen nur freigegebene, aktive Server und nur die angekreuzten Werkzeuge nutzen.</li></ol>
  <p class="meta">Hier stehen nie Zugangsdaten; sie bleiben in der externen Runtime. Ausgaben von MCP-Servern gelten als unvertrauenswürdig.</p></div></details>

<h2>Server hinzufügen</h2>
<?php if (empty($runtimes)): ?><p class="meta">Noch keine Runtime verbunden. Ohne Agent kann kein Server geprüft werden.</p><?php else: ?>
<form method="post" action="/admin/pruefungen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="type" value="mcp"><input type="hidden" name="back" value="mcp">
  <p><label>Name (Kennung: Kleinbuchstaben, Ziffern, - und _)<br><input class="field" name="name" required pattern="[a-z0-9][a-z0-9_-]{1,39}" size="24" autocomplete="off" placeholder="docs-server" value="<?= V::e((string) ($old['name'] ?? '')) ?>"></label></p>
  <p><label>Adresse (https)<br><input class="field" name="url" type="url" required size="50" placeholder="https://mcp.example.org/mcp" value="<?= V::e((string) ($old['url'] ?? '')) ?>"></label></p>
  <?php if (count($runtimes) > 1): ?><p><label>Prüfen von Runtime<br><select class="field" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"<?= (int) ($old['connection'] ?? 0) === (int) $r['id'] ? ' selected' : '' ?>><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label></p>
  <?php else: ?><input type="hidden" name="connection" value="<?= (int) $runtimes[0]['id'] ?>"><p class="meta">Geprüft wird von der Runtime „<?= V::e($runtimes[0]['name']) ?>“.</p><?php endif; ?>
  <p><button class="btn btn-primary" type="submit">Prüfen</button></p>
</form>
<?php endif; ?>

<h2>Server und Status</h2>
<?php if (!$rows): ?><p class="meta">Noch kein Server geprüft oder freigegeben.</p><?php else: ?>
<?php if ($waiting): ?><p class="notice" role="status" id="mcp-wait" data-poll="<?= V::e((string) $waitConn) ?>" data-csrf="<?= V::e($csrf) ?>">Warte auf die Anmeldung am Agent für <strong><?= V::e(implode(', ', $waiting)) ?></strong>. Die Seite fragt automatisch alle 30 Sekunden nach (höchstens 10 Minuten), danach über „Erneut abfragen“.</p><?php endif; ?>
<?php foreach ($rows as $r): $a = $r['a']; $pr = $r['pr']; ?>
<section class="mc-panel" aria-labelledby="mcp-<?= V::e($r['name']) ?>">
  <h3 id="mcp-<?= V::e($r['name']) ?>"><?= V::e($r['name']) ?> <span class="meta">· <?= V::e($r['text']) ?></span></h3>
  <p class="meta"><code><?= V::e($a['url'] ?? ($pr['target'] ?? '')) ?></code><?= $pr ? ' · Anmeldeart: ' . V::e($r['auth']) . ' · letzte Prüfung ' . V::e(V::dateTime($pr['at'])) . ' (' . V::e($pr['runtime']) . ')' : '' ?></p>
  <?php if ($r['hint'] !== ''): ?><p class="meta"><?= V::e($r['hint']) ?></p><?php endif; ?>
  <?php if ($a): ?>
    <p>Erlaubte Werkzeuge:
      <?php foreach ($a['tools'] as $t): $seen = isset($repTools[$r['name']][$t]) || in_array($t, $r['found'], true); ?><span class="meta"><code><?= V::e($t) ?></code><?= $seen ? ' ✓' : '' ?></span> <?php endforeach; ?></p>
    <?php if ($r['found']): ?><p class="meta">✓ = vom Agent aktuell gemeldet. Gemeldet, aber nicht erlaubt: <?= V::e(implode(', ', array_diff($r['found'], $a['tools'])) ?: 'keine') ?>.</p><?php endif; ?>
    <form method="post" action="/admin/agenten/mcp/<?= (int) $a['id'] ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= $a['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $a['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
    <form method="post" action="/admin/agenten/mcp/<?= (int) $a['id'] ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Löschen</button></form>
  <?php elseif ($r['state'] === 'ready'): ?>
    <form method="post" action="/admin/agenten/mcp" class="stack">
      <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="name" value="<?= V::e($r['name']) ?>"><input type="hidden" name="url" value="<?= V::e((string) ($pr['target'] ?? '')) ?>"><input type="hidden" name="tools" value="">
      <fieldset><legend>Werkzeuge freigeben (<?= count($r['found']) ?> gefunden)</legend>
        <label class="mc-check"><input type="checkbox" data-check-all> Alle auswählen</label>
        <?php foreach ($r['found'] as $t): ?><label class="mc-check"><input type="checkbox" name="tools_pick[]" value="<?= V::e($r['name'] . '/' . $t) ?>"> <code><?= V::e($t) ?></code></label><?php endforeach; ?>
      </fieldset>
      <p><label>Beschreibung (optional)<br><input class="field" name="description" maxlength="200" size="50"></label></p>
      <p><button class="btn btn-primary" type="submit">Mit gewählten Werkzeugen freigeben</button></p>
    </form>
  <?php endif; ?>
  <?php if (!$a && $pr && in_array($r['state'], ['auth', 'error', 'empty', 'ready'], true)): ?>
    <form method="post" action="/admin/pruefungen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="type" value="mcp"><input type="hidden" name="back" value="mcp"><input type="hidden" name="connection" value="<?= (int) $pr['conn'] ?>">
      <button class="btn" type="submit" title="Fragt alle lokal am Agent konfigurierten MCP-Server ab, auch nach einer Anmeldung"><?= $r['state'] === 'auth' ? 'Erneut abfragen (nach Anmeldung)' : 'Erneut abfragen' ?></button></form>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>

<details class="help"><summary>Manuell freigeben (ohne Prüfung, nur Experten)</summary><div class="help-body">
<form method="post" action="/admin/agenten/mcp" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name<br><input class="field" name="name" required pattern="[a-z0-9][a-z0-9-]{1,39}" size="24"></label></p>
  <p><label>Adresse (https, öffentlicher Hostname)<br><input class="field" name="url" type="url" required size="50" placeholder="https://mcp.example.org/v1"></label></p>
  <p><label>Beschreibung<br><input class="field" name="description" maxlength="200" size="50"></label></p>
  <p><label>Werkzeuge (kommagetrennt)<br><input class="field" name="tools" required size="50" placeholder="search, fetch_page"></label></p>
  <button class="btn" type="submit">Server freigeben</button>
</form></div></details>

<p><a href="/admin">← Administration</a></p>
