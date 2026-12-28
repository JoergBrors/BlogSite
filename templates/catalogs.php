<?php
use BlogSite\View as V;
?>
<h1>Catalogs</h1>
<?= V::render('_admin-nav', ['active' => 'catalogs']) ?>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?= V::render('_agent-offline', ['offline' => $offline ?? []]) ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Ein Catalog beschreibt, woher Informationen kommen, wie sie verarbeitet werden und wie lange Ergebnisse aufbewahrt werden. Er enthält weder Zugangsdaten noch Code. Neue Catalogs und ihre Quellen sind zunächst deaktiviert. Abruf und Verarbeitung laufen am Agent; auf dem Server liegen Definition, Ergebnisse und Historie. Ergebnisse werden nie automatisch veröffentlicht.</p></div></details>
<?php if (empty($catalogs)): ?><p class="meta">Noch keine Catalogs angelegt.</p><?php else: ?>
<?php $busy = false; foreach ($processing as $pp) { if (!empty($pp['queued']) || !empty($pp['running'])) { $busy = true; } } ?>
<?php if ($busy): ?><p class="meta" role="status" data-autoreload="8">Ein Abruf wartet oder läuft – die Seite aktualisiert sich automatisch alle 8 Sekunden.</p><?php endif; ?>
<div class="table-wrap" role="region" aria-label="Catalogs" tabindex="0"><table class="checks">
  <thead><tr><th>Catalog</th><th>Status</th><th>Ergebnisse</th><th>Verarbeitung</th><?php if (!empty($canManage)): ?><th>Abruf</th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($catalogs as $c): ?>
    <tr>
      <td><a href="/admin/catalogs/<?= V::e($c['catalog_key']) ?>"><strong><?= V::e($c['name']) ?></strong></a><br><span class="meta"><?= V::e($c['category']) ?> · <?= $c['visibility'] === 'public' ? 'öffentlich' : 'privat (keine Ergebnisse auf dem Server)' ?> · Version <?= (int) $c['current_version'] ?></span></td>
      <?php $ps = $processing[$c['catalog_key']] ?? null; ?>
      <?php
      if (!$c['enabled']) { $st = ['deaktiviert', 'Catalog ist ausgeschaltet.']; }
      elseif (!empty($ps['queued']) && empty($ps['running'])) { $st = [$ps['queued']['state'] === 'pending' ? 'in Warteschlange' : 'wird gestartet', 'Sofortabruf angefordert um ' . substr((string) $ps['queued']['since'], 11, 8) . ' UTC' . ($ps['queued']['state'] === 'pending' ? '; der Agent holt ihn bei der nächsten Synchronisation (ca. 20 s).' : '; der Agent hat ihn übernommen.') . (!empty($offline) ? ' Achtung: ein Agent ist offline, der Abruf wartet.' : '')]; }
      elseif (!$ps || $ps['runs'] < 1) { $st = ['wartet auf Agent', 'Noch kein Lauf gemeldet – Agent läuft nicht oder Catalog noch nicht abgerufen.']; }
      elseif (!empty($ps['running'])) { $st = ['läuft gerade', 'Abruf läuft: ' . implode(', ', array_column($ps['running'], 'source')) . ' (seit ' . substr((string) $ps['running'][0]['since'], 11, 8) . ' UTC, Runtime ' . $ps['running'][0]['runtime'] . ').']; }
      elseif (!empty($offline)) { $st = ['Agent offline', 'Die Runtime ' . implode(', ', array_column($offline, 'name')) . ' meldet sich nicht mehr; der Abruf ruht, bis der Agent wieder läuft.']; }
      elseif ($ps['failing'] > 0) { $st = ['Fehler (' . (int) $ps['failing'] . ')', 'Mindestens eine Quelle meldete beim letzten Lauf einen Fehler; Details im Reiter Status.']; }
      elseif ($ps['next_at'] && strtotime((string) $ps['next_at'] . ' UTC') < time() - 900) { $st = ['überfällig', 'Der geplante Abruf ist seit über 15 Minuten fällig – Agent prüfen.']; }
      elseif ($ps['runs24'] < 1) { $st = ['ruhig', 'Seit 24 Stunden kein Lauf.']; }
      else { $st = ['läuft', 'Letzter Lauf ohne Fehler, nächster Abruf geplant.']; }
      ?>
      <td><strong><?= V::e($st[0]) ?></strong><br><span class="meta"><?= V::e($st[1]) ?></span></td>
      <td><?= (int) $c['records'] ?><br><span class="meta">Aufbewahrung <?= (int) $c['retention_days'] ?> Tage</span></td>
      <td><?php if ($ps && $ps['runs'] > 0): ?><a href="/admin/catalogs/<?= V::e($c['catalog_key']) ?>?tab=status"><?= (int) $ps['runs'] ?> Läufe</a> (<?= (int) $ps['runs24'] ?> in 24 h)<br><span class="meta">zuletzt <?= V::e(substr((string) $ps['last_at'], 0, 16)) ?> UTC<?= $ps['next_at'] ? ' · nächster ' . V::e(substr((string) $ps['next_at'], 0, 16)) . ' UTC' : '' ?><?= $ps['failing'] ? ' · ' . (int) $ps['failing'] . ' Quelle(n) mit Fehler' : '' ?></span><?php if (!empty($ps['lookup_sources'])): ?><br><span class="meta"><?= (int) $ps['open_keys'] > 0 ? '<strong>' . (int) $ps['open_keys'] . '</strong> Lookup-Kennung(en) offen' : 'alle Lookups abgearbeitet' ?></span><?php endif; ?><?php else: ?><span class="meta"><?= $c['enabled'] ? 'noch kein Lauf gemeldet' : '–' ?></span><?php endif; ?></td>
      <?php if (!empty($canManage)): ?><td><?php if ($c['enabled'] && !empty($ps['queued'])): ?><span class="meta">angefordert …</span><?php elseif ($c['enabled']): ?><form method="post" action="/admin/catalogs/ausfuehren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="key" value="<?= V::e($c['catalog_key']) ?>"><button class="btn" type="submit">Jetzt ausführen</button></form><?php else: ?><span class="meta">–</span><?php endif; ?></td><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<?php if (!empty($canManage) && !empty($templates)): ?>
