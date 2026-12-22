<?php
use BlogSite\Agents\ReviewTasks;
use BlogSite\View as V;

$ops = ['article.draft.request' => 'Entwurf', 'article.revise.request' => 'Überarbeitung', 'article.review.request' => 'Review (Prüfhinweise)'];
$op = (string) ($task['job_op'] ?? '');
$kind = $ops[$op] ?? 'Ergebnis eines Zeitplans oder manuellen Laufs';
$isReview = $op === 'article.review.request';
$p = is_string($task['job_payload'] ?? null) ? (json_decode($task['job_payload'], true) ?: []) : [];
$focus = ['all' => 'alles (Fakten, Stil, Aufbau, Quellen)', 'facts' => 'Fakten', 'style' => 'Stil', 'structure' => 'Aufbau', 'sources' => 'Quellen'];
$label = ['open' => 'offen', 'adopted' => 'als Entwurf übernommen', 'dismissed' => match ((string) $task['dismiss_code']) { 'geprueft' => 'Review abgearbeitet', 'veroeffentlicht' => 'veröffentlicht', default => 'verworfen' }];
$limit = gmdate('Y-m-d H:i:s', time() - ReviewTasks::ASSIGNMENT_HOURS * 3600);
$mine = $task['assigned_to'] === $identity->oid;
$active = $task['assigned_to'] && $task['assigned_at'] >= $limit;
$mayAct = $task['state'] === 'open' && ($mine || !$active);
$tid = (int) $task['id'];
?>
<h1>Ergebnis ansehen: <?= V::e($kind) ?></h1>
<?php $plain = (int) ($task['is_plain'] ?? 0) === 1; ?>
<p class="lead"><?php if ($plain): ?>Dieses Ergebnis stammt aus einem öffentlichen MCP-Auftrag und liegt <strong>unverschlüsselt</strong> vor (ADR-CONNECT-013).<?php else: ?>Das Ergebnis liegt als age-Chiffrat vor; der Server kann es nicht lesen.<?php endif; ?> Diese Ansicht zeigt, <strong>wozu</strong> es entstand und was als Nächstes zu tun ist.</p>

<section aria-labelledby="kontext">
<h2 id="kontext">1. Wozu das Ergebnis entstand</h2>
<div class="table-scroll"><table class="checks"><caption class="sr-only">Auftragskontext</caption><tbody>
  <tr><th scope="row">Art</th><td><?= V::e($kind) ?></td></tr>
<?php if ($p): ?>
  <tr><th scope="row">Artikel</th><td><?= isset($p['slug']) ? '<code>' . V::e((string) $p['slug']) . '</code>' . (isset($p['language']) ? ' (' . V::e((string) $p['language']) . ')' : '') : '<span class="meta">–</span>' ?></td></tr>
<?php if ($isReview): ?>  <tr><th scope="row">Schwerpunkt</th><td><?= V::e($focus[(string) ($p['focus'] ?? 'all')] ?? (string) $p['focus']) ?></td></tr>
<?php elseif (isset($p['instruction'])): ?>  <tr><th scope="row">Anweisung</th><td><?= V::e((string) $p['instruction']) ?> <span class="meta">(öffentliche Eingabe)</span></td></tr>
<?php elseif (isset($p['topic'])): ?>  <tr><th scope="row">Thema</th><td><?= V::e((string) $p['topic']) ?> <span class="meta">(öffentliche Eingabe)</span></td></tr>
<?php endif; ?>
<?php endif; ?>
  <tr><th scope="row">Auftrag</th><td><?= $task['mcp_job_id'] ? '<code>' . V::e((string) $task['mcp_job_id']) . '</code>' : '<span class="meta">kein MCP-Auftrag</span>' ?></td></tr>
  <tr><th scope="row">Komponente</th><td><?= V::e((string) $task['agent_key']) ?></td></tr>
  <tr><th scope="row">Eingegangen</th><td><?= V::e(V::dateTime($task['created_at'])) ?></td></tr>
  <tr><th scope="row">Größe / Prüfsumme</th><td><?= number_format((int) $task['bytes'] / 1024, 1, ',', '.') ?> KB · <code><?= V::e(substr((string) $task['cipher_sha256'], 0, 16)) ?>…</code></td></tr>
  <tr><th scope="row">Status</th><td><?= V::e($label[$task['state']] ?? $task['state']) ?><?= $task['draft_id'] ? ' <code>' . V::e((string) $task['draft_id']) . '</code>' : '' ?>
    <?php if ($task['state'] === 'open' && $task['assigned_to']): ?><br><span class="meta"><?= $mine ? 'dir zugewiesen' : ($active ? 'einer anderen Person zugewiesen' : 'Zuweisung abgelaufen') ?></span><?php endif; ?></td></tr>
