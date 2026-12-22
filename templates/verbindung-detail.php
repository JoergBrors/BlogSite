<?php
use BlogSite\Connect\ConnectService as C;
use BlogSite\View as V;

/** @var array $conn @var list<array> $certs @var list<array> $events @var list<array{level:string,text:string}> $hints */
$statusLabel = ['pairing' => 'wartet auf Kopplung', 'pending' => 'wartet auf Bestätigung', 'active' => 'aktiv', 'disabled' => 'deaktiviert', 'revoked' => 'widerrufen'];
$allowed = C::TYPES[$conn['type']][1] ?? [];
$have = array_filter(explode(',', (string) $conn['scopes']));
?>
<h1>Verbindung: <?= V::e($conn['name']) ?></h1>
<?= V::render('_admin-nav', ['active' => 'verbindungen']) ?>
<p><a href="/admin/verbindungen">← Alle Verbindungen</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<section class="mc-panel" data-panel="uebersicht" data-title="Übersicht">
<h2>Zustand</h2>
<ul class="app-list">
<?php foreach ($hints as $h): ?>
  <li><strong><?= ['ok' => 'In Ordnung', 'warn' => 'Hinweis', 'error' => 'Problem'][$h['level']] ?? '' ?>:</strong> <?= V::e($h['text']) ?></li>
<?php endforeach; ?>
</ul>
<table class="checks"><tbody>
  <tr><th scope="row">Typ</th><td><?= V::e(C::TYPES[$conn['type']][0] ?? $conn['type']) ?></td></tr>
  <tr><th scope="row">Status</th><td><?= V::e($statusLabel[$conn['status']] ?? $conn['status']) ?></td></tr>
  <tr><th scope="row">Letzter Kontakt</th><td><?= $conn['last_seen_at'] ? V::e(V::dateTime($conn['last_seen_at'])) : '–' ?></td></tr>
  <tr><th scope="row">Version der Komponente</th><td><?= V::e($conn['version'] ?? '–') ?></td></tr>
  <tr><th scope="row">Angelegt</th><td><?= V::e(V::dateTime($conn['created_at'])) ?></td></tr>
</tbody></table>

</section>
<section class="mc-panel" data-panel="konfiguration" data-title="Konfiguration">
<h2>Funktionen</h2>
<?php if (!$allowed): ?>
  <p class="meta">Dieser Verbindungstyp hat keine Server-Funktionen (z. B. die Author App sendet nur Anfragen, die eine menschliche Anmeldung erfordern).</p>
<?php else: ?>
<form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/funktionen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <fieldset><legend>Erlaubte Funktionen</legend>
    <?php foreach (C::SCOPES as $s => $label): if (!in_array($s, $allowed, true)) { continue; } ?>
      <p><label><input type="checkbox" name="scopes[]" value="<?= V::e($s) ?>"<?= in_array($s, $have, true) ? ' checked' : '' ?>> <?= V::e($label) ?></label></p>
    <?php endforeach; ?>
  </fieldset>
  <p><button class="btn btn-primary" type="submit">Funktionen speichern</button></p>
</form>
<?php endif; ?>
</section>
<?php if (in_array('agent.sync', $have, true)): $cs = $rtConfig['config_state'] ?? null; ?>
<section class="mc-panel" data-panel="komponenten" data-title="Komponenten">
<h2>Komponenten und Konfiguration</h2>
<table class="checks"><tbody>
  <tr><th scope="row">Gewünschte Version</th><td><?= isset($rtConfig['desired_version']) ? (int) $rtConfig['desired_version'] : '–' ?></td></tr>
  <tr><th scope="row">Angewendete Version</th><td><?= isset($rtConfig['applied_version']) ? (int) $rtConfig['applied_version'] : '–' ?></td></tr>
  <tr><th scope="row">Zustand der Runtime</th><td><?= V::e(['synced' => 'synchron', 'pending_approval' => 'wartet auf lokale Freigabe', 'error' => 'Fehler: ' . ($rtConfig['config_error'] ?? ''), 'none' => 'noch keine zentrale Konfiguration'][$cs ?? 'none'] ?? '–') ?></td></tr>
