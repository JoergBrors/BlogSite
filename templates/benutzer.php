<?php
use BlogSite\View as V;
?>
<h1>Benutzerübersicht</h1>
<?= V::render('_admin-nav', ['active' => 'benutzer']) ?>
<p class="lead">Schnappschuss aus tatsächlichen Anmeldungen: pseudonyme Kennung und die Rollen der letzten Anmeldung. Namen und E-Mail-Adressen speichert dieser Server nicht. <strong>Rollen werden ausschließlich in Microsoft Entra ID vergeben und entzogen</strong>; eine Änderung wirkt hier erst nach der nächsten Anmeldung der Person.</p>
<form method="get" action="/admin/benutzer" class="inline-form">
  <label>Rolle <select class="field" name="rolle"><option value="">alle</option><?php foreach ($roles as $r): ?><option<?= $role === $r ? ' selected' : '' ?>><?= V::e($r) ?></option><?php endforeach; ?></select></label>
  <button class="btn btn-primary" type="submit">Filtern</button> <a class="btn" href="/admin/benutzer">Zurücksetzen</a>
</form>
<?php if (!$users): ?><p class="meta">Keine Benutzer für diesen Filter.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Benutzer">
<table class="checks">
  <thead><tr><th>Kennung</th><th>Rollen</th><th>Erste Anmeldung</th><th>Letzte Anmeldung</th><th>Anmeldungen</th><th>Hinweise</th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr><td><code><?= V::e($u['oid']) ?></code></td>
      <td><?= $u['roles'] ? V::e(implode(', ', array_map(static fn($r) => preg_replace('/^BlogSite\./', '', $r), $u['roles']))) : '–' ?></td>
      <td><?= V::e(V::dateTime($u['first_seen'])) ?></td><td><?= V::e(V::dateTime($u['last_login'])) ?></td><td><?= (int) $u['logins'] ?></td>
      <td><?php if ($u['conflict']): ?><span class="notice" role="alert">Erstellen und Prüfen/Veröffentlichen in einer Person (Vier-Augen-Prinzip prüfen)</span><?php endif; ?>
          <?php if ($u['stale']): ?><span class="meta">seit über 90 Tagen nicht angemeldet – Rollen in Entra prüfen</span><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<p><a href="/admin">← Administration</a></p>
