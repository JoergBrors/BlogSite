<?php
use BlogSite\Connect\ConfigService as CS;
use BlogSite\View as V;
?>
<h1>KI-Provider</h1>
<?= V::render('_admin-nav', ['active' => 'provider']) ?>
<p class="lead">Ein Providerprofil beschreibt Anbieter, Modell, erlaubte Endpunkte und ein Kostenlimit. Den Schlüssel enthält es nie: Es nennt nur eine Referenz, unter der du den Schlüssel lokal an der Runtime hinterlegst (Umgebungsvariable <code>BLOGSITE_SECRET_&lt;REFERENZ&gt;</code> oder Docker-Secret). BlogSite kann ihn weder speichern noch lesen.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<h2>Profil anlegen oder ändern</h2>
<form method="post" action="/admin/provider" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="40" required pattern="[a-z0-9][a-z0-9\-]{1,39}"></label></p>
  <p><label>Anbieter <select class="field" name="provider"><?php foreach (CS::PROVIDERS as $p): ?><option><?= V::e($p) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Modell (optional) <input class="field" name="model" maxlength="80"></label></p>
  <p><label>Erlaubte Endpunkte (https, einer je Zeile; leer = Standard des Anbieters)<br><textarea class="field" name="endpoints" rows="2"></textarea></label></p>
  <p><label>Secret-Referenz (nur ein Name, nie der Schlüssel) <input class="field" name="secret_ref" maxlength="64" pattern="([A-Z][A-Z0-9_]{2,63}|[a-z0-9][a-z0-9_\-]{1,23})" placeholder="z. B. GOOGLE_API_KEY"></label></p>
  <p><label>Kostenlimit je Lauf (EUR) <input class="field" name="max_cost" type="number" step="0.01" min="0"></label></p>
  <p><button class="btn btn-primary" type="submit">Speichern</button></p>
</form>
<h2>Profile</h2>
<?php if (!$items): ?><p class="meta">Noch keine Profile.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Name</th><th>Anbieter</th><th>Modell</th><th>Secret-Referenz</th><th>Limit</th><th>Status</th></tr></thead><tbody>
<?php foreach ($items as $p): ?><tr>
  <td><strong><?= V::e($p['name']) ?></strong><br><span class="meta"><?= V::e(implode(', ', (array) json_decode((string) $p['endpoints'], true))) ?></span></td>
  <td><?= V::e($p['provider']) ?></td><td><?= V::e((string) $p['model']) ?: '–' ?></td><td><code><?= V::e((string) $p['secret_ref']) ?: '–' ?></code></td>
  <td><?= $p['max_cost_eur'] === null ? '–' : V::e(number_format((float) $p['max_cost_eur'], 2, ',', '.')) . ' €' ?></td>
  <td><form method="post" action="/admin/provider/<?= V::e($p['name']) ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= (int) $p['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $p['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form></td>
</tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
