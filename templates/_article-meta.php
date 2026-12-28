<?php
use BlogSite\I18n;
use BlogSite\View as V;

/** Angaben zum Artikel. @var array<string,mixed> $f @var list<string> $topics */
$topicSet = array_values(array_unique(array_merge($topics ?? [], $f['topics'])));
?>
<details class="rv-meta" open><summary>Angaben zum Artikel</summary>
  <p><label for="af-title">Titel</label><input class="field" id="af-title" name="title" maxlength="200" required value="<?= V::e($f['title']) ?>"></p>
  <p><label for="af-slug">Adresse (Slug)</label><input class="field" id="af-slug" name="slug" maxlength="120" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= V::e($f['slug']) ?>" aria-describedby="af-slug-h"><span class="meta" id="af-slug-h">Leer lassen: wird aus dem Titel gebildet.</span></p>
  <p><label for="af-lang">Sprache</label><select class="field" id="af-lang" name="lang"><?php foreach (I18n::ALL as $l): ?><option value="<?= V::e($l) ?>"<?= $l === $f['lang'] ? ' selected' : '' ?>><?= V::e(strtoupper($l)) ?></option><?php endforeach; ?></select></p>
  <p><label for="af-area">Bereich</label><select class="field" id="af-area" name="area"><option value="blog"<?= $f['area'] === 'blog' ? ' selected' : '' ?>>Blog</option><option value="recherche"<?= $f['area'] === 'recherche' ? ' selected' : '' ?>>Recherche</option><option value="outside"<?= $f['area'] === 'outside' ? ' selected' : '' ?>>Outside (persönlich)</option></select><span class="mc-help">Outside ist persönlich, aber öffentlich: Veröffentlichte Beiträge sind für Suchmaschinen und KI-Systeme zugänglich. Vertrauliches gehört nicht hierher.</span></p>
  <p><label for="af-sum">Zusammenfassung</label><textarea class="field" id="af-sum" name="summary" rows="3" maxlength="500"><?= V::e($f['summary']) ?></textarea></p>
  <?php if ($topicSet): ?><fieldset><legend>Themen</legend><div class="rv-topics"><?php foreach ($topicSet as $t): ?><label class="mc-check"><input type="checkbox" name="topics[]" value="<?= V::e($t) ?>"<?= in_array($t, $f['topics'], true) ? ' checked' : '' ?>> <?= V::e($t) ?></label><?php endforeach; ?></div></fieldset><?php endif; ?>
  <p><label for="af-nt">Neues Thema (optional)</label><input class="field" id="af-nt" name="new_topic" maxlength="80"></p>
  <p><label for="af-src">Quellen (optional, je Zeile „Titel | https://…“)</label><textarea class="field" id="af-src" name="sources" rows="3"><?= V::e(implode("\n", $f['sources'])) ?></textarea></p>
  <p><label class="mc-check"><input type="checkbox" name="ai" value="1"<?= $f['ai'] ? ' checked' : '' ?>> Mit KI-Unterstützung erstellt (wird gekennzeichnet)</label></p>
</details>
