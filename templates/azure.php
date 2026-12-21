<?php
use BlogSite\View as V;
?>
<h1>Azure und Verarbeitungsgruppen</h1>
<?= V::render('_admin-nav', ['active' => 'azure']) ?>
<p class="lead">Aufträge laufen über Azure Queue Storage: BlogSite darf nur senden, jede Runtime holt mit einer eigenen Identität und einem lokal erzeugten Zertifikat ab. Hier liegen nur Bezeichner – keine Schlüssel, kein Shared Key. BlogSite legt in Azure nichts an; die nötigen Schritte stehen unten zum Kopieren.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<h2>Azure-Verbindung</h2>
<form method="post" action="/admin/azure/verbindung" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}"></label></p>
  <p><label>Mandanten-ID (Tenant, GUID) <input class="field" name="tenant" required pattern="[0-9a-fA-F\-]{36}"></label></p>
  <p><label>Abonnement-ID (optional) <input class="field" name="subscription" pattern="[0-9a-fA-F\-]{36}"></label></p>
  <p><label>Ressourcengruppe (optional) <input class="field" name="rg" maxlength="90"></label></p>
  <p><label>Speicherkonto (3–24 Kleinbuchstaben/Ziffern) <input class="field" name="account" required pattern="[a-z0-9]{3,24}"></label></p>
  <p><label>Client-ID der BlogSite-Sender-App (optional, GUID) <input class="field" name="client" pattern="[0-9a-fA-F\-]{36}"></label></p>
  <p><button class="btn btn-primary" type="submit">Speichern</button></p>
</form>
<?php if ($items): ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Name</th><th>Speicherkonto</th><th>Tenant</th><th></th></tr></thead><tbody>
<?php foreach ($items as $a): ?><tr><td><strong><?= V::e($a['name']) ?></strong></td><td><code><?= V::e($a['storage_account']) ?></code></td><td><code><?= V::e($a['tenant_id']) ?></code></td>
  <td><a class="btn" href="/admin/azure?id=<?= (int) $a['id'] ?>">Einrichten</a>
  <form method="post" action="/admin/azure/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $a['id'] ?>"><button class="btn" type="submit">Entfernen</button></form></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>

<?php if ($sel > 0): ?>
<h2>Runtime-Identitäten</h2>
<p class="meta">Jede Runtime braucht einen eigenen Service Principal. Das Zertifikat erzeugt die Runtime lokal; sie meldet nur Fingerabdruck und Ablauf.</p>
<form method="post" action="/admin/azure/identitaet" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="azure" value="<?= (int) $sel ?>">
  <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label>
     <label>Client-ID der Runtime-App <input class="field" name="client" pattern="[0-9a-fA-F\-]{36}"></label> <button class="btn" type="submit">Speichern</button>
     <button class="btn" type="submit" name="cert" value="1" formnovalidate>Zertifikat von der Runtime erzeugen lassen</button></p>
</form>
<?php if ($identities): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Runtime</th><th>Client-ID</th><th>Zertifikat</th><th>Status</th></tr></thead><tbody>
<?php foreach ($identities as $i): ?><tr><td><?= V::e($i['runtime']) ?></td><td><code><?= V::e((string) $i['client_id']) ?: '–' ?></code></td>
  <td><?= $i['cert_thumbprint'] ? '<code>' . V::e(substr((string) $i['cert_thumbprint'], 0, 16)) . '…</code> bis ' . V::e((string) $i['cert_not_after']) : '–' ?></td><td><?= V::e($i['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>

<h2>Einrichtung in Azure (Checkliste und Befehle)</h2>
<?php if (!$steps): ?><p class="meta">Lege unten eine Verarbeitungsgruppe mit Queue für diese Verbindung an, dann erscheinen die Befehle.</p><?php else: ?>
<ol><?php foreach ($steps as $s): ?><li><strong><?= V::e($s['title']) ?></strong> – <?= V::e($s['why']) ?><pre><code><?= V::e($s['cli']) ?></code></pre></li><?php endforeach; ?></ol>
<p class="meta">Platzhalter in spitzen Klammern ersetzt du selbst. BlogSite führt diese Befehle nie aus.</p>
<?php endif; ?>
<h3>BlogSite-Zertifikat (Sender)</h3>
<?php if ($cert && $cert['info']): ?><p class="meta">Aktiv, gültig bis <?= V::e(date('d.m.Y', (int) ($cert['info']['validTo'] ?? 0))) ?>. <a href="/admin/zertifikate/azure.cer">Öffentliches Zertifikat (.cer) herunterladen</a> und in der Sender-App hochladen.</p>
<?php else: ?><p class="meta">Noch kein Zertifikat. Unter <a href="/admin/einstellungen">Einstellungen → Zertifikate</a> „Azure-Queue-App“ erzeugen; der private Schlüssel bleibt auf dem Server.</p><?php endif; ?>
<?php endif; ?>

<h2>Verarbeitungsgruppen</h2>
<p class="meta">Eine Gruppe verbindet Runtimes mit einer Queue. Neue Queue nur bei anderer Sicherheitsgrenze.</p>
<form method="post" action="/admin/azure/gruppe" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}"></label>
     <label>Queue <input class="field" name="queue" maxlength="63" pattern="[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]"></label>
     <label>Azure-Verbindung <select class="field" name="azure"><option value="">–</option><?php foreach ($items as $a): ?><option value="<?= (int) $a['id'] ?>"<?= (int) $a['id'] === $sel ? ' selected' : '' ?>><?= V::e($a['name']) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Beschreibung <input class="field" name="description" maxlength="200"></label> <button class="btn btn-primary" type="submit">Gruppe speichern</button></p>
</form>
<?php if ($groups): ?><div class="table-scroll"><table class="checks"><thead><tr><th>Gruppe</th><th>Queue</th><th>Runtimes</th><th>Mitglied ändern</th></tr></thead><tbody>
<?php foreach ($groups as $g): ?><tr><td><strong><?= V::e($g['name']) ?></strong><br><span class="meta"><?= V::e((string) $g['description']) ?></span></td>
  <td><?= $g['queue_name'] ? '<code>' . V::e($g['queue_name']) . '</code> @ ' . V::e((string) $g['azure']) : '–' ?></td><td><?= V::e((string) $g['runtimes']) ?: '–' ?></td>
  <td><form method="post" action="/admin/azure/mitglied" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
    <select class="field" name="connection"><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select>
    <select class="field" name="on"><option value="1">aufnehmen</option><option value="0">entfernen</option></select> <button class="btn" type="submit">OK</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
