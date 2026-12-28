<?php
use BlogSite\Discovery;
use BlogSite\View as V;

/** @var string $mode form|confirm|unsub */
$de = ($lang ?? 'de') !== 'en';
$areas = ['recherche' => [$de ? 'KI-Recherche' : 'AI research', '/recherche/feed.atom'], 'blog' => [$de ? 'Technischer Blog' : 'Technical blog', '/blog/feed.atom'], 'outside' => [$de ? 'Persönlicher Blog' : 'Personal blog', '/outside/feed.atom']];
?>
<main class="plain" id="reader" tabindex="-1">
<?php if ($mode === 'manage'): ?>
  <h1 data-focus tabindex="-1"><?= V::e($de ? 'Deine Abonnements' : 'Your subscriptions') ?></h1>
  <?php if (!empty($notice)): ?><p class="notice" role="status"><?= V::e($notice) ?></p><?php endif; ?>
  <?php if ($state === 'gone'): ?>
    <p><?= V::e($de ? 'Alle Abonnements sind beendet und deine Adresse ist gelöscht. Du erhältst keine Mails mehr.' : 'All subscriptions are ended and your address is deleted. You will not receive any more e-mails.') ?></p>
    <p><a class="btn" href="/abonnieren"><?= V::e($de ? 'Wieder abonnieren' : 'Subscribe again') ?></a></p>
  <?php elseif ($state === 'limit'): ?><p class="notice" role="alert"><?= V::e($de ? 'Zu viele Anfragen. Bitte später erneut versuchen.' : 'Too many requests. Please try again later.') ?></p>
  <?php elseif ($state === 'open'): ?>
    <form method="post" action="/abo/verwalten" class="sub-form">
      <input type="hidden" name="t" value="<?= V::e($linkToken) ?>">
      <p><?= V::e($de ? 'Dieser Link aus der Mail funktioniert nur einmal. Nach dem Öffnen kannst du hier 30 Minuten lang alles verwalten.' : 'This link from the e-mail works only once. After opening it you can manage everything here for 30 minutes.') ?></p>
      <p><button class="btn btn-primary" type="submit" name="do" value="open"><?= V::e($de ? 'Verwaltung öffnen' : 'Open management') ?></button></p>
    </form>
  <?php elseif ($state === 'used'): ?><p role="alert"><?= V::e($de ? 'Dieser Link wurde schon benutzt und gilt nur einmal. Fordere unten auf der Abo-Seite einen neuen Link an.' : 'This link has already been used and works only once. Request a new one at the bottom of the subscribe page.') ?></p><p><a class="btn btn-primary" href="/abonnieren"><?= V::e($de ? 'Neuen Link anfordern' : 'Request a new link') ?></a></p>
  <?php elseif ($state !== 'ready' || !$manage): ?><p role="alert"><?= V::e($de ? 'Dieser Link ist ungültig oder abgelaufen (die Sitzung dauert 30 Minuten). Du kannst unten auf der Abo-Seite einen neuen Link anfordern.' : 'This link is invalid or has expired (a session lasts 30 minutes). You can request a new one at the bottom of the subscribe page.') ?></p><p><a class="btn" href="/abonnieren"><?= V::e($de ? 'Zur Abo-Seite' : 'To the subscribe page') ?></a></p>
  <?php else: ?>
    <form method="post" action="/abo/verwalten" class="sub-form">
      <fieldset class="sub-step">
        <legend><?= V::e($de ? 'Was du abonniert hast' : 'What you follow') ?></legend>
        <p class="meta"><?= V::e($de ? 'Wähle aus, was du nicht mehr lesen möchtest, oder beende alles.' : 'Select what you no longer want to read, or end everything.') ?></p>
        <ul class="sub-list"><?php foreach ($manage['subs'] as $x): ?><li>
          <label class="pick"><input type="checkbox" name="ids[]" value="<?= (int) $x['id'] ?>"><span><?= V::e($x['label']) ?><?= $x['status'] === 'pending' ? V::e($de ? ' (wartet auf Bestätigung)' : ' (awaiting confirmation)') : '' ?></span></label>
          <?php $al = $arts[$x['id']] ?? []; ?>
          <?php if ($al): ?><ul class="sub-arts"><?php foreach ($al as $ar): ?><li><a href="<?= V::e($ar['href']) ?>"><?= V::e($ar['title']) ?></a> <span class="meta"><?= V::e($ar['date']) ?></span></li><?php endforeach; ?></ul>
          <?php else: ?><p class="meta"><?= V::e($de ? 'Noch keine passenden Artikel.' : 'No matching articles yet.') ?></p><?php endif; ?>
        </li><?php endforeach; ?></ul>
        <p class="sub-send"><button class="btn btn-line" type="submit" name="do" value="remove"><?= V::e($de ? 'Auswahl abbestellen' : 'Unsubscribe selected') ?></button><button class="btn btn-primary" type="submit" name="do" value="all"><?= V::e($de ? 'Alles abbestellen' : 'Unsubscribe from everything') ?></button></p>
      </fieldset>
      <?php if ($suggest): ?>
      <fieldset class="sub-step">
        <legend><?= V::e($de ? 'Vielleicht auch interessant' : 'You might also like') ?></legend>
        <p class="meta"><?= V::e($de ? 'Ein Klick, und du folgst – ohne weitere Bestätigung.' : 'One click and you follow – no further confirmation.') ?></p>
        <div class="picks"><?php foreach ($suggest as [$sa, $st, $sl]): ?><button class="pick-btn" type="submit" name="follow" value="<?= V::e($sa . '|' . $st) ?>">+ <?= V::e($sl) ?></button><?php endforeach; ?></div>
      </fieldset>
      <?php endif; ?>
    </form>
  <?php endif; ?>
