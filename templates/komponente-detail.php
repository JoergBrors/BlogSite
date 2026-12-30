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
<?php if (!empty($w['archived_at'])): ?>
<p class="notice" role="status">Diese Komponente ist archiviert.</p>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/wiederherstellen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Wiederherstellen</button></form>
<?php else: ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/archivieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Archivieren</button></form>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/duplizieren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><label class="mc-help">Neue Kennung <input class="field mc-short" name="new_key" maxlength="27" pattern="[a-z0-9][a-z0-9\-]{1,26}" required></label> <button class="btn" type="submit">Duplizieren</button></form>
<?php endif; ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <label class="mc-check"><input type="checkbox" name="confirm" value="1" required> Endgültig löschen (nicht rückgängig zu machen)</label>
  <?php if ($open): ?><label class="mc-check"><input type="checkbox" name="force" value="1" required> Runtime muss nicht mehr freigeben (sofort lösen; sinnvoll, wenn sie die Konfiguration ablehnt oder ausgefallen ist)</label><?php endif; ?>
  <button class="btn" type="submit">Löschen</button></form>
<?php if ($open): ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/abziehen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Von der Runtime entfernen</button></form>
<?php endif; ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/aktiv" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="on" value="<?= (int) $w['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= (int) $w['enabled'] ? 'Deaktivieren (pausiert auf der Runtime)' : 'Aktivieren' ?></button></form>

<?php if (($def['component'] ?? '') === 'research'): ?>
<a class="btn" href="/admin/komponenten/<?= V::e($key) ?>/vorlage.json" download>Als Vorlage exportieren (JSON)</a>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/einreichen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Zur Veröffentlichung einreichen</button></form>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/veroeffentlichen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit" title="Nur Administratoren: macht Aufgabe, Anweisungen, Profil und Catalogs ohne Anmeldung abrufbar">Öffentlich bereitstellen</button></form>
<?php endif; ?>
<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/ausfuehren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit"<?= $open ? '' : ' disabled' ?>>Jetzt ausführen</button></form>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">„Jetzt ausführen“ veranlasst nur die Runtime zu einem Lauf; veröffentlicht wird nie automatisch.</p></div></details>
</section>

<form method="post" action="/admin/komponenten/<?= V::e($key) ?>/speichern" class="stack" data-dirty id="konfiguration">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="80" required value="<?= V::e($w['name']) ?>"></label></p>
  <?= V::render('_workload-fields', [ 'wkey' => (string) ($key ?? ''), 'catalogChoices' => $catalogChoices ?? [],'def' => $def, 'providers' => $providers, 'recipientList' => $recipientList ?? [], 'mcpChoices' => $mcpChoices ?? [], 'mcpReported' => $mcpReported ?? [],  'modelChecks' => $modelChecks ?? []]) ?>
  <p class="mc-sticky"><button class="btn btn-primary" type="submit">Neue Version speichern</button> <a class="btn" href="/admin/komponenten/<?= V::e($key) ?>">Abbrechen</a></p>
</form>

<section class="mc-panel" data-panel="versionen" data-title="Versionen">
<h2>Versionen</h2>
<table class="checks"><thead><tr><th>Version</th><th>Geändert</th><th>Prüfsumme</th></tr></thead><tbody>
<?php foreach ($versions as $v): ?><tr><td><?= (int) $v['version_no'] ?><?= (int) $v['version_no'] === (int) $w['current_version'] ? ' (aktuell)' : '' ?></td><td><?= V::e(V::dateTime($v['created_at'])) ?></td><td><code><?= V::e(substr((string) $v['checksum'], 0, 12)) ?>…</code></td></tr><?php endforeach; ?>
</tbody></table>
</section>

<?php $eur = static fn(int $c): string => number_format($c / 100, 2, ',', '.') . ' €'; $stL = ['queued' => 'wartet', 'leased' => 'läuft', 'running' => 'läuft', 'retry_wait' => 'wartet auf Wiederholung', 'succeeded' => 'erfolgreich', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen']; ?>
<section class="mc-panel" data-panel="historie" data-title="Laufhistorie">
<h2>Laufhistorie</h2>
<?php $rqL = ['pending' => 'Angefordert – wartet auf den Agent (holt Befehle etwa alle 20 Sekunden ab)', 'delivered' => 'Vom Agent abgeholt – wird gestartet', 'expired' => 'Nicht abgeholt und abgelaufen – ist der Agent aktiv?']; $rqOpen = false; ?>
<?php if (!empty($hist['requests'])): ?>
<h3>Angeforderte Läufe (letzte 24 Stunden)</h3>
<div class="table-scroll"><table class="checks"><thead><tr><th>Angefordert</th><th>Status</th><th>Abgeholt</th><th>Bestätigt</th></tr></thead><tbody>
<?php foreach ($hist['requests'] as $q): $open = in_array($q['status'], ['pending', 'delivered'], true); $rqOpen = $rqOpen || $open;
  $txt = $rqL[$q['status']] ?? ((string) $q['result_code'] === 'ok' ? 'Vom Agent angenommen – der Lauf erscheint unten' : 'Vom Agent abgelehnt: ' . (\BlogSite\Connect\Hints::label((string) $q['result_code']) ?: (string) $q['result_code'])); ?>
  <tr><td><?= V::e(V::dateTime($q['created_at'])) ?></td><td><?= $open ? '<strong>' . V::e($txt) . '</strong>' : V::e($txt) ?></td><td><?= $q['delivered_at'] ? V::e(V::dateTime($q['delivered_at'])) : '–' ?></td><td><?= $q['acked_at'] ? V::e(V::dateTime($q['acked_at'])) : '–' ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php if ($rqOpen): ?><p class="meta" role="status" data-autoreload="10">Die Seite aktualisiert sich automatisch, solange ein Lauf angefordert ist.</p><?php endif; ?>
<h3>Läufe</h3>
<?php endif; ?>
<?php if (!$hist['jobs']): ?><p class="meta">Noch keine gemeldeten Läufe.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Start</th><th>Auslöser</th><th>Ergebnis</th><th>Fehlercode</th><th>Kosten</th></tr></thead><tbody>
<?php foreach ($hist['jobs'] as $j): ?><tr><td><?= V::e(V::dateTime($j['created_at'])) ?></td><td><?= $j['trigger_kind'] === 'manual' ? 'manuell' : 'Zeitplan' ?></td><td><?= V::e($stL[$j['state']] ?? $j['state']) ?></td><td><?= V::e(\BlogSite\Connect\Hints::label((string) ($j['error_code'] ?? '')) ?: '–') ?></td><td><?= $j['cost_cents'] === null ? 'unbekannt' : V::e($eur((int) $j['cost_cents'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
</section>
<section class="mc-panel" data-panel="token" data-title="Token-Größe">
<h2>Token-Größe</h2>
<?php $tk = $tokens ?? ['runs' => 0]; $nf = static fn($v) => $v === null ? '–' : number_format((int) $v, 0, ',', '.'); $gp = static fn($v) => $v === null ? 'noch nicht berechenbar (ab 4 Läufen)' : ($v > 0 ? '+' : '') . number_format((float) $v, 1, ',', '.') . ' %'; ?>
<?php if ((int) $tk['runs'] === 0): ?><p class="meta">Noch keine gemessenen Token gemeldet. Gemessene Werte kommen ab Agent 0.2.4 mit jedem erfolgreichen KI-Lauf; fehlgeschlagene Läufe stehen im Betriebsprotokoll des Agents.</p><?php else: ?>
<div class="table-scroll"><table class="checks"><thead><tr><th>Größe</th><th>Zuletzt</th><th>Maximum</th><th>Wachstum</th></tr></thead><tbody>
<tr><td>Eingabe (Token)</td><td><?= $nf($tk['in_last']) ?></td><td><?= $nf($tk['in_max']) ?></td><td><?= V::e($gp($tk['in_growth_pct'])) ?></td></tr>
<tr><td>Ausgabe (Token)</td><td><?= $nf($tk['out_last']) ?></td><td><?= $nf($tk['out_max']) ?></td><td><?= V::e($gp($tk['out_growth_pct'])) ?></td></tr>
</tbody></table></div>
<p class="meta">Ausgabelimit zuletzt: <?= $nf($tk['limit']) ?><?= $tk['limit_used_pct'] !== null ? ' · größte Ausgabe nutzt ' . (int) $tk['limit_used_pct'] . ' % des Limits' : '' ?><?= $tk['est_last'] !== null ? ' · Schätzung des Kontexts im letzten Lauf: ' . $nf($tk['est_last']) : '' ?> · Grundlage: die letzten <?= (int) $tk['runs'] ?> gemeldeten Läufe</p>
<?php if ($tk['limit_used_pct'] !== null && (int) $tk['limit_used_pct'] >= 90): ?><div class="notice" role="status">Die größte Ausgabe nutzt mehr als 90 % des Limits. Artikel dieser Größe werden leicht abgeschnitten; Tiefe erhöhen oder den Kapitelmodus verwenden.</div><?php endif; ?>
<?php endif; ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Gemessen heißt: vom KI-Anbieter gemeldet, nicht geschätzt. Wachstum vergleicht das Mittel der neueren Hälfte mit dem der älteren Hälfte der letzten 30 Läufe. Läufe ohne Meldung zählen nicht mit.</p></div></details>
</section>
<section class="mc-panel" data-panel="kosten" data-title="Kosten">
<h2>Kosten</h2>
<div class="table-scroll"><table class="checks"><thead><tr><th>Zeitraum</th><th>Erfolgreiche Läufe</th><th>Gemessen</th><th>Ohne Kostenangabe</th><th>Geschätzt (nur Läufe ohne Angabe)</th></tr></thead><tbody>
<?php foreach (['today' => 'Heute', 'month' => 'Dieser Monat', 'all' => 'Gesamt'] as $k => $l): $c = $hist['cost'][$k]; ?><tr><td><?= $l ?></td><td><?= (int) $c['runs'] ?></td><td><?= V::e($eur($c['known'])) ?></td><td><?= (int) $c['unknown'] ?></td><td><?= $c['estimated'] === null ? 'nicht verfügbar' : '≈ ' . V::e($eur($c['estimated'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">„Gemessen“ sind nur von der Runtime gemeldete Kosten. Die Schätzung nutzt den Durchschnitt der gemessenen Läufe und ist nie Teil der gemessenen Summe; ohne gemessene Läufe gibt es keine Schätzung.</p></div></details>
</section>
