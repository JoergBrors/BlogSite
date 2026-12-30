<?php
use BlogSite\Editorial\PlainReview;
use BlogSite\I18n;
use BlogSite\Markdown;
use BlogSite\View as V;

/** @var array<string,mixed> $task @var array<string,mixed> $d @var list<string> $topics @var bool $canPublish */
$op = (string) $task['job_op'];
$isReview = $op === 'article.review.request';
$isResearch = PlainReview::isResearch($task);
$kind = $isResearch ? 'KI-Recherche' : (PlainReview::OPS[$op] ?? 'Review');
$open = $task['state'] === 'open';
$tid = (int) $task['id'];
$topicSet = array_values(array_unique(array_merge($topics, $d['topics'])));
$p = is_string($task['job_payload'] ?? null) ? (json_decode($task['job_payload'], true) ?: []) : [];
$text = (string) ($task['plain_text'] ?? '');
?>
<h1>KI-Text prüfen</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'freigabe']) ?>
<p><a href="/workspace/freigabe">← Alle zu prüfenden Texte</a></p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<p class="meta"><span class="rv-badge rv-<?= $isReview ? 'review' : ($isResearch ? 'research' : 'text') ?>"><?= V::e($kind) ?></span>
  <?= isset($p['slug']) ? ' Artikel <code>' . V::e((string) $p['slug']) . '</code>' : '' ?>
  <?= $task['mcp_job_id'] ? ' · Auftrag <code>' . V::e(substr((string) $task['mcp_job_id'], 0, 10)) . '</code>' : '' ?> · <?= V::e(V::dateTime($task['created_at'])) ?></p>
<?php if ($isResearch): ?><p class="notice" role="status"><strong>KI-Recherche.</strong> Dieser Text wurde automatisch von der Komponente <code><?= V::e((string) $task['agent_key']) ?></code> aus Catalog-Daten erstellt (oder, im Modus „ohne KI“, regelbasiert zusammengestellt). Prüfe Aussagen und Quellen, bevor du freigibst; er wird beim Veröffentlichen als KI-gestützt gekennzeichnet.</p><?php endif; ?>
<?php if (!$open): ?><p class="notice" role="status">Diese Aufgabe ist erledigt (<?= V::e(match ((string) $task['dismiss_code']) { 'veroeffentlicht' => 'veröffentlicht', 'geprueft' => 'abgearbeitet', 'archiviert' => 'archiviert', default => $task['state'] === 'adopted' ? 'übernommen' : 'zurückgewiesen' }) ?>).</p><?php endif; ?>

<?php if ($isReview): ?>
<section class="rv-preview" aria-labelledby="rv-h"><h2 id="rv-h">Prüfhinweise der KI</h2><pre class="result-text rv-notes" tabindex="0"><?= V::e($text) ?></pre></section>
<?php if ($open): ?>
<form method="post" action="/workspace/freigabe/<?= $tid ?>/abgearbeitet" class="rv-bar"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <button class="btn btn-primary rv-main" type="submit">Als abgearbeitet markieren</button></form>
<?php endif; ?>

<?php else: ?>
<?php $editable = $open && $canPublish && !$d['mock']; ?>
<?php if (!$editable): ?>
<section class="rv-preview" aria-labelledby="rv-h">
  <h2 id="rv-h"><?= V::e($d['title'] !== '' ? $d['title'] : 'Vorschau') ?></h2>
  <p class="rv-flag">KI-gestützt – wird mit dieser Kennzeichnung veröffentlicht</p>
  <div class="prose"><?= Markdown::toHtml($d['body']) ?></div>
</section>
<?php endif; ?>
<?php if ($open): ?>
<div class="rv-bar rv-actions" role="group" aria-label="Aktionen">
<?php foreach ([['entwurf', 'Als Entwurf übernehmen und bearbeiten', ''], ['pruefung', 'In Prüfung geben', ' btn-primary']] as [$verbA, $labelA, $clsA]): if (empty($draftOk)) { break; } ?>
  <form method="post" action="/workspace/freigabe/<?= $tid ?>/<?= $verbA ?>" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn<?= $clsA ?>" type="submit"><?= V::e($labelA) ?></button></form>
<?php endforeach; ?>
  <form method="post" action="/workspace/freigabe/<?= $tid ?>/zurueckweisen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="code" value="unbrauchbar"><button class="btn" type="submit">Ablehnen</button></form>
  <form method="post" action="/workspace/freigabe/<?= $tid ?>/archivieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Archivieren</button></form>
</div>
<?php endif; ?>