<?php elseif ($mode !== 'form'): ?>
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
  <?php if ($state === 'sent'): ?><p class="notice" role="status"><?= V::e($de ? 'Fast fertig: Wenn die Adresse gültig ist, haben wir dir eine Mail mit einem Bestätigungslink gesendet. Ein Klick darauf genügt.' : 'Almost done: if the address is valid we sent you an e-mail with a confirmation link. One click is enough.') ?></p>
  <?php elseif ($state === 'origin'): ?><p class="notice" role="alert"><?= V::e($de ? 'Die Anfrage kam von einer anderen Adresse als diese Seite. Bitte die Seite neu laden und erneut versuchen.' : 'The request came from a different address than this page. Please reload the page and try again.') ?></p>
  <?php elseif ($state === 'limit'): ?><p class="notice" role="alert"><?= V::e($de ? 'Zu viele Anfragen. Bitte später erneut versuchen.' : 'Too many requests. Please try again later.') ?></p>
  <?php elseif (!$mailOn || $state === 'off'): ?><p class="meta"><?= V::e($de ? 'E-Mail-Abos sind derzeit nicht eingerichtet; die Feeds unten funktionieren.' : 'E-mail subscriptions are not set up; the feeds below work.') ?></p>
  <?php else: ?>
    <?php if ($state === 'invalid-none'): ?><p class="notice" role="alert"><?= V::e($de ? 'Bitte mindestens einen Bereich oder ein Thema wählen.' : 'Please choose at least one area or topic.') ?></p>
    <?php elseif ($state === 'invalid-email' || $state === 'invalid'): ?><p class="notice" role="alert"><?= V::e($de ? 'Bitte eine gültige E-Mail-Adresse eingeben.' : 'Please enter a valid e-mail address.') ?></p><?php endif; ?>
    <?php if (!empty($fromArticle)): ?><p class="sub-from" role="note"><?= V::e($de ? 'Du abonnierst nur diesen Artikel:' : 'You subscribe to this article only:') ?> <strong>„<?= V::e($fromArticle['title']) ?>“</strong>. <?= V::e($de ? 'Du bekommst eine Mail, wenn er aktualisiert wird. Bereiche und Themen sind optional.' : 'You get an e-mail when it is updated. Areas and topics are optional.') ?></p><?php endif; ?>
    <form method="post" action="/abonnieren" class="sub-form">
      <?php $fromSlug = (string) ($fromArticle['slug'] ?? ($_POST['from'] ?? '')); if (preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $fromSlug) === 1): ?><input type="hidden" name="from" value="<?= V::e($fromSlug) ?>"><?php endif; ?>
      <fieldset class="sub-step">
        <legend><span class="sub-num">1</span> <?= V::e($de ? 'Was möchtest du lesen?' : 'What do you want to read?') ?></legend>
        <?php if (!empty($fromArticle) || isset($_POST['only_article'])): ?><div class="picks"><label class="pick"><input type="checkbox" name="only_article" value="1"<?= ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || isset($_POST['only_article']) ? ' checked' : '' ?>><span><?= V::e(($de ? 'Nur dieser Artikel: ' : 'Only this article: ') . mb_substr((string) ($fromArticle['title'] ?? ''), 0, 60)) ?></span></label></div><?php endif; ?>
        <p class="meta"><?= V::e($de ? 'Ganze Bereiche' : 'Whole areas') ?></p>
        <div class="picks"><?php foreach ($areas as $k => $a): ?><label class="pick"><input type="checkbox" name="areas[]" value="<?= V::e($k) ?>"<?= in_array($k, $subAreas, true) ? ' checked' : '' ?>><span><?= V::e($a[0]) ?></span></label><?php endforeach; ?></div>
        <?php foreach ([['blog', $de ? 'Themen im technischen Blog und in der KI-Recherche' : 'Topics in the technical blog and AI research', $topicsTech], ['outside', $de ? 'Themen im persönlichen Blog' : 'Topics in the personal blog', $topicsOut]] as [$ak, $al, $names]): if (!$names) { continue; } ?>
        <p class="meta"><?= V::e($al) ?></p>
        <div class="picks"><?php foreach ($names as $n): $v = $ak . '|' . $n; ?><label class="pick"><input type="checkbox" name="topics[]" value="<?= V::e($v) ?>"<?= in_array($v, $subTopics, true) ? ' checked' : '' ?>><span><?= V::e($n) ?></span></label><?php endforeach; ?></div>
        <?php endforeach; ?>
      </fieldset>
      <fieldset class="sub-step">
        <legend><span class="sub-num">2</span> <?= V::e($de ? 'Wohin sollen die Artikel?' : 'Where should we send them?') ?></legend>
        <p class="sub-send"><label class="sr-only" for="sub-mail"><?= V::e($de ? 'E-Mail-Adresse' : 'E-mail address') ?></label><input class="field" id="sub-mail" type="email" name="email" maxlength="190" required autocomplete="email" value="<?= V::e((string) ($email ?? '')) ?>" placeholder="<?= V::e($de ? 'deine@adresse.de' : 'you@example.org') ?>"><button class="btn btn-primary" type="submit"><?= V::e($de ? 'Abonnieren' : 'Subscribe') ?></button></p>
        <p class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>
        <p class="meta"><?= V::e($de ? 'Du bestätigst per Klick in einer Mail. Wir speichern nur Adresse, Auswahl und Zeitpunkt; jede Mail hat einen Abmeldeknopf.' : 'You confirm with one click in an e-mail. We store only address, selection and time; every e-mail has an unsubscribe button.') ?> <a href="/datenschutz"><?= V::e($de ? 'Datenschutz' : 'Privacy') ?></a></p>
      </fieldset>
    </form>
  <?php endif; ?>
  <details class="sub-more">
    <summary><?= V::e($de ? 'Lieber per Feed (ohne E-Mail)' : 'Prefer a feed (no e-mail)') ?></summary>
    <ul><?php foreach ($areas as $a): ?><li><a href="<?= V::e($a[1]) ?>"><?= V::e($a[0]) ?></a> <span class="meta"><?= V::e(Discovery::abs($a[1])) ?></span></li><?php endforeach; ?></ul>
  </details>
  <details class="sub-more"<?= $state === 'unsub-sent' ? ' open' : '' ?>>
    <summary><?= V::e($de ? 'Abonnement beenden' : 'Unsubscribe') ?></summary>
    <?php if ($state === 'unsub-sent'): ?><p role="status"><?= V::e($de ? 'Wenn zu dieser Adresse ein Abonnement besteht, haben wir dir eine Mail mit einem Abmeldelink gesendet.' : 'If a subscription exists for this address, we sent you an e-mail with an unsubscribe link.') ?></p>
    <?php elseif ($mailOn): ?>
      <p class="meta"><?= V::e($de ? 'Jede Abo-Mail enthält einen Abmeldeknopf. Alternativ schicken wir dir hier einen neuen Link.' : 'Every subscription e-mail has an unsubscribe button. Alternatively we can send you a new link here.') ?></p>
      <form method="post" action="/abonnieren" class="stack">
        <input type="hidden" name="do" value="unsub">
        <p class="sub-send"><label class="sr-only" for="unsub-mail"><?= V::e($de ? 'E-Mail-Adresse' : 'E-mail address') ?></label><input class="field" id="unsub-mail" type="email" name="email" maxlength="190" required autocomplete="email" placeholder="<?= V::e($de ? 'deine@adresse.de' : 'you@example.org') ?>"><button class="btn" type="submit"><?= V::e($de ? 'Abmeldelink anfordern' : 'Request unsubscribe link') ?></button></p>
      </form>
    <?php endif; ?>
  </details>
<?php endif; ?>
</main>
