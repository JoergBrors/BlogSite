<?php
use BlogSite\Editorial\PlainReview;
use BlogSite\View as V;

/** @var list<array<string,mixed>> $items */
$ops = PlainReview::OPS + ['article.review.request' => 'Review'];
$mine = array_values(array_filter($items, static fn($t) => (int) $t['is_plain'] === 1 && (isset($ops[(string) $t['job_op']]) || PlainReview::isResearch($t))));
$kindOf = static fn(array $t): string => PlainReview::isResearch($t) ? 'KI-Recherche' : $ops[(string) $t['job_op']];
$open = array_values(array_filter($mine, static fn($t) => $t['state'] === 'open'));
$done = array_slice(array_values(array_filter($mine, static fn($t) => $t['state'] !== 'open')), 0, 8);
$label = static fn(array $t): string => PlainReview::isResearch($t)
    ? (preg_match('/^title:\s*"?(.+?)"?\s*$/m', (string) ($t['head'] ?? ''), $m) === 1 ? $m[1] : (string) $t['agent_key'])
    : (string) (json_decode((string) ($t['job_payload'] ?? ''), true)['topic'] ?? json_decode((string) ($t['job_payload'] ?? ''), true)['slug'] ?? 'Ohne Titel');
?>
<h1>KI-Texte freigeben</h1>
<?= V::render('_redaktion-nav', ['identity' => $identity, 'tab' => 'freigabe']) ?>
<p class="lead">Texte, die ein KI-Client über die MCP-Plattform bestellt hat, und Ergebnisse geplanter KI-Recherchen (gekennzeichnet als „KI-Recherche“). Lies die Vorschau, prüfe die Angaben und gib frei oder weise zurück. Veröffentlicht wird nie automatisch.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<h2>Zu prüfen (<?= count($open) ?>)</h2>
<?php if (!$open): ?><p class="meta">Nichts zu prüfen. Neue Texte erscheinen hier, sobald ein Auftrag fertig ist.</p><?php else: ?>
<ul class="rv-list">
<?php foreach ($open as $t): ?>
  <li class="rv-card">
    <span class="rv-badge rv-<?= $t['job_op'] === 'article.review.request' ? 'review' : (PlainReview::isResearch($t) ? 'research' : 'text') ?>"><?= V::e($kindOf($t)) ?></span><?php if (PlainReview::isResearch($t)): ?> <span class="meta">AI-Recherche aus Catalog-Daten · Komponente <?= V::e((string) $t['agent_key']) ?></span><?php endif; ?>
    <strong class="rv-title"><?= V::e($label($t)) ?></strong>
    <span class="meta"><?= V::e(V::dateTime($t['created_at'])) ?> · <?= number_format((int) $t['bytes'] / 1024, 1, ',', '.') ?> KB · <?= V::e((string) $t['agent_key']) ?></span>
    <a class="btn btn-primary rv-go" href="/workspace/freigabe/<?= (int) $t['id'] ?>">Prüfen</a>
  </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<?php if ($done): ?>
<details class="help"><summary>Zuletzt erledigt</summary>
  <ul class="rv-done">
  <?php foreach ($done as $t): ?>
    <li><a href="/workspace/freigabe/<?= (int) $t['id'] ?>"><?= V::e($label($t)) ?></a> <span class="meta"><?= V::e($kindOf($t)) ?> · <?= V::e(match ((string) $t['dismiss_code']) { 'veroeffentlicht' => 'veröffentlicht', 'geprueft' => 'abgearbeitet', default => 'zurückgewiesen' }) ?></span></li>
  <?php endforeach; ?></ul></details>
<?php endif; ?>
<p class="meta"><a href="/workspace/agenten">Alle Ergebnisse (auch verschlüsselte)</a></p>
