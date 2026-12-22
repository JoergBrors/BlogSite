<?php
use BlogSite\Markdown;
use BlogSite\View as V;

/** WYSIWYG-Textfeld (ADR-UX-008). @var string $markdown @var string $csrf */
$cmds = [['bold', null, 'B', 'Fett (Strg+B)'], ['italic', null, 'I', 'Kursiv (Strg+I)'], ['formatBlock', 'H2', 'H2', 'Überschrift'], ['formatBlock', 'H3', 'H3', 'Unterüberschrift'], ['formatBlock', 'P', '¶', 'Normaler Absatz'],
    ['insertUnorderedList', null, '• Liste', 'Aufzählung'], ['insertOrderedList', null, '1. Liste', 'Nummerierte Liste'], ['formatBlock', 'BLOCKQUOTE', '❝', 'Zitat'], ['formatBlock', 'PRE', '</>', 'Codeblock'],
    ['link', null, 'Link', 'Link einfügen (Strg+K)'], ['image', null, 'Bild', 'Bild einfügen oder hochladen'], ['insertHorizontalRule', null, '―', 'Trennlinie'], ['undo', null, '↶', 'Rückgängig'], ['redo', null, '↷', 'Wiederholen']];
?>
<div class="wy" data-wysiwyg data-csrf="<?= V::e($csrf) ?>" data-preview="/workspace/vorschau"<?= !empty($draftId) ? ' data-draft="' . V::e($draftId) . '"' : '' ?>>
  <div class="wy-bar" role="toolbar" aria-label="Textformatierung">
    <?php foreach ($cmds as [$c, $v, $l, $t]): ?><button type="button" class="wy-btn" data-cmd="<?= V::e($c) ?>"<?= $v ? ' data-val="' . V::e($v) . '"' : '' ?> aria-label="<?= V::e($t) ?>" title="<?= V::e($t) ?>"<?= in_array($c, ['bold', 'italic', 'insertUnorderedList', 'insertOrderedList'], true) ? ' aria-pressed="false"' : '' ?>><?= V::e($l) ?></button><?php endforeach; ?>
  </div>
  <p class="wy-link" hidden><label>Adresse <input class="field" type="url" placeholder="https://…" aria-label="Adresse des Links"></label>
    <button type="button" class="btn btn-primary" data-act="ok">Übernehmen</button> <button type="button" class="btn" data-act="remove">Link entfernen</button> <button type="button" class="btn" data-act="cancel">Abbrechen</button></p>
  <div class="wy-img" hidden>
    <p class="meta">Bild aus dem Pool wählen (eigene Uploads und MCP-Bilder) oder neu hochladen. Bilder gelten als öffentlich; Alternativtext, Urheber und Lizenz sind Pflicht.</p>
    <ul class="wy-img-list"></ul>
    <fieldset class="wy-img-up"><legend>Neues Bild hochladen</legend>
      <label>Datei <input class="field" type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
      <label>Alternativtext <input class="field" name="alt" maxlength="200"></label>
      <label>Urheber <input class="field" name="creator" maxlength="120"></label>
      <label>Lizenz <input class="field" name="license" maxlength="120" placeholder="z. B. CC BY 4.0, eigenes Foto"></label>
      <label>Bildunterschrift (optional) <input class="field" name="caption" maxlength="300"></label>
      <button type="button" class="btn btn-primary" data-act="upload">Hochladen und einfügen</button></fieldset>
    <button type="button" class="btn" data-act="close">Schließen</button>
  </div>
  <div class="wy-area prose" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Artikeltext" tabindex="0"><?= \BlogSite\Editorial\DraftMedia::rewriteHtml(Markdown::toHtml($markdown), !empty($draftId) ? $draftId : null) ?></div>
  <textarea class="field wy-src" name="body" rows="20" aria-label="Artikeltext als Markdown"><?= V::e($markdown) ?></textarea>
  <p class="wy-foot"><button type="button" class="btn" data-wy-mode aria-pressed="false">Markdown anzeigen</button> <span class="wy-status" role="status"></span></p>
  <noscript><p class="meta">Ohne JavaScript bearbeitest du den Text als Markdown.</p></noscript>
</div>
<script src="/assets/js/editor-md.js" defer></script><script src="/assets/js/editor.js" defer></script>
