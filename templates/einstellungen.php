<?php
use BlogSite\Admin\Settings;
use BlogSite\View as V;

$byGroup = [];
foreach (Settings::FIELDS as $k => $f) {
    $byGroup[$f[0]][$k] = $f;
}
?>
<h1>Einstellungen</h1>
<?= V::render('_admin-nav', ['active' => 'einstellungen']) ?>
<p class="lead">Hier änderst du, was bisher nur im Setup möglich war. Geheimnisse werden nie angezeigt (leeres Feld = unverändert). Änderungen werden geprüft, in <code>config/.env</code> gespeichert und im Audit nur mit Schlüsselnamen protokolliert.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$writable): ?><p class="notice" role="alert">config/.env ist für den Webserver nicht beschreibbar – Änderungen sind hier nicht möglich.</p><?php endif; ?>
<?php if ($shadowed): ?><p class="notice" role="status">Diese Werte stehen auch in <code>config/.env.local</code> und überschreiben die hier gespeicherten: <?= V::e(implode(', ', $shadowed)) ?>.</p><?php endif; ?>
<form method="post" action="/admin/einstellungen" class="stack" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <?php foreach (Settings::GROUPS as $g => $title): ?>
    <fieldset>
      <legend><h2 style="margin:0"><?= V::e($title) ?></h2></legend>
      <?php foreach ($byGroup[$g] ?? [] as $k => [, $label, $type, $help]): $id = 'f-' . strtolower($k); $base = explode(':', $type)[0]; ?>
        <?php if ($base === 'bool'): ?>
          <p><label><input type="checkbox" name="<?= V::e($k) ?>" value="1"<?= ($values[$k] ?? '') === '1' ? ' checked' : '' ?>> <?= V::e($label) ?></label>
            <?php if ($help): ?><br><span class="meta"><?= V::e($help) ?></span><?php endif; ?></p>
        <?php elseif ($base === 'enum'): ?>
          <p><label for="<?= $id ?>"><?= V::e($label) ?></label><br><select class="field" id="<?= $id ?>" name="<?= V::e($k) ?>">
            <?php foreach (explode(',', explode(':', $type)[1]) as $o): ?><option value="<?= V::e($o) ?>"<?= ($values[$k] ?? '') === $o ? ' selected' : '' ?>><?= V::e($o) ?></option><?php endforeach; ?></select>
            <?php if ($help): ?><br><span class="meta"><?= V::e($help) ?></span><?php endif; ?></p>
        <?php elseif ($base === 'secret'): ?>
          <p><label for="<?= $id ?>"><?= V::e($label) ?></label> <span class="meta">(<?= !empty($secretSet[$k]) ? 'gesetzt' : 'nicht gesetzt' ?>)</span><br>
            <input class="field" id="<?= $id ?>" name="<?= V::e($k) ?>" type="password" autocomplete="new-password" size="30" placeholder="unverändert">
            <?php if ($help): ?><br><span class="meta"><?= V::e($help) ?></span><?php endif; ?></p>
        <?php else: ?>
          <p><label for="<?= $id ?>"><?= V::e($label) ?></label><br>
            <input class="field" id="<?= $id ?>" name="<?= V::e($k) ?>" value="<?= V::e($values[$k] ?? '') ?>" size="44"<?= $base === 'int' || $base === 'int-opt' ? ' inputmode="numeric"' : '' ?>>
            <?php if ($help): ?><br><span class="meta"><?= V::e($help) ?></span><?php endif; ?></p>
        <?php endif; ?>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>
  <p><label><input type="checkbox" name="confirm_risky" value="1"> Ich bestätige: Änderungen an Basis-URL oder Entra-Werten können die Anmeldung sperren; ich kann sie notfalls per SFTP in <code>config/.env</code> zurücksetzen.</label></p>
  <button class="btn btn-primary" type="submit"<?= $writable ? '' : ' disabled' ?>>Speichern</button>
</form>
<h2>Zertifikate</h2>
<p class="meta">Nur das öffentliche Zertifikat (.cer) ist herunterladbar – zum Hochladen in Entra. Der private Schlüssel wird nie angezeigt oder ausgeliefert.</p>
<table class="checks"><thead><tr><th>Zertifikat</th><th>Fingerabdruck (SHA-1)</th><th>Gültig bis</th><th></th></tr></thead><tbody>
<?php foreach ($certs as $c): $n = $c['key'] === 'mail' ? 'Mailversand-App' : 'Anmelde-App'; ?>
  <tr><th scope="row"><?= V::e($n) ?></th>
  <?php if ($c['info']): ?><td><code><?= V::e(implode(' ', str_split($c['info']['sha1'], 4))) ?></code></td><td><?= V::e(gmdate('d.m.Y', $c['info']['validTo'])) ?></td><td><a class="btn" href="/admin/zertifikate/<?= V::e($c['key']) ?>.cer" download>.cer herunterladen</a></td>
  <?php else: ?><td colspan="3" class="meta">nicht konfiguriert oder Datei nicht lesbar</td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table>

<h2>Testmail</h2>
<p class="meta">Sendet eine Nachricht ohne Inhalte an das gespeicherte Teampostfach – zuerst Einstellungen speichern.</p>
<form method="post" action="/admin/einstellungen/testmail"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Testmail senden</button></form>
<p class="meta">Nicht hier änderbar: Entra-Zertifikat und -Schlüssel (Rotation per <code>tools/rotate-cert.php</code>), Anwendungsgeheimnis und age-Empfänger.</p>
<p><a href="/admin">← Administration</a></p>
