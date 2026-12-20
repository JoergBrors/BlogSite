<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $users @var list<array<string,mixed>> $runtimes @var list<string> $roles */
$names = ['runtime_admin' => 'Runtime Administrator', 'workload_admin' => 'Workload Administrator', 'operator' => 'Operator', 'provider_admin' => 'Provider Administrator', 'mcp_admin' => 'MCP Administrator', 'security_admin' => 'Security Administrator', 'auditor' => 'Auditor', 'viewer' => 'Viewer'];
$status = ['invited' => ['Eingeladen', 'warn'], 'active' => ['Aktiv', 'ok'], 'locked' => ['Gesperrt', 'bad']];
echo V::render('_admin-nav', ['active' => 'agentbenutzer']);
$fm = static fn(string $url, int $uid, string $csrf, string $label, string $verb, string $cls = 'mc-btn', string $confirm = ''): string =>
    '<form method="post" action="/admin/agent-benutzer/' . $uid . '/' . $verb . '" class="inline"><input type="hidden" name="csrf" value="' . V::e($csrf) . '"><button class="' . $cls . '" type="submit">' . V::e($label) . '</button></form>';
?>
<div class="mc-top"><div class="mc-crumbs"><a href="/admin">Management Center</a> / Sicherheit / Agent-Benutzer</div></div>
<h1>Agent-Benutzer</h1>
<p class="mc-help">Diese Konten melden sich an der lokalen Agent-Oberfläche an (Passwort und E-Mail-Sicherheitscode) – ohne Microsoft Entra ID. Passwörter und Hashes werden nie an Agenten verteilt.</p>
<?php if (!empty($message)): ?><p class="mc-alert <?= $ok ? 'ok' : 'bad' ?>" role="<?= $ok ? 'status' : 'alert' ?>"><span class="t"><?= V::e($message) ?></span></p><?php endif; ?>
<?php if (!$mailReady): ?><p class="mc-alert" role="alert"><span class="t">Maildienst nicht bereit:</span> Es ist kein autorisierter brors.net-Absender (SECURITY_MAIL_FROM) eingerichtet. Einladungen und Anmeldecodes können nicht gesendet werden.</p><?php endif; ?>

<div class="mc-card">
<h2>Benutzer einladen</h2>
<form method="post" action="/admin/agent-benutzer" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="mc-grid two">
    <p><label>Name<br><input class="field" name="name" required maxlength="80"></label></p>
    <p><label>E-Mail-Adresse<br><input class="field" type="email" name="email" required maxlength="190"></label></p>
    <p><label>Sprache der Nachrichten<br><select class="field" name="lang"><option value="de">Deutsch</option><option value="en">English</option></select></label></p>
  </div>
  <fieldset><legend>Runtimes und Rollen (leer lassen = kein Zugriff)</legend>
  <?php if (!$runtimes): ?><p class="mc-help">Noch keine Runtime gekoppelt.</p><?php endif; ?>
  <?php foreach ($runtimes as $r): ?>
    <p><label><?= V::e($r['name']) ?> <select class="field" name="rt[<?= (int) $r['id'] ?>]"><option value="">– kein Zugriff –</option><?php foreach ($roles as $ro): ?><option value="<?= V::e($ro) ?>"><?= V::e($names[$ro]) ?></option><?php endforeach; ?></select></label></p>
  <?php endforeach; ?>
  </fieldset>
  <p><button class="mc-btn primary" type="submit">Einladung senden</button> <span class="mc-help">Der Benutzer vergibt sein Passwort selbst; es wird nie ein Passwort erzeugt oder verschickt.</span></p>
</form>
</div>

<h2>Konten</h2>
<?php if (!$users): ?><div class="mc-empty">Noch keine Agent-Benutzer.</div><?php else: ?>
<div class="mc-scroll"><table class="mc-table">
  <thead><tr><th>Name</th><th>E-Mail</th><th>Status</th><th>Runtimes und Rollen</th><th>Letzte Anmeldung</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): [$sl, $sc] = $status[$u['status']]; $uid = (int) $u['id']; ?>
    <tr>
      <td><strong><?= V::e($u['display_name']) ?></strong></td>
      <td><?= V::e($u['email']) ?></td>
      <td><span class="mc-status <?= $sc ?>"><?= V::e($sl) ?></span></td>
      <td><?php foreach ($u['runtimes'] as $a): ?>
        <form method="post" action="/admin/agent-benutzer/<?= $uid ?>/abziehen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="connection" value="<?= (int) $a['connection_id'] ?>"><?= V::e($a['name']) ?>: <?= V::e($names[$a['role']] ?? $a['role']) ?> <button class="mc-btn" type="submit" aria-label="Zuordnung zu <?= V::e($a['name']) ?> entziehen">Entziehen</button></form><br>
      <?php endforeach; if (!$u['runtimes']): ?><span class="mc-help">keine</span><?php endif; ?>
        <form method="post" action="/admin/agent-benutzer/<?= $uid ?>/zuordnen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
          <select class="field" name="connection" aria-label="Runtime"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select>
          <select class="field" name="role" aria-label="Rolle"><?php foreach ($roles as $ro): ?><option value="<?= V::e($ro) ?>"><?= V::e($names[$ro]) ?></option><?php endforeach; ?></select>
          <button class="mc-btn" type="submit">Zuordnen</button></form></td>
      <td><?= $u['last_login_at'] ? V::e(V::dateTime($u['last_login_at'])) : '–' ?></td>
      <td>
        <?= $u['status'] === 'locked' ? $fm('', $uid, $csrf, 'Entsperren', 'entsperren') : $fm('', $uid, $csrf, 'Sperren', 'sperren') ?>
        <?= $fm('', $uid, $csrf, $u['status'] === 'invited' ? 'Einladung erneut senden' : 'Passwort zurücksetzen', 'einladung') ?>
        <?= $fm('', $uid, $csrf, 'Sitzungen beenden', 'sitzungen') ?>
        <?= $fm('', $uid, $csrf, 'Entfernen', 'entfernen') ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<h2>Rollen</h2>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Rolle</th><th>Darf an der Runtime</th></tr></thead><tbody>
<?php foreach (['runtime_admin' => 'Runtime verwalten (alles)', 'workload_admin' => 'Komponenten konfigurieren, soweit lokal erlaubt, und Läufe steuern', 'operator' => 'Läufe starten, pausieren, abbrechen und überwachen', 'provider_admin' => 'Lokale Provider-Secrets verwalten', 'mcp_admin' => 'MCP-Server und -Tools verwalten', 'security_admin' => 'Lokale Sicherheit, Freigaben und Audit', 'auditor' => 'Audit und Historie lesen', 'viewer' => 'Dashboard und Status lesen'] as $k => $d): ?>
<tr><td><?= V::e($names[$k]) ?></td><td><?= V::e($d) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
