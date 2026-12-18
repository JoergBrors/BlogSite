<?php
use BlogSite\Security\AuditReader;
use BlogSite\View as V;

$out = ['success' => 'Erfolg', 'failure' => 'Fehler', 'denied' => 'Verweigert'];
$q = array_filter($filter, static fn($v) => $v !== '');
?>
<h1>Audit</h1>
<p class="lead">Nur lesbar. Das Protokoll enthält keine Inhalte, Titel oder Tokens: Personen erscheinen als pseudonyme Kennung, Adressen nur als gekürzter Hash. Jeder Aufruf dieser Seite wird selbst protokolliert.</p>

<h2>Auffälligkeiten der letzten 24 Stunden</h2>
<?php if (!$summary): ?><p class="meta">Keine Fehler oder Verweigerungen.</p><?php else: ?>
<ul class="app-list"><?php foreach ($summary as $s): ?><li><code><?= V::e($s['type']) ?></code> · <?= V::e($out[$s['outcome']]) ?> · <strong><?= (int) $s['n'] ?>×</strong></li><?php endforeach; ?></ul>
<?php endif; ?>

<h2>Ereignisse</h2>
<form method="get" action="/audit" class="inline-form">
  <label>Typ beginnt mit <input class="field" name="type" value="<?= V::e($filter['type']) ?>" maxlength="60" placeholder="z. B. workflow."></label>
  <label>Ergebnis <select class="field" name="outcome"><option value="">alle</option><?php foreach ($out as $k => $v): ?><option value="<?= V::e($k) ?>"<?= $filter['outcome'] === $k ? ' selected' : '' ?>><?= V::e($v) ?></option><?php endforeach; ?></select></label>
  <label>Person (Kennung) <input class="field" name="actor" value="<?= V::e($filter['actor']) ?>" maxlength="64"></label>
  <label>Von <input class="field" type="date" name="from" value="<?= V::e($filter['from']) ?>"></label>
  <label>Bis <input class="field" type="date" name="to" value="<?= V::e($filter['to']) ?>"></label>
  <button class="btn btn-primary" type="submit">Filtern</button>
  <a class="btn" href="/audit">Zurücksetzen</a>
</form>
<p><a class="btn" href="/audit/export.csv<?= $q ? '?' . V::e(http_build_query($q)) : '' ?>" download>Als CSV exportieren</a> <span class="meta">(aktueller Filter, höchstens <?= number_format(AuditReader::EXPORT_MAX, 0, ',', '.') ?> Zeilen, Semikolon-getrennt; der Export wird protokolliert)</span></p>
<?php if (!$rows): ?><p class="meta">Keine Ereignisse für diesen Filter.</p><?php else: ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="Audit-Ereignisse">
<table class="checks">
  <thead><tr><th>Zeit</th><th>Typ</th><th>Ergebnis</th><th>Person</th><th>Objekt</th><th>Adresse (Hash)</th><th>Detail</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= V::e(V::dateTime($r['at_utc'])) ?></td><td><code><?= V::e($r['type']) ?></code></td><td><?= V::e($out[$r['outcome']] ?? $r['outcome']) ?></td>
      <td><code><?= V::e($r['actor_oid'] ?? '–') ?></code></td><td><code><?= V::e($r['object_id'] ?? '–') ?></code></td><td><code><?= V::e($r['ip_hash'] ?? '–') ?></code></td><td><?= V::e($r['detail'] ?? '–') ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if ($next): ?><p><a class="btn" href="/audit?<?= V::e(http_build_query($q + ['before' => $next])) ?>">Ältere Ereignisse</a></p><?php endif; ?>
<?php endif; ?>
<p><a href="/workspace">← Arbeitsbereich</a></p>