</tbody></table>
<?php if (($rtConfig['config_state'] ?? '') === 'error' && preg_match('/^invalid: ([a-z0-9][a-z0-9-]{1,39}): (.+)$/', (string) ($rtConfig['config_error'] ?? ''), $cfgErr) === 1): ?><p class="notice" role="alert"><strong>Die Komponente „<?= V::e($cfgErr[1]) ?>“ hat eine ungültige Einstellung:</strong> <?= V::e($cfgErr[2]) ?>. Die Runtime arbeitet mit der letzten gültigen Version weiter. <a href="/admin/komponenten/<?= V::e($cfgErr[1]) ?>">Komponente öffnen und korrigieren</a> – danach wird die Konfiguration automatisch neu übernommen.</p><?php endif; ?>
<?php if (($rtConfig['config_state'] ?? '') === 'pending_approval'): ?><p class="notice" role="status">Die Runtime wartet auf eine lokale Freigabe sicherheitskritischer Werte (Endpunkte, Quellen, Werkzeuge). Die bisherige Konfiguration läuft weiter. Freigabe in der lokalen Oberfläche der Runtime.</p><?php endif; ?>
<?php if ($rtWorkloads): ?><ul class="app-list"><?php foreach ($rtWorkloads as $x): ?><li><a href="/admin/komponenten/<?= V::e($x['workload_key']) ?>"><?= V::e($x['name']) ?></a> – <?= V::e(['active' => 'aktiv', 'pending' => 'wartet auf Übergabe', 'handover' => 'wird abgegeben'][$x['state']] ?? $x['state']) ?></li><?php endforeach; ?></ul>
<?php else: ?><p class="meta">Keine Komponenten zugewiesen. <a href="/admin/komponenten">Komponente anlegen und zuweisen</a>.</p><?php endif; ?>
</section>
<section class="mc-panel" data-panel="benutzer" data-title="Benutzer">
<h3>Zugriff auf die lokale Oberfläche</h3>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Wer sich an der Oberfläche dieser Runtime anmelden darf und mit welchem Recht (Administrator: alles lokal; Operator: Läufe steuern; Viewer: nur lesen). Die Liste enthält nur Kennungen und Rollen und wandert mit der Konfiguration zur Runtime.</p></div></details>
<?php $accessRoles = ['runtime_admin' => 'Runtime Administrator', 'workload_admin' => 'Workload Administrator', 'operator' => 'Operator', 'provider_admin' => 'Provider Administrator', 'mcp_admin' => 'MCP Administrator', 'security_admin' => 'Security Administrator', 'auditor' => 'Auditor', 'viewer' => 'Viewer', 'admin' => 'Administrator']; $originLabel = ['agent' => 'Agent-Konto (E-Mail, Passwort und Code)', 'entra' => 'Entra ID']; $assignedAgent = array_column(array_filter($access, static fn($x) => $x['origin'] === 'agent'), 'id'); ?>
<?php if ($access): ?><table class="mc-table"><thead><tr><th>Person</th><th>Herkunft</th><th>Recht</th><th></th></tr></thead><tbody>
<?php foreach ($access as $u): ?><tr><td><strong><?= V::e($u['name']) ?></strong><br><span class="meta"><?= V::e($u['detail']) ?><?= $u['status'] !== 'active' ? ' · Status: ' . V::e(['invited' => 'eingeladen', 'locked' => 'gesperrt'][$u['status']] ?? $u['status']) : '' ?></span></td>
  <td><?= V::e($originLabel[$u['origin']] ?? $u['origin']) ?></td><td><?= V::e($accessRoles[$u['role']] ?? $u['role']) ?></td>
  <td><?php if ($u['origin'] === 'entra'): ?><form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/benutzer-entfernen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="oid" value="<?= V::e($u['id']) ?>"><button class="btn" type="submit">Entfernen</button></form>
  <?php else: ?><form method="post" action="/admin/agent-benutzer/<?= (int) $u['id'] ?>/abziehen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="connection" value="<?= (int) $conn['id'] ?>"><input type="hidden" name="back" value="/admin/verbindungen/<?= (int) $conn['id'] ?>"><button class="btn" type="submit">Entfernen</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table><?php else: ?><p class="meta">Noch niemand zugeordnet.</p><?php endif; ?>
<h4>Agent-Konto zuordnen</h4>
<?php $freeAgents = array_values(array_filter($agentAccounts, static fn($x) => !in_array((string) $x['id'], $assignedAgent, true))); ?>
<?php if ($freeAgents): ?><ul class="app-list"><?php foreach ($freeAgents as $x): ?><li><strong><?= V::e($x['display_name']) ?></strong> – <?= V::e($x['email']) ?>
  <form method="post" action="/admin/agent-benutzer/<?= (int) $x['id'] ?>/zuordnen" class="inline">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="connection" value="<?= (int) $conn['id'] ?>"><input type="hidden" name="back" value="/admin/verbindungen/<?= (int) $conn['id'] ?>">
    <label class="meta">Recht <select class="field" name="role"><?php foreach (\BlogSite\Identity\AgentUsers::ROLES as $r): ?><option value="<?= V::e($r) ?>"<?= $r === 'viewer' ? ' selected' : '' ?>><?= V::e($accessRoles[$r]) ?></option><?php endforeach; ?></select></label>
    <button class="btn btn-primary" type="submit">Zugriff erteilen</button></form></li><?php endforeach; ?></ul>