<details class="help"><summary>Template-Bibliothek (<?= count($templates) ?> Vorlagen)</summary><div class="help-body">
<p class="meta">Mitgelieferte Vorlagen mit real geprüften Quellen (Stand siehe <code>docs/CATALOG-SOURCES.md</code>). Beim Übernehmen bleiben Catalog und alle Quellen deaktiviert; Nutzungsbedingungen und Abruflimits der Anbieter prüfst du vor dem Aktivieren.</p>
<table class="checks">
  <thead><tr><th>Vorlage</th><th>Quellen</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($templates as $t): ?>
    <tr><td><strong><?= V::e($t['name']) ?></strong><br><span class="meta"><?= V::e($t['description']) ?></span></td><td><?= count($t['sources']) ?></td>
      <td><form method="post" action="/admin/catalogs/vorlage" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="key" value="<?= V::e($t['id']) ?>"><button class="btn" type="submit">Übernehmen</button></form></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div></details>
<?php endif; ?>
<?php if (!empty($canManage)): ?>
<details class="help"><summary>Catalog importieren oder anlegen</summary><div class="help-body">
<form method="post" action="/admin/catalogs/vorschau" enctype="multipart/form-data" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Format <select class="field" name="format"><?php foreach (\BlogSite\Catalog\CatalogImport::FORMATS as $k => $l): ?><option value="<?= V::e($k) ?>"><?= V::e($l) ?></option><?php endforeach; ?></select></label>
     <label>Modus <select class="field" name="mode"><?php foreach (\BlogSite\Catalog\CatalogImport::MODES as $k => $l): ?><option value="<?= V::e($k) ?>"><?= V::e($l) ?></option><?php endforeach; ?></select></label></p>
  <p><label>Datei <input class="field" type="file" name="file" accept=".json,.opml,.xml,.csv"></label> oder</p>
  <p><label>Inhalt einfügen<br><textarea class="field" name="raw" rows="10" cols="80" maxlength="300000" placeholder='{"id":"mein-catalog","name":"Mein Catalog","sources":[{"id":"quelle-a","type":"rss","url":"https://example.org/feed.xml","trust":"official"}]}'></textarea></label></p>
  <details class="help"><summary>Zusatzangaben für OPML/CSV und Kopien</summary>
    <p><label>Catalog-ID (OPML/CSV)<br><input class="field" name="imp_id" maxlength="60" pattern="[a-z0-9][a-z0-9.\-]{2,59}"></label></p>
    <p><label>Name (OPML/CSV)<br><input class="field" name="imp_name" maxlength="80"></label></p>
    <p><label>Neue ID (nur „Als Kopie anlegen“)<br><input class="field" name="new_id" maxlength="60" pattern="[a-z0-9][a-z0-9.\-]{2,59}"></label></p></details>
  <p class="meta">Zugangsdaten, Skripte und Befehle werden abgelehnt. Quellen starten deaktiviert. Du siehst erst eine Vorschau mit den Änderungen.</p>
  <button class="btn btn-primary" type="submit">Vorschau</button> <a class="btn" href="/admin/catalogs/export">Alle exportieren (Bundle)</a>
</form>
</div></details>
<?php endif; ?>
<details class="help"><summary>Quellenregister (<?= count($registry ?? []) ?>)</summary><div class="help-body">
<p class="meta">Jede Quelle (Typ + Adresse) steht einmal im Register und kann von mehreren Catalogs genutzt werden; der Agent ruft sie je Zyklus nur einmal ab. Externe Informationen kommen ausschließlich über Catalogs.</p>
<?php if (empty($registry)): ?><p class="meta">Noch keine Quellen.</p><?php else: ?>
<table class="checks"><thead><tr><th>Quelle</th><th>Typ</th><th>Vertrauen</th><th>Prüfstatus</th><th>Catalogs</th></tr></thead><tbody>
<?php foreach ($registry as $q): ?><tr><td><code><?= V::e($q['url']) ?></code></td><td><?= V::e($q['type']) ?></td><td><?= V::e($q['trust']) ?></td><td><?= V::e(['verified' => 'geprüft', 'failed' => 'fehlgeschlagen'][$q['check_status']] ?? 'ungeprüft') ?></td><td><?= V::e(implode(', ', $q['catalogs'])) ?></td></tr><?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</div></details>
<p><a href="/admin">← Administration</a></p>