<?php if ($d['mock']): ?><p class="notice" role="alert"><strong>Platzhaltertext vom Testadapter.</strong> Die Komponente läuft im Testbetrieb (Anbieter „mock“) und liefert keinen echten Inhalt. Dieser Text wird nicht veröffentlicht. Wähle bei der Komponente ein echtes Providerprofil und fordere den Text neu an.</p><?php endif; ?>
<?php if ($open): ?>
<form method="post" action="/workspace/freigabe/<?= $tid ?>/veroeffentlichen" class="rv-form">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <details class="rv-meta" open><summary>Angaben zum Artikel</summary>
    <p><label for="rv-title">Titel</label><input class="field" id="rv-title" name="title" maxlength="200" required value="<?= V::e($d['title']) ?>"></p>
    <?php if ($d['revise'] && $d['existing'] !== null): ?>
    <p class="meta">Ersetzt den veröffentlichten Artikel <code><?= V::e((string) $d['existing_slug']) ?></code> (<?= V::e(strtoupper($d['lang'])) ?>) durch eine neue Version.</p>
    <?php if (!empty($d['reactivate'])): ?><p class="notice" role="status">Dieser Artikel ist archiviert. Beim Veröffentlichen wird er mit dieser neuen Version wieder aufgenommen; die bisherigen Versionen bleiben erhalten.</p><?php endif; ?>
    <?php else: ?>
    <p><label for="rv-slug">Adresse (Slug)</label><input class="field" id="rv-slug" name="slug" maxlength="120" required pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= V::e($d['slug']) ?>"></p>
    <p><label for="rv-lang">Sprache</label><select class="field" id="rv-lang" name="lang"><?php foreach (I18n::ALL as $l): ?><option value="<?= V::e($l) ?>"<?= $l === $d['lang'] ? ' selected' : '' ?>><?= V::e(strtoupper($l)) ?></option><?php endforeach; ?></select></p>
    <?php if (!empty($d['clash'])): $cl = $d['clash']; ?>
    <div class="notice" role="alert"><p>Unter dieser Adresse gibt es bereits den Artikel <strong><?= V::e($cl['title']) ?></strong> (<?= V::e($cl['status']) ?>, Bereich <?= V::e($cl['kind']) ?>). Ändere die Adresse oder ersetze ihn bewusst durch diesen Text.</p>
    <label class="mc-check"><input type="checkbox" name="overwrite" value="1"> Ich ersetze den vorhandenen Artikel unter dieser Adresse. Es entsteht eine neue Version, die früheren bleiben in der Versionshistorie.</label>
    <label class="mc-check"><input type="checkbox" name="overwrite_kind" value="1"> Auch wenn der Bereich wechselt.</label></div>
    <?php endif; ?>
    <?php endif; ?>
    <p><label for="rv-area">Bereich (wo erscheint der Artikel?)</label><select class="field" id="rv-area" name="area"><?php foreach (['blog' => 'Technischer Blog', 'recherche' => 'KI-Recherche', 'outside' => 'Persönlicher Blog (Outside)'] as $av => $al): ?><option value="<?= V::e($av) ?>"<?= $av === $d['area'] ? ' selected' : '' ?>><?= V::e($al) ?></option><?php endforeach; ?></select></p>
    <p><label for="rv-sum">Zusammenfassung</label><textarea class="field" id="rv-sum" name="summary" rows="3" maxlength="500"><?= V::e($d['summary']) ?></textarea></p>
    <?php if ($topicSet): ?><fieldset><legend>Themen</legend><div class="rv-topics">
      <?php foreach ($topicSet as $t): ?><label class="mc-check"><input type="checkbox" name="topics[]" value="<?= V::e($t) ?>"<?= in_array($t, $d['topics'], true) ? ' checked' : '' ?>> <?= V::e($t) ?></label><?php endforeach; ?></div></fieldset><?php endif; ?>
    <p><label for="rv-nt">Neues Thema (optional)</label><input class="field" id="rv-nt" name="new_topic" maxlength="80"></p>
    <p><label for="rv-src">Quellen (optional, je Zeile „Titel | https://…“)</label><textarea class="field" id="rv-src" name="sources" rows="3"><?= V::e(implode("\n", $d['sources'])) ?></textarea></p>
  </details>
  <?php if (!empty($mcpMedia)): ?><fieldset><legend>Bilder aus MCP (zur Übernahme vorgeschlagen)</legend>
    <?php foreach ($mcpMedia as $m): ?><label class="mc-check"><input type="checkbox" name="media[]" value="<?= (int) $m['id'] ?>" checked> <?= $m['role'] === 'cover' ? 'Titelbild' : 'Bild' ?>: <?= V::e($m['alt']) ?> <span class="meta">(<?= (int) $m['width'] ?>×<?= (int) $m['height'] ?>, <?= V::e($m['creator']) ?>, <?= V::e($m['license']) ?>)</span></label><?php endforeach; ?>
    <p class="meta">Öffentlich freigegebene Eingaben. Das Titelbild steht am Anfang, weitere Bilder am Ende des Textes. Abwählen verwirft sie nicht; sie verfallen nach 14 Tagen.</p></fieldset><?php endif; ?>
  <?php if ($editable): ?><h2 id="rv-text">Text bearbeiten</h2><p class="rv-flag">KI-gestützt – wird mit dieser Kennzeichnung veröffentlicht</p><?= V::render('_editor', ['markdown' => $d['body'], 'csrf' => $csrf]) ?><?php endif; ?>
  <?php if ($canPublish && !$d['mock']): ?>
  <div class="rv-bar">
    <label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Ich habe den Text gelesen und gebe ihn zur Veröffentlichung frei.</label>
    <button class="btn btn-primary rv-main" type="submit">Veröffentlichen</button>
  </div>
  <?php elseif (!$canPublish): ?><p class="notice" role="status">Veröffentlichen darf nur die Rolle <strong>Publisher</strong>. Du kannst den Text prüfen und zurückweisen.</p><?php endif; ?>
</form>
<form method="post" action="/workspace/freigabe/<?= $tid ?>/zurueckweisen" class="rv-reject"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <details><summary>Zurückweisen</summary>
    <p><label for="rv-code">Grund</label><select class="field" id="rv-code" name="code"><option value="unbrauchbar">Unbrauchbar</option><option value="ungenau">Fachlich ungenau</option><option value="duplikat">Duplikat</option><option value="sonstiges">Sonstiges</option></select></p>
    <button class="btn" type="submit">Zurückweisen</button></details></form>
<?php endif; ?>
<?php endif; ?>