<?php else: ?><p class="meta">Alle Agent-Konten sind zugeordnet. Neue Konten legst du unter <a href="/admin/agent-benutzer">Agent-Benutzer</a> an.</p><?php endif; ?>
<h4>Entra-Benutzer zuordnen</h4>
<form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/benutzer" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Benutzer (Objekt-ID) <input class="field" name="oid" list="known-users" maxlength="64" required autocomplete="off"></label><datalist id="known-users"><?php foreach ($knownUsers as $ku): ?><option value="<?= V::e($ku['oid']) ?>"><?= V::e('Entra-Benutzer ' . substr((string) $ku['oid'], 0, 8) . ' – ' . ($ku['last_login'] ?? 'noch nie angemeldet')) ?></option><?php endforeach; ?></datalist>
     <label>Recht <select class="field" name="role"><option value="admin">Administrator</option><option value="operator">Operator</option><option value="viewer">Viewer</option></select></label></p>
  <p class="meta">Entra-Benutzer sind nur an ihrer Objekt-ID erkennbar; BlogSite speichert dazu keine Namen oder E-Mail-Adressen.</p>
  <p><button class="btn btn-primary" type="submit">Zugriff erteilen</button></p>
</form>
<?php $central = array_column($rtWorkloads, 'workload_key'); $local = array_values(array_filter($rtConfig['mirror'] ?? [], static fn($m) => !in_array($m['local_key'], $central, true))); ?>
</section>
<section class="mc-panel" data-panel="komponenten" data-title="Komponenten">
<?php if ($local): ?>
<h3>Lokal angelegte Agenten</h3>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Diese Agenten existieren nur auf der Runtime. Du kannst ihre Definition anfordern (ohne Geheimnisse und Ergebnisse) und als zentrale Komponente übernehmen; nichts geschieht automatisch.</p></div></details>
<ul class="app-list"><?php foreach ($local as $m): ?><li><code><?= V::e($m['local_key']) ?></code>
  <form method="post" action="/admin/agenten/befehl" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="connection" value="<?= (int) $conn['id'] ?>"><input type="hidden" name="agent_key" value="<?= V::e($m['local_key']) ?>"><input type="hidden" name="kind" value="publish_definition"><button class="btn" type="submit">Definition anfordern</button></form></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php foreach ($proposals as $p): ?>
<form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/vorschlag" class="stack notice">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="proposal" value="<?= (int) $p['id'] ?>">
  <p><strong>Vorschlag: <code><?= V::e($p['local_key']) ?></code></strong> – <?= V::e((string) ($p['def']['name'] ?? '')) ?> (<?= V::e((string) ($p['def']['provider'] ?? '')) ?>, Zeitplan <?= V::e((string) ($p['def']['schedule']['kind'] ?? 'manual')) ?>), empfangen <?= V::e(V::dateTime($p['received_at'])) ?></p>
  <p><label>Typ <select class="field" name="kind"><?php foreach (\BlogSite\Connect\ConfigService::KINDS as $k): ?><option><?= V::e($k) ?></option><?php endforeach; ?></select></label></p>
  <p><button class="btn btn-primary" type="submit" name="do" value="uebernehmen">Als zentrale Komponente übernehmen</button> <button class="btn" type="submit" name="do" value="verwerfen">Verwerfen</button></p>
</form>
<?php endforeach; ?>
</section>
<?php endif; ?>
<?php if (in_array($conn['type'], ['openai', 'anthropic', 'google', 'foundry', 'research', 'crawler', 'mcp'], true) && $conn['status'] !== 'revoked'): ?>
<section class="mc-panel" data-panel="komponenten" data-title="Komponenten">
<h2>In Komponente umwandeln</h2>
<p>Diese Verbindung stammt aus der früheren Modellierung „ein Anbieter = eine Verbindung“. Sie lässt sich als Komponente auf einer Runtime weiterführen. Die Komponente startet deaktiviert, du ergänzt Aufgabe und Anweisungen, und die alte Verbindung wird widerrufen.</p>
<form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/umwandeln" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Ziel-Runtime <select class="field" name="target" required><?php foreach ($runtimes as $r): if ((int) $r['id'] === (int) $conn['id']) { continue; } ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label></p>
  <p><label><input type="checkbox" name="confirm" value="1" required> Ja, umwandeln und die alte Verbindung widerrufen</label></p>
  <p><button class="btn btn-primary" type="submit">Umwandeln</button></p>
