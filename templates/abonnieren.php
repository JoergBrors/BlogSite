<?php
use BlogSite\Discovery;
use BlogSite\View as V;

/** @var string $mode form|confirm|unsub */
$de = ($lang ?? 'de') !== 'en';
$areas = ['recherche' => [$de ? 'KI-Recherche' : 'AI research', '/recherche/feed.atom'], 'blog' => [$de ? 'Technischer Blog' : 'Technical blog', '/blog/feed.atom'], 'outside' => [$de ? 'Persönlicher Blog' : 'Personal blog', '/outside/feed.atom']];
?>
<main class="plain" id="reader" tabindex="-1">
<?php if ($mode !== 'form'): ?>
  <h1 data-focus tabindex="-1"><?= V::e($mode === 'unsub' ? ($de ? 'Abonnement beenden' : 'Unsubscribe') : ($de ? 'Abonnement bestätigen' : 'Confirm subscription')) ?></h1>
  <?php if ($state === 'done'): ?>
    <p role="status"><?= V::e($mode === 'unsub' ? ($de ? 'Erledigt: Deine Adresse wurde gelöscht. Du erhältst keine Mails mehr.' : 'Done: your address has been deleted. You will not receive further e-mails.') : ($de ? 'Danke, dein Abonnement ist aktiv.' : 'Thanks, your subscription is active.')) ?></p>
  <?php elseif ($state === 'ready'): ?>
    <form method="post" action="<?= V::e($mode === 'unsub' ? '/abo/abmelden' : '/abo/bestaetigen') ?>">
      <input type="hidden" name="t" value="<?= V::e($token) ?>">
      <p><button class="btn btn-primary" type="submit"><?= V::e($mode === 'unsub' ? ($de ? 'Jetzt abmelden und Adresse löschen' : 'Unsubscribe and delete my address') : ($de ? 'Abonnement bestätigen' : 'Confirm subscription')) ?></button></p>
    </form>
  <?php else: ?>
    <p role="alert"><?= V::e($de ? 'Dieser Link ist ungültig oder abgelaufen.' : 'This link is invalid or has expired.') ?></p>
  <?php endif; ?>
<?php else: ?>
  <h1 data-focus tabindex="-1"><?= V::e($de ? 'Abonnieren' : 'Subscribe') ?></h1>
  <p><?= V::e($de ? 'Neue Artikel erreichen dich per Feed (ohne Angabe persönlicher Daten) oder per E-Mail mit Bestätigung. Jede Mail enthält einen Abmeldelink.' : 'Get new articles by feed (no personal data) or by e-mail after confirmation. Every e-mail contains an unsubscribe link.') ?></p>
  <h2><?= V::e($de ? 'Feeds' : 'Feeds') ?></h2>
  <ul><?php foreach ($areas as $a): ?><li><a href="<?= V::e($a[1]) ?>"><?= V::e($a[0]) ?></a> <span class="meta"><?= V::e(Discovery::abs($a[1])) ?></span></li><?php endforeach; ?></ul>
  <h2><?= V::e($de ? 'Per E-Mail' : 'By e-mail') ?></h2>
  <?php if ($state === 'sent'): ?><p role="status"><?= V::e($de ? 'Fast fertig: Wenn die Adresse gültig ist, haben wir dir eine Mail mit einem Bestätigungslink gesendet.' : 'Almost done: if the address is valid we sent you an e-mail with a confirmation link.') ?></p>
  <?php elseif ($state === 'limit'): ?><p role="alert"><?= V::e($de ? 'Zu viele Anfragen. Bitte später erneut versuchen.' : 'Too many requests. Please try again later.') ?></p>
  <?php elseif (!$mailOn || $state === 'off'): ?><p class="meta"><?= V::e($de ? 'E-Mail-Abos sind derzeit nicht eingerichtet; die Feeds funktionieren.' : 'E-mail subscriptions are not set up; the feeds work.') ?></p>
  <?php else: ?>
    <?php if ($state === 'invalid'): ?><p role="alert"><?= V::e($de ? 'Bitte eine gültige E-Mail-Adresse und einen Bereich wählen.' : 'Please enter a valid e-mail address and choose an area.') ?></p><?php endif; ?>
    <form method="post" action="/abonnieren" class="stack">
      <p><label for="sub-mail"><?= V::e($de ? 'E-Mail-Adresse' : 'E-mail address') ?></label><input class="field" id="sub-mail" type="email" name="email" maxlength="190" required autocomplete="email"></p>
      <p><label for="sub-area"><?= V::e($de ? 'Bereich' : 'Area') ?></label><select class="field" id="sub-area" name="area"><?php foreach ($areas as $k => $a): ?><option value="<?= V::e($k) ?>"<?= $k === $subArea ? ' selected' : '' ?>><?= V::e($a[0]) ?></option><?php endforeach; ?></select></p>
      <p style="position:absolute;left:-9999px" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>
      <p class="meta"><?= V::e($de ? 'Wir speichern nur Adresse, Bereich und Zeitpunkt, bis du dich abmeldest.' : 'We store only address, area and time until you unsubscribe.') ?> <a href="/datenschutz"><?= V::e($de ? 'Datenschutz' : 'Privacy') ?></a></p>
      <p><button class="btn btn-primary" type="submit"><?= V::e($de ? 'Abonnieren' : 'Subscribe') ?></button></p>
    </form>
  <?php endif; ?>
  <h2><?= V::e($de ? 'Abonnement beenden' : 'Unsubscribe') ?></h2>
  <?php if ($state === 'unsub-sent'): ?><p role="status"><?= V::e($de ? 'Wenn zu dieser Adresse ein Abonnement besteht, haben wir dir eine Mail mit einem Abmeldelink gesendet.' : 'If a subscription exists for this address, we sent you an e-mail with an unsubscribe link.') ?></p>
  <?php elseif ($mailOn): ?>
    <p class="meta"><?= V::e($de ? 'Jede Abo-Mail enthält einen Abmeldelink. Alternativ schicken wir dir hier einen neuen Link.' : 'Every subscription e-mail contains an unsubscribe link. Alternatively we can send you a new one here.') ?></p>
    <form method="post" action="/abonnieren" class="stack">
      <input type="hidden" name="do" value="unsub">
      <p><label for="unsub-mail"><?= V::e($de ? 'E-Mail-Adresse' : 'E-mail address') ?></label><input class="field" id="unsub-mail" type="email" name="email" maxlength="190" required autocomplete="email"></p>
      <p><button class="btn" type="submit"><?= V::e($de ? 'Abmeldelink anfordern' : 'Request unsubscribe link') ?></button></p>
    </form>
  <?php endif; ?>
<?php endif; ?>
</main>
