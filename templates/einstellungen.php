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
<nav class="set-jump" aria-label="Bereiche der Einstellungen">
  <?php foreach (Settings::GROUPS as $g => $title): if (empty($byGroup[$g])) { continue; } ?><a class="chip" href="#grp-<?= V::e($g) ?>"><?= V::e($title) ?></a><?php endforeach; ?>
</nav>
<form method="post" action="/admin/einstellungen" class="set-form" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <div class="set-grid">
  <?php foreach (Settings::GROUPS as $g => $title): if (empty($byGroup[$g])) { continue; } ?>
    <section class="set-card" id="grp-<?= V::e($g) ?>" aria-labelledby="h-<?= V::e($g) ?>">
      <h2 id="h-<?= V::e($g) ?>"><?= V::e($title) ?></h2>
      <?php if (!empty(Settings::GROUP_HELP[$g])): ?><p class="meta set-intro"><?= V::e(Settings::GROUP_HELP[$g]) ?></p><?php endif; ?>
      <?php foreach ($byGroup[$g] as $k => [, $label, $type, $help]): $id = 'f-' . strtolower($k); $base = explode(':', $type)[0]; $hid = $id . '-h'; ?>
        <?php if ($base === 'bool'): ?>
          <div class="set-row set-row-toggle">
            <label class="set-switch" for="<?= $id ?>"><input type="checkbox" id="<?= $id ?>" name="<?= V::e($k) ?>" value="1"<?= ($values[$k] ?? '') === '1' ? ' checked' : '' ?><?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>><span class="set-switch-text"><?= V::e($label) ?></span></label>
            <?php if ($help): ?><p class="meta" id="<?= $hid ?>"><?= V::e($help) ?></p><?php endif; ?>
          </div>
        <?php elseif ($base === 'multi'): $opts = explode(',', explode(':', $type)[1]); $cur = (string) ($values[$k] ?? ''); $sel = $cur === '' ? $opts : ($cur === 'none' ? [] : explode(',', $cur)); ?>
          <fieldset class="set-row set-multi"<?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>>
            <legend><?= V::e($label) ?></legend>
            <input type="hidden" name="<?= V::e($k) ?>__sent" value="1">
            <div class="set-checks">
              <?php foreach ($opts as $o): ?><label class="set-check"><input type="checkbox" name="<?= V::e($k) ?>[]" value="<?= V::e($o) ?>"<?= in_array($o, $sel, true) ? ' checked' : '' ?>><span><?= V::e(Settings::OPTION_LABELS[$k][$o] ?? $o) ?></span></label><?php endforeach; ?>
            </div>
            <?php if ($help): ?><p class="meta" id="<?= $hid ?>"><?= V::e($help) ?></p><?php endif; ?>
          </fieldset>
        <?php else: ?>
          <div class="set-row">
            <label for="<?= $id ?>"><?= V::e($label) ?><?php if ($base === 'secret'): ?> <span class="set-state"><?= !empty($secretSet[$k]) ? 'gesetzt' : 'nicht gesetzt' ?></span><?php endif; ?></label>
            <?php if ($base === 'enum'): ?>
              <select class="field" id="<?= $id ?>" name="<?= V::e($k) ?>"<?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>>
                <?php foreach (explode(',', explode(':', $type)[1]) as $o): ?><option value="<?= V::e($o) ?>"<?= ($values[$k] ?? '') === $o ? ' selected' : '' ?>><?= V::e($o) ?></option><?php endforeach; ?></select>
            <?php elseif ($base === 'secret'): ?>
              <input class="field" id="<?= $id ?>" name="<?= V::e($k) ?>" type="password" autocomplete="new-password" placeholder="unverändert"<?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>>
            <?php elseif (($base === 'int' || $base === 'int-opt') && isset(Settings::RANGES[$k])): [$lo, $hi] = Settings::RANGES[$k]; ?>
              <input class="field set-num" id="<?= $id ?>" name="<?= V::e($k) ?>" type="number" inputmode="numeric" min="<?= $lo ?>" max="<?= $hi ?>" step="1" value="<?= V::e($values[$k] ?? '') ?>"<?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>>
              <span class="meta">Erlaubt: <?= $lo ?>–<?= $hi ?></span>
            <?php else: ?>
              <input class="field" id="<?= $id ?>" name="<?= V::e($k) ?>" value="<?= V::e($values[$k] ?? '') ?>"<?= $base === 'int' || $base === 'int-opt' ? ' inputmode="numeric"' : '' ?><?= $help ? ' aria-describedby="' . $hid . '"' : '' ?>>
            <?php endif; ?>
            <?php if ($help): ?><p class="meta" id="<?= $hid ?>"><?= V::e($help) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>
  </div>
  <div class="set-bar">
    <label class="set-check"><input type="checkbox" name="confirm_risky" value="1"><span>Ich bestätige: Änderungen an Basis-URL oder Entra-Werten können die Anmeldung sperren; ich kann sie notfalls per SFTP in <code>config/.env</code> zurücksetzen.</span></label>
    <button class="btn btn-primary" type="submit"<?= $writable ? '' : ' disabled' ?>>Speichern</button>
  </div>
