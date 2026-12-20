<?php
use BlogSite\View as V;

/** @var array<string,mixed> $w @var array<string,mixed> $def @var list<array<string,mixed>> $versions @var list<array<string,mixed>> $assignments */
$key = (string) $w['workload_key'];
$state = ['active' => 'aktiv', 'pending' => 'wartet auf Übergabe', 'handover' => 'wird abgegeben', 'released' => 'beendet'];
$open = array_values(array_filter($assignments, static fn($a) => $a['state'] !== 'released'));
?>
<h1>Komponente: <?= V::e($w['name']) ?></h1>
<?= V::render('_admin-nav', ['active' => 'komponenten']) ?>
<p><a href="/admin/komponenten">← Alle Komponenten</a></p>
<?php foreach (\BlogSite\Connect\Hints::health($def) as $code): $h = \BlogSite\Connect\Hints::describe($code); ?>
<div class="notice" role="alert"><strong>⚠ <?= V::e($h['title']) ?></strong><br>Die Komponente führt keine Läufe aus und verursacht keine Kosten, bis das behoben ist. <a href="<?= V::e($h['link']) ?>"><?= V::e($h['action']) ?></a></div>
<?php endforeach; ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<section class="mc-panel" data-panel="uebersicht" data-title="Übersicht">
<h2>Zuweisung</h2>
<?php if ($open): ?><ul class="app-list"><?php foreach ($open as $a): ?><li><strong><?= V::e($a['conn_name']) ?></strong> – <?= V::e($state[$a['state']] ?? $a['state']) ?> (Epoche <?= (int) $a['epoch'] ?>)</li><?php endforeach; ?></ul>
<?php else: ?><p class="meta">Nicht zugewiesen: Die Komponente läuft nirgends.</p><?php endif; ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/zuweisen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Runtime <select class="field" name="connection" required><?php foreach ($runtimes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label></p>
  <p class="meta">Läuft die Komponente schon auf einer anderen Runtime, beendet diese zuerst den laufenden Lauf und meldet „freigegeben“; erst dann startet die neue (kein doppelter Zeitplan).</p>
  <p><label><input type="checkbox" name="force" value="1"> Sofort erzwingen, ohne auf die bisherige Runtime zu warten (nur bei dauerhaft ausgefallener Runtime; ein laufender Lauf könnte doppelt entstehen)</label></p>
  <p><button class="btn btn-primary" type="submit">Zuweisen</button></p>
</form>
<?php if ($open): ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/abziehen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Von der Runtime entfernen</button></form>
<?php endif; ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= (int) $w['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $w['enabled'] ? 'Deaktivieren (pausiert auf der Runtime)' : 'Aktivieren' ?></button></form>

<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/ausfuehren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit"<?= $open ? '' : ' disabled' ?>>Jetzt ausführen</button></form>
<p class="meta">„Jetzt ausführen“ veranlasst nur die Runtime zu einem Lauf; veröffentlicht wird nie automatisch.</p>
</section>

<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/speichern" class="stack" data-dirty id="konfiguration">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="80" required value="<?= V::e($w['name']) ?>"></label></p>
  <?= V::render('_workload-fields', ['def' => $def, 'providers' => $providers, 'recipientList' => $recipientList ?? []]) ?>
  <p class="mc-sticky"><button class="btn btn-primary" type="submit">Neue Version speichern</button> <a class="btn" href="/admin/komponenten/<?= V::e($key) ?>">Abbrechen</a></p>
</form>

<section class="mc-panel" data-panel="versionen" data-title="Versionen">
<h2>Versionen</h2>
<table class="checks"><thead><tr><th>Version</th><th>Geändert</th><th>Prüfsumme</th></tr></thead><tbody>
<?php foreach ($versions as $v): ?><tr><td><?= (int) $v['version_no'] ?><?= (int) $v['version_no'] === (int) $w['current_version'] ? ' (aktuell)' : '' ?></td><td><?= V::e(V::dateTime($v['created_at'])) ?></td><td><code><?= V::e(substr((string) $v['checksum'], 0, 12)) ?>…</code></td></tr><?php endforeach; ?>
</tbody></table>
</section>
