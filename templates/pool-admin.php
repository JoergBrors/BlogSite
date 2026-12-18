<?php
use BlogSite\View as V;

$kindLabel = ['research' => 'Recherche', 'mcp' => 'MCP-Server', 'crawler' => 'Crawler'];
?>
<h1>Agent-Pool</h1>
<?= V::render('_admin-nav', ['active' => 'pool']) ?>
<p class="lead">Agenten, die als MCP-, Recherche- oder Crawler-Server laufen (Azure Function / Web App). Der Blog-Server hält ihre Konfiguration verschlüsselt und liefert sie nur age-verschlüsselt an den jeweiligen Agenten. Private Schlüssel liegen ausschließlich beim Agenten.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$ready): ?><p class="notice" role="alert">Der Pool ist nicht eingerichtet: <code>POOL_CONFIG_KEYS</code> fehlt in <code>config/.env</code> (Schlüssel mit <code>php tools/pool-key.php generate</code> erzeugen).</p><?php endif; ?>

<h2>Agenten</h2>
<?php if (!$agents): ?><p class="meta">Noch keine Pool-Agenten angelegt.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Agent</th><th>Art</th><th>Mitglieder</th><th>Schlüssel (Fingerabdruck)</th><th>Letzter Abruf</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($agents as $a): ?>
    <tr>
      <td><strong><?= V::e($a['name']) ?></strong><br><span class="meta"><?= V::e($a['url']) ?> · v<?= (int) $a['config_version'] ?></span></td>
      <td><?= V::e($kindLabel[$a['kind']] ?? $a['kind']) ?></td>
      <td><?= $a['members'] ? V::e(implode(', ', array_map(static fn($m) => $m['member_kind'] . ':' . $m['member_name'], $a['members']))) : '–' ?></td>
      <td><code><?= V::e($a['fingerprint']) ?></code>
        <?php if ($a['next_fingerprint']): ?><br><span class="notice" role="status">Neuer Schlüssel vorgeschlagen: <code><?= V::e($a['next_fingerprint']) ?></code><?= (int) $a['next_confirmed'] ? ' (bestätigt, Agent schließt den Wechsel ab)' : '' ?></span>
          <?php if (!(int) $a['next_confirmed']): ?>
            <form method="post" action="/admin/pool/<?= (int) $a['id'] ?>/bestaetigen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
              <label>Fingerabdruck vom Agenten abgleichen <input name="fingerprint" required autocomplete="off" inputmode="text" size="22"></label> <button class="btn" type="submit">Bestätigen</button></form>
          <?php endif; ?>
          <form method="post" action="/admin/pool/<?= (int) $a['id'] ?>/verwerfen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Vorschlag verwerfen</button></form>
        <?php endif; ?></td>
      <td><?= $a['last_fetch_at'] ? V::e(V::dateTime($a['last_fetch_at'])) : 'noch nie' ?></td>
      <td>
        <form method="post" action="/admin/pool/<?= (int) $a['id'] ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= $a['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $a['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
        <form method="post" action="/admin/pool/<?= (int) $a['id'] ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Löschen</button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>

<h2>Agent anlegen oder aktualisieren</h2>
<p class="meta">Der Name aktualisiert einen vorhandenen Agenten (neue Konfigurationsversion). Konfiguration enthält nie Zugangsdaten; erlaubte Felder: topic, instructions, provider, model, sources_allowlist, refresh_minutes, tools.</p>
<form method="post" action="/admin/pool" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label>Name <input name="name" required pattern="[a-z0-9][a-z0-9-]{1,39}" autocomplete="off"></label>
  <label>Art <select name="kind"><?php foreach ($kindLabel as $k => $l): ?><option value="<?= V::e($k) ?>"><?= V::e($l) ?></option><?php endforeach; ?></select></label>
  <label>Endpunkt (https) <input name="url" type="url" required placeholder="https://agent.azurewebsites.net/mcp"></label>
  <label>Zielgruppe (Entra-App-ID-URI) <input name="audience" required placeholder="api://blogsite-agent-…"></label>
  <label>Objekt-ID der Managed Identity <input name="machine_oid" placeholder="GUID"></label>
  <label>Öffentlicher age-Schlüssel des Agenten <input name="recipient" required placeholder="age1…" autocomplete="off"></label>
  <label>Mitglieder (mcp:name, agent:name, kommagetrennt) <input name="members" autocomplete="off"></label>
  <label>Konfiguration (JSON) <textarea name="config" rows="6" spellcheck="false">{"topic":"","instructions":"","sources_allowlist":["example.org"],"refresh_minutes":1440}</textarea></label>
  <button class="btn primary" type="submit">Verschlüsselt speichern</button>
</form>
