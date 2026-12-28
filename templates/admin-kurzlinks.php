<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $keys */
?>
<h1>Kurz-URL</h1>
<?= V::render('_admin-nav', ['active' => 'kurzlinks']) ?>
<p class="lead">Kurzadressen wie <code><?= V::e($base) ?>/au38we8f</code>. Die Seite selbst nutzt dieselbe Schnittstelle wie externe Systeme; der Dienst ist austauschbar (<code>SHORTLINK_PROVIDER</code>: <code>local</code>, <code>http</code>, <code>off</code>; aktuell <strong><?= V::e($provider) ?></strong>). Beschreibung der API: <code>docs/API-SHORTLINKS.md</code>.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newKey)): ?><p class="notice" role="alert">Neuer API-Schlüssel (nur jetzt sichtbar, bitte sicher ablegen): <code><?= V::e($newKey) ?></code></p><?php endif; ?>
<h2>API-Schlüssel anlegen</h2>
<form method="post" action="/admin/kurzlinks" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Bezeichnung (wer nutzt den Schlüssel?) <input class="field" name="label" maxlength="80" required></label></p>
  <p><label>Höchstens neue Links pro Tag <input class="field" type="number" name="max_per_day" min="1" max="5000" value="200"></label></p>
  <p><button class="btn btn-primary" type="submit">Schlüssel anlegen</button></p>
</form>
<h2>Schlüssel</h2>
<?php if (!$keys): ?><p class="meta">Noch keine Schlüssel.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Bezeichnung</th><th>Links</th><th>Limit/Tag</th><th>Zuletzt genutzt</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($keys as $k): ?>
  <tr><td><?= V::e($k['label']) ?></td><td><?= (int) $k['links'] ?></td><td><?= (int) $k['max_per_day'] ?></td><td><?= $k['last_used_at'] ? V::e(V::dateTime($k['last_used_at'])) : '–' ?></td>
    <td><?= $k['revoked_at'] ? 'widerrufen' : 'aktiv' ?></td>
    <td><?php if (!$k['revoked_at']): ?><form method="post" action="/admin/kurzlinks/<?= (int) $k['id'] ?>/widerrufen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Widerrufen</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