</form>
<h2>Zertifikate</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Zertifikate erzeugst und erneuerst du hier (RSA 3072, 12 Monate, wie im Setup). Der private Schlüssel bleibt auf dem Server; nur das öffentliche Zertifikat (.cer) ist herunterladbar – zum Hochladen in Entra. Erneuern ohne Aussperren: neues erzeugen → .cer in Entra hochladen → aktivieren → altes entfernen.</p></div></details>
<p class="meta">Ablage: <code>config/certs/</code> (außerhalb des öffentlichen Ordners). Zugriffssperre <code>.htaccess</code>: config/ <?= !empty($guard['config']) ? 'vorhanden' : '<strong>FEHLT</strong>' ?>, config/certs/ <?= !empty($guard['certs']) ? 'vorhanden' : ($certDir ? '<strong>FEHLT</strong>' : 'Ordner wird beim Erzeugen angelegt') ?>.</p>
<?php foreach ($certs as $c): $n = ['mail' => 'Mailversand-App', 'azure' => 'Azure-Queue-App (Sender)'][$c['key']] ?? 'Anmelde-App'; $k = V::e($c['key']); ?>
  <h3><?= V::e($n) ?></h3>
  <table class="checks"><tbody>
    <tr><th scope="row">Aktiv</th>
      <?php if ($c['info']): ?><td><code><?= V::e(implode(' ', str_split($c['info']['sha1'], 4))) ?></code> · gültig bis <?= V::e(gmdate('d.m.Y', $c['info']['validTo'])) ?></td>
        <td><a class="btn" href="/admin/zertifikate/<?= $k ?>.cer" download>.cer herunterladen</a></td>
      <?php else: ?><td class="meta">noch keines vorhanden</td><td></td><?php endif; ?></tr>
    <?php if ($c['next']): ?>
    <tr><th scope="row">Neu (bereit)</th><td><code><?= V::e(implode(' ', str_split($c['next']['sha1'], 4))) ?></code> · gültig bis <?= V::e(gmdate('d.m.Y', $c['next']['validTo'])) ?></td>
      <td><a class="btn" href="/admin/zertifikate/<?= $k ?>-neu.cer" download>Neues .cer herunterladen</a></td></tr>
    <?php endif; ?>
  </tbody></table>
  <div class="actions set-actions">
    <form method="post" action="/admin/zertifikate/<?= $k ?>/erzeugen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit"><?= $c['info'] ? ($c['next'] ? 'Noch ein neues erzeugen' : 'Erneuern (neues Zertifikat erzeugen)') : 'Zertifikat erzeugen' ?></button></form>
    <?php if ($c['next']): ?>
    <form method="post" action="/admin/zertifikate/<?= $k ?>/aktivieren"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
      <label><input type="checkbox" name="confirm" value="1"> Neues Zertifikat ist in Entra hochgeladen</label> <button class="btn btn-primary" type="submit">Neues aktivieren</button></form>
    <form method="post" action="/admin/zertifikate/<?= $k ?>/verwerfen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Neues verwerfen</button></form>
    <?php endif; ?>
    <form method="post" action="/admin/zertifikate/<?= $k ?>/bereinigen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Alte Dateien entfernen</button></form>
  </div>
<?php endforeach; ?>

<h2>OAuth-Anmeldung für den Mailversand</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Alternative zum Zertifikats-Versand: Du meldest dich einmal mit Microsoft an, BlogSite speichert ein <strong>Refresh-Token</strong> in <code>config/.env</code> (wie die Datenbankzugangsdaten, nie angezeigt) und holt sich daraus bei jedem Versand ein kurzlebiges Access-Token. Versand als angemeldeter Benutzer (Versandweg <code>graph_oauth</code>). Das Refresh-Token verfällt nach etwa 90 Tagen ohne Nutzung bzw. bei Kennwortänderung/Widerruf – dann erneut anmelden.</p></div></details>
<p>Status: <?= $oauth['connected'] ? '<strong>verbunden</strong>' . ($oauth['account'] !== '' ? ' als ' . V::e($oauth['account']) : '') . ' (Token gespeichert)' : 'nicht verbunden' ?></p>
<p class="meta">In der Entra-App (Versand-App) als <em>Web</em>-Umleitungs-URI eintragen: <code><?= V::e($oauth['redirect']) ?></code> · delegierte Berechtigung <code>Mail.Send</code> (und <code>offline_access</code>).</p>
<div class="actions set-actions">
  <?php if ($oauth['ready']): ?><a class="btn btn-primary" href="/admin/oauth/mail/start"><?= $oauth['connected'] ? 'Erneut mit Microsoft anmelden' : 'Mit Microsoft anmelden' ?></a>
  <?php else: ?><span class="notice" role="status">Voraussetzungen fehlen: https-Basis-URL, Mandanten-ID, Anwendungs-ID und Zertifikat der Versand-App speichern.</span><?php endif; ?>
  <?php if ($oauth['connected']): ?><form method="post" action="/admin/oauth/mail/trennen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Verbindung trennen</button></form><?php endif; ?>
</div>

<h2>Testmail</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Sendet eine Nachricht ohne Inhalte an das gespeicherte Teampostfach – zuerst Einstellungen speichern.</p></div></details>
<form method="post" action="/admin/einstellungen/testmail"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Testmail senden</button></form>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Nicht hier änderbar: Entra-Zertifikat und -Schlüssel (Rotation per <code>tools/rotate-cert.php</code>), Anwendungsgeheimnis und age-Empfänger.</p></div></details>
<p><a href="/admin">← Administration</a></p>
