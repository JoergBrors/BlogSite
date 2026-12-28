<?php
use BlogSite\View as V;

/** @var list<array<string,mixed>> $keys */
?>
<h1>Kurz-URL</h1>
<?= V::render('_admin-nav', ['active' => 'kurzlinks']) ?>
<p class="lead">Kurzadressen wie <code><?= V::e($base) ?>/au38we8f</code>. Die Seite selbst nutzt dieselbe Schnittstelle wie externe Systeme; der Dienst ist austauschbar (<code>SHORTLINK_PROVIDER</code>: <code>local</code>, <code>http</code>, <code>off</code>; aktuell <strong><?= V::e($provider) ?></strong>). Beschreibung der API: <a href="/support/kurz-url-api">Hilfe → Kurz-URL-API</a>.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($newKey)): ?><p class="notice" role="alert">Neuer API-Schlüssel (nur jetzt sichtbar, bitte sicher ablegen): <code><?= V::e($newKey) ?></code></p><?php endif; ?>
<?php if (!empty($newLink)): ?><p class="notice" role="status">Dein Kurzlink: <code><?= V::e($newLink) ?></code> <a href="<?= V::e($newLink) ?>" target="_blank" rel="noopener">Öffnen</a></p><?php endif; ?>
<h2>Kurzlink erstellen</h2>
<form method="post" action="/admin/kurzlinks/erstellen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Ziel-Adresse (https) <input class="field" type="url" name="url" maxlength="2000" required placeholder="https://…"></label></p>
  <p><label>Eigener Code (optional, genau 8 Zeichen a–z/0–9 mit mindestens einer Ziffer) <input class="field" name="code" maxlength="8" pattern="(?=[a-z]*[0-9])[a-z0-9]{8}" autocomplete="off"></label></p>
  <p><label>Gültig bis (optional) <input class="field" type="date" name="expires"></label></p>
  <p><button class="btn btn-primary" type="submit">Kurzlink erstellen</button></p>
</form>
<?php if (!empty($links)): ?>
<h3>Zuletzt erstellt (interner Dienst)</h3>
<div class="table-scroll"><table class="checks"><thead><tr><th>Kurzadresse</th><th>Ziel</th><th>Treffer</th><th>Gültig bis</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($links as $l): ?>
  <tr><td><code><?= V::e($base . '/' . $l['code']) ?></code></td><td><?= V::e(mb_strimwidth((string) $l['target'], 0, 60, '…')) ?></td><td><?= (int) $l['hits'] ?></td><td><?= $l['expires_at'] ? V::e(V::dateTime($l['expires_at'])) : '–' ?></td><td><?= (int) $l['active'] === 1 ? 'aktiv' : 'deaktiviert' ?></td>
    <td><?php if ((int) $l['active'] === 1): ?><form method="post" action="/admin/kurzlinks/<?= V::e($l['code']) ?>/deaktivieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Deaktivieren</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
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