</form>
</section>
<?php endif; ?>
<?php if ($conn['type'] === 'author_app'): ?>
<section class="mc-panel" data-panel="konfiguration" data-title="Konfiguration">
<h2>Zuordnung der Author App</h2>
<form method="post" action="/admin/verbindungen/<?= (int) $conn['id'] ?>/zuordnung" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Eigentümer (Objekt-ID einer Person mit Autoren- oder Redakteursrolle)<br><input name="owner_oid" value="<?= V::e((string) ($conn['owner_oid'] ?? '')) ?>" maxlength="64" autocomplete="off"></label></p>
  <p><label>Erlaubte Browser-Origin der App (z. B. https://autor.example.org oder http://localhost:8080)<br><input name="origin" value="<?= V::e((string) ($conn['allowed_origin'] ?? '')) ?>" maxlength="200" autocomplete="off"></label></p>
  <p class="meta">Die App darf nur verschlüsselte Entwürfe dieses Eigentümers anlegen oder aktualisieren. Einreichen, Prüfen und Freigeben bleiben in der Weboberfläche mit den üblichen Rollen und dem Vier-Augen-Prinzip.</p>
  <p><button class="btn btn-primary" type="submit">Zuordnung speichern</button></p>
</form>
</section>
<?php endif; ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Veröffentlichen ist keine mögliche Funktion: Agenten und Apps können nur einreichen.</p></div></details>

<section class="mc-panel" data-panel="monitoring" data-title="Monitoring">
<h2>Monitoring</h2>
<?php $mp = $rtMetrics ?? null; ?>
<?php if (!$mp): ?><p class="meta">Keine Messwerte (nicht verfügbar). Die Runtime meldet sie ab Agent-Version mit Cockpit.</p><?php else: ?>
<table class="checks"><tbody>
  <tr><th scope="row">CPU</th><td><?= $mp['cpu'] === null ? 'nicht verfügbar' : (int) $mp['cpu'] . ' %' ?></td></tr>
  <tr><th scope="row">Arbeitsspeicher</th><td><?= $mp['mem'] === null ? 'nicht verfügbar' : (int) $mp['mem'] . ' %' ?></td></tr>
  <tr><th scope="row">Speicher</th><td><?= $mp['disk'] === null ? 'nicht verfügbar' : (int) $mp['disk'] . ' %' ?></td></tr>
  <tr><th scope="row">Laufende Jobs</th><td><?= (int) $mp['jobs'] ?></td></tr>
  <tr><th scope="row">Stand</th><td><?= V::e(V::dateTime($mp['t'])) ?></td></tr>
</tbody></table>
<?php endif; ?>
<p><a href="/admin/monitoring?runtime=<?= (int) $conn['id'] ?>">Verlauf im Monitoring öffnen</a></p>
</section>
<section class="mc-panel" data-panel="diagnose" data-title="Diagnose">
<h2>Diagnose</h2>
<?php $caps = json_decode((string) ($rtConfig['capabilities'] ?? ''), true); ?>
<?php if (!is_array($caps)): ?><p class="meta">Keine Fähigkeiten gemeldet (nicht verfügbar).</p><?php else: ?>
<table class="checks"><tbody><?php foreach ($caps as $k => $v): ?><tr><th scope="row"><?= V::e((string) $k) ?></th><td><?= V::e(is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE)) ?></td></tr><?php endforeach; ?></tbody></table>
<?php endif; ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Geheimnisse und Inhalte werden hier nie angezeigt. Die ausführliche Diagnose liegt in der lokalen Oberfläche unter „Diagnose“.</p></div></details>
</section>
<section class="mc-panel" data-panel="zertifikate" data-title="Zertifikate">
<h2>Zertifikate</h2>
<?php if (!$certs): ?><p class="meta">Noch kein Zertifikat registriert.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Fingerabdruck</th><th>Zustand</th><th>Gültig bis</th></tr></thead>
  <tbody><?php foreach ($certs as $k): ?>
    <tr><td><code><?= V::e(implode(' ', str_split(substr($k['fingerprint'], 0, 32), 8))) ?>…</code></td><td><?= V::e(['current' => 'aktuell', 'next' => 'vorgemerkt (Erneuerung)', 'retired' => 'abgelöst'][$k['status']] ?? $k['status']) ?></td><td><?= V::e(V::date($k['not_after'])) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

</section>
<section class="mc-panel" data-panel="historie" data-title="Historie">
<h2>Letzte Ereignisse</h2>
<?php if (!$events): ?><p class="meta">Keine Ereignisse für diese Verbindung.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Zeit</th><th>Ereignis</th><th>Ergebnis</th><th>Grund</th></tr></thead>
  <tbody><?php foreach ($events as $e): ?>
    <tr><td><?= V::e(V::dateTime($e['at_utc'])) ?></td><td><?= V::e($e['type']) ?></td><td><?= V::e($e['outcome']) ?></td><td><?= V::e((string) $e['detail']) ?></td></tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
</section>
