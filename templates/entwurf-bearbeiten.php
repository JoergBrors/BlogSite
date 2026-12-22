<?php
use BlogSite\View as V;

/** @var array<string,mixed> $f @var ?string $draftId @var bool $plainOk @var list<string> $topics */
?>
<h1><?= $draftId === null ? 'Neuer Text' : 'Entwurf bearbeiten' ?></h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'entwuerfe']) ?>
<?php if (!$isOwner): ?><p class="notice" role="status">Du bearbeitest den Entwurf von <span title="Pseudonyme Kennung">…<?= V::e(substr((string) $ownerOid, -6)) ?></span>. Wer ihn mitbearbeitet hat, kann ihn danach nicht selbst freigeben (Vier-Augen-Prinzip).</p><?php endif; ?>
<?php if (!empty($canManage) && $draftId !== null): ?><p><a class="btn" href="/workspace/zugriff/entwurf/<?= V::e($draftId) ?>">Zugriff verwalten (Bearbeiten und Prüfen zuweisen)</a></p><?php endif; ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!$plainOk): ?>
<p class="notice" role="status"><strong>Der Editor speichert Klartext auf dem Server.</strong> Das ist derzeit nicht erlaubt (Verschlüsselung ist an). Verschlüsselte Entwürfe schreibst und verschlüsselst du in der Autoren-App und lädst sie unter <a href="/workspace/entwuerfe">Entwürfe</a> hoch.
<?php if ($identity->can('admin')): ?> Als Administrator kannst du Klartext unter <a href="/admin/verschluesselung">Verschlüsselung</a> für „Entwürfe hochladen“ erlauben.<?php endif; ?></p>
<?php else: ?>
<form method="post" action="<?= $draftId === null ? '/workspace/entwuerfe/neu' : '/workspace/entwuerfe/' . V::e($draftId) . '/bearbeiten' ?>" class="rd-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <?= V::render('_article-meta', ['f' => $f, 'topics' => $topics]) ?>
  <section class="rd-text" aria-labelledby="af-text"><h2 id="af-text">Text</h2>
  <?= V::render('_editor', ['markdown' => $f['body'], 'csrf' => $csrf, 'draftId' => $draftId]) ?></section>
  <div class="rd-actions">
    <button class="btn btn-primary" type="submit" name="act" value="save">Speichern</button>
    <?php if ($isOwner || $identity->can('editorial.all')): ?><button class="btn" type="submit" name="act" value="submit">Speichern und zur Prüfung einreichen</button><?php endif; ?>
    <?php if (!empty($canQuickPublish) && ($isOwner || $identity->can('editorial.all'))): ?><button class="btn" type="submit" name="act" value="publish">Speichern und veröffentlichen</button><?php endif; ?>
    <a class="btn" href="/workspace/entwuerfe">Abbrechen</a>
  </div>
  <p class="meta">Der Entwurf liegt im Klartext auf dem Server. Veröffentlicht wird erst nach Prüfung durch eine zweite Person (Vier-Augen-Prinzip) und Freigabe durch einen Publisher.<?= !empty($canQuickPublish) ? ' „Speichern und veröffentlichen“ steht nur im Ein-Personen-Betrieb (Ausnahme in den Einstellungen) zur Verfügung.' : '' ?></p>
</form>
<?php endif; ?>
