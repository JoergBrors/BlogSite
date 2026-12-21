<?php
use BlogSite\View as V;

/** @var string $view @var string $csrf */
$err = static fn() => !empty($error) ? '<p class="mc-alert bad" role="alert"><span class="t">' . V::e($error) . '</span></p>' : '';
?>
<div class="auth-card">
<h1>BlogSite Agent</h1>
<?php if ($view === 'login'): ?>
  <h2>Willkommen zurück</h2>
  <?= $err() ?>
  <form method="post" action="/auth/agent" class="stack" autocomplete="on">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="rid" value="<?= V::e($rid) ?>">
    <p><label>E-Mail-Adresse<br><input class="field" type="email" name="email" required autocomplete="username" autofocus maxlength="190"></label></p>
    <p><label>Passwort<br><input class="field" type="password" name="password" required autocomplete="current-password" maxlength="220"></label></p>
    <p><button class="btn btn-primary" type="submit">Anmelden</button></p>
  </form>
  <p><a href="/auth/agent/passwort-vergessen">Passwort vergessen?</a></p>
<?php elseif ($view === 'code'): ?>
  <h2>Anmeldung bestätigen</h2>
  <p>Wenn die Angaben stimmen, haben wir einen Sicherheitscode an deine registrierte E-Mail-Adresse gesendet. Er gilt 5 Minuten.</p>
  <?= !empty($info) ? '<p class="mc-alert ok" role="status">' . V::e($info) . '</p>' : '' ?><?= $err() ?>
  <form method="post" action="/auth/agent/code" class="stack">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="rid" value="<?= V::e($rid) ?>">
    <p><label>Sicherheitscode (6 Ziffern)<br><input class="field" name="code" inputmode="numeric" pattern="[0-9 ]{6,8}" autocomplete="one-time-code" required autofocus maxlength="8"></label></p>
    <p><button class="btn btn-primary" type="submit">Bestätigen</button></p>
  </form>
  <form method="post" action="/auth/agent/code"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="rid" value="<?= V::e($rid) ?>"><input type="hidden" name="neu" value="1"><button class="btn" type="submit">Neuen Code anfordern</button></form>
<?php elseif ($view === 'continue'): ?>
  <h2>Anmeldung bestätigt</h2>
  <p>Der Code stimmt. Gehe jetzt zurück zur Agent-Oberfläche, um die Anmeldung abzuschließen.</p>
  <p><a class="btn btn-primary" href="<?= V::e($to) ?>" autofocus>Weiter zur Agent-Oberfläche</a></p>
  <p class="muted">Öffnet sich nichts, läuft der Agent nicht unter dieser Adresse oder die Anmeldung wurde in einem anderen Browser gestartet.</p>
<?php elseif ($view === 'password'): ?>
  <h2><?= $purpose === 'invite' ? 'Passwort vergeben' : 'Neues Passwort' ?></h2>
  <p>Mindestens 12 Zeichen. Ein Passwortmanager ist ausdrücklich erlaubt.</p>
  <?= $err() ?>
  <form method="post" action="/auth/agent/<?= $purpose === 'invite' ? 'einladung' : 'passwort-neu' ?>" class="stack">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="t" value="<?= V::e($t) ?>">
    <p><label>Passwort<br><input class="field" type="password" name="password" required minlength="12" maxlength="220" autocomplete="new-password" autofocus></label></p>
    <p><label>Passwort wiederholen<br><input class="field" type="password" name="password2" required minlength="12" maxlength="220" autocomplete="new-password"></label></p>
    <p><button class="btn btn-primary" type="submit">Speichern</button></p>
  </form>
<?php elseif ($view === 'done'): ?>
  <h2>Passwort gespeichert</h2>
  <p>Du kannst dich jetzt an der lokalen Agent-Oberfläche anmelden. Bestehende Sitzungen wurden beendet.</p>
<?php elseif ($view === 'reset'): ?>
  <h2>Passwort vergessen</h2>
  <form method="post" action="/auth/agent/passwort-vergessen" class="stack">
    <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <p><label>E-Mail-Adresse<br><input class="field" type="email" name="email" required maxlength="190" autofocus></label></p>
    <p><button class="btn btn-primary" type="submit">Link senden</button></p>
  </form>
<?php elseif ($view === 'reset_sent'): ?>
  <h2>Prüfe dein Postfach</h2>
  <p>Wenn zu dieser Adresse ein Konto besteht, haben wir einen Link zum Zurücksetzen gesendet. Er gilt 60 Minuten.</p>
<?php else: ?>
  <h2>Link ungültig</h2>
<?php $reason = (string) ($reason ?? ''); ?>
<?php if ($reason === 'connection_inactive'): ?>
  <p class="mc-alert bad" role="alert">Die Verbindung dieses Agenten ist in BlogSite nicht aktiv. Ein Administrator muss sie unter <strong>Verbindungen</strong> bestätigen beziehungsweise aktivieren, oder der Agent muss neu gekoppelt werden.</p>
<?php elseif ($reason === 'rate_limited'): ?>
  <p class="mc-alert bad" role="alert">Zu viele Versuche. Bitte warte einige Minuten und starte die Anmeldung danach in der Agent-Oberfläche neu.</p>
<?php else: ?>
  <p class="mc-alert bad" role="alert">Der Vorgang ist ungültig oder abgelaufen. Starte die Anmeldung erneut in der Agent-Oberfläche beziehungsweise fordere eine neue Einladung an.</p>
<?php endif; ?>
<?php endif; ?>
</div>
