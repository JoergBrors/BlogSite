<?php
use BlogSite\Editorial\EncryptionPolicy as E;
use BlogSite\View as V;
?>
<h1>Verschlüsselung</h1>
<?= V::render('_admin-nav', ['active' => 'verschluesselung']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="lead">Ein globaler Schalter und je Methode eine Abweichung. Standard ist <strong>Verschlüsselung an</strong>: Der Server sieht keine privaten Inhalte. Ist sie aus, liegen Entwürfe und Ergebnisse im Klartext in der Datenbank des Servers.</p>
<form method="post" action="/admin/verschluesselung" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <fieldset>
    <legend>Globaler Schalter</legend>
    <label><input type="radio" name="global" value="on"<?= $policy['global'] === 'on' ? ' checked' : '' ?>> Verschlüsselung an (empfohlen)</label><br>
    <label><input type="radio" name="global" value="off"<?= $policy['global'] === 'off' ? ' checked' : '' ?>> Verschlüsselung aus – alle Methoden mit „Standard“ arbeiten im Klartext</label>
    <?php if ($policy['global'] !== 'off'): ?><p><label class="mc-check"><input type="checkbox" name="confirm_off" value="1"> Ich bestätige: Beim Ausschalten dürfen Inhalte unverschlüsselt auf dem Server liegen.</label></p><?php endif; ?>
  </fieldset>
  <h2>Einzelne Methoden</h2>
  <p class="meta">„Standard“ folgt dem globalen Schalter. „Gesperrt“ schaltet die Methode ganz ab.</p>
  <div class="table-scroll"><table class="checks"><thead><tr><th>Methode</th><th>Einstellung</th></tr></thead><tbody>
  <?php foreach (E::METHODS as $key => [$label, $help]): ?>
    <tr><td><label for="m-<?= V::e($key) ?>"><?= V::e($label) ?></label><br><span class="meta"><?= V::e($help) ?></span></td>
      <td><select class="field" id="m-<?= V::e($key) ?>" name="m[<?= V::e($key) ?>]"><?php foreach (E::MODES as $v => $l): ?><option value="<?= V::e($v) ?>"<?= $policy[$key] === $v ? ' selected' : '' ?>><?= V::e($l) ?></option><?php endforeach; ?></select></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <p><button class="btn btn-primary" type="submit">Speichern</button></p>
</form>
<p class="meta">Agenten und Zeitpläne verschlüsseln ihre Ergebnisse weiterhin mit den Empfängerschlüsseln; Klartext gilt hier nur für Aufträge öffentlicher MCP-Clients (ADR-CONNECT-013/015).</p>