</tbody></table></div>
</section>

<section aria-labelledby="lesen">
<h2 id="lesen">2. Ergebnis lesen</h2>
<?php if ($plain && (string) ($task['plain_text'] ?? '') !== ''): ?>
<h3>Ergebnistext</h3>
<pre class="result-text" tabindex="0"><?= V::e((string) $task['plain_text']) ?></pre>
<p><a class="btn btn-primary" href="/workspace/freigabe/<?= $tid ?>">Prüfen und freigeben</a> <a class="btn" href="/workspace/agenten/<?= (int) $task['result_id'] ?>/chiffrat">Als .md laden</a></p>
<?php else: ?>
<p><a class="btn btn-primary" href="/workspace/agenten/<?= (int) $task['result_id'] ?>/chiffrat">Chiffrat laden</a></p>
<?php endif; ?>
<details class="help"><summary>Hilfe: So liest du das Ergebnis</summary><div class="help-body"><p class="meta"><?php if ($plain): ?>Der Text steht oben und kann kopiert werden. Entwürfe in BlogSite sind immer verschlüsselt: Füge den Text in der Autoren-App ein, prüfe ihn dort und reiche ihn zur Prüfung ein. Die Verschlüsselung der Ergebnisse stellst du unter „MCP-Plattform → Verarbeitungsgruppe“ wieder ein.<?php else: ?>Lade das Chiffrat und entschlüssele es lokal mit deinem privaten age-Schlüssel (Autoren-App oder <code>age -d</code>). Der Schlüssel verlässt deinen Rechner nie.<?php endif; ?>
<?php if ($isReview): ?> Ein Review enthält nur Prüfhinweise (Stelle, Problem, Vorschlag, Belegbedarf). Arbeite sie im Artikel ab und markiere das Review danach als abgearbeitet; am veröffentlichten Artikel ändert das Ergebnis nichts.
<?php elseif ($op === 'article.revise.request'): ?> Die Überarbeitung ist nur ein Vorschlag. Übernimm sie als Entwurf, prüfe sie in der Autoren-App und reiche sie zur Prüfung ein; der veröffentlichte Artikel bleibt unverändert, bis ein Mensch veröffentlicht.
<?php else: ?> Übernimm das Ergebnis als Entwurf, prüfe es lokal und reiche es zur Prüfung ein. Veröffentlicht wird nie automatisch.<?php endif; ?></p></div></details>
</section>

<section aria-labelledby="aktion">
<h2 id="aktion">3. Entscheiden</h2>
<?php if ($task['state'] !== 'open'): ?><p class="meta">Diese Aufgabe ist abgeschlossen.</p>
<?php else: ?>
<div class="action-bar">
<?php if ($mine): ?>
  <form method="post" action="/workspace/agenten/<?= $tid ?>/freigeben" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Zuweisung zurückgeben</button></form>
<?php elseif (!$active): ?>
  <form method="post" action="/workspace/agenten/<?= $tid ?>/zuweisen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Mir zuweisen</button></form>
<?php endif; ?>
<?php if ($mayAct): ?>
<?php if ($isReview): ?>
  <form method="post" action="/workspace/agenten/<?= $tid ?>/verwerfen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="code" value="geprueft"><button class="btn btn-primary" type="submit">Review abgearbeitet</button></form>
<?php elseif (!$plain): ?>
  <form method="post" action="/workspace/agenten/<?= $tid ?>/uebernehmen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn btn-primary" type="submit">Als Entwurf übernehmen</button></form>
<?php endif; ?>
  <form method="post" action="/workspace/agenten/<?= $tid ?>/verwerfen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
    <label class="sr-only" for="grund">Grund zum Verwerfen</label><select class="field" id="grund" name="code"><?php foreach (ReviewTasks::DISMISS_CODES as $c): if ($c === 'geprueft') { continue; } ?><option><?= V::e($c) ?></option><?php endforeach; ?></select>
    <button class="btn" type="submit">Verwerfen</button></form>
<?php endif; ?>
</div>
<?php endif; ?>
</section>
<p><a href="/workspace/agenten">← Alle Ergebnisse</a></p>
