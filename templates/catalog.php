<?php
use BlogSite\View as V;

$def = $c['definition'];
$tabs = ['uebersicht' => 'Übersicht', 'quellen' => 'Quellen', 'regeln' => 'Regeln', 'ergebnisse' => 'Ergebnisse', 'status' => 'Status & Warteschlange', 'pruefung' => 'Prüfung', 'anreicherung' => 'Anreicherung', 'versionen' => 'Versionen', 'definition' => 'Definition'];
$base = '/admin/catalogs/' . $key;
$hidden = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '"><input type="hidden" name="key" value="' . V::e($key) . '">';
?>
<h1><?= V::e($def['name'] ?? $key) ?></h1>
<?= V::render('_admin-nav', ['active' => 'catalogs']) ?>
<?= V::render('_flash', ['message' => $message ?? null, 'ok' => $ok ?? true]) ?>
<?= V::render('_agent-offline', ['offline' => $offline ?? []]) ?>
<p class="meta"><code><?= V::e($key) ?></code> · Version <?= (int) $c['version_no'] ?> · <?= ($def['visibility'] ?? 'public') === 'public' ? 'öffentlich' : 'privat' ?> · <?= $c['enabled'] ? 'aktiv' : 'deaktiviert' ?></p>
<nav class="tabs" aria-label="Catalog-Bereiche">
  <?php foreach ($tabs as $t => $label): ?><a class="btn<?= $tab === $t ? ' btn-primary' : '' ?>" href="<?= $base ?>?tab=<?= V::e($t) ?>"<?= $tab === $t ? ' aria-current="page"' : '' ?>><?= V::e($label) ?></a> <?php endforeach; ?>
</nav>

<?php if ($tab === 'uebersicht'): ?>
  <p><?= V::e($def['description'] ?? '') ?></p>
  <ul>
    <li>Quellen: <?= count($def['sources'] ?? []) ?> (aktiv: <?= count(array_filter($def['sources'] ?? [], static fn($s) => !empty($s['enabled']))) ?>)</li>
    <li>Verarbeitung: <?= V::e(implode(' → ', array_map(static fn($p) => $p['type'], $def['processing'] ?? [])) ?: 'keine Schritte') ?></li>
    <?php if (!empty($queuedFetch)): ?><li><span class="meta" role="status" data-autoreload="8">Die Seite aktualisiert sich automatisch, solange der Abruf wartet.</span></li><?php endif; ?>
    <?php if (!empty($canManage) && $c['enabled']): ?><li><form method="post" action="/admin/catalogs/ausfuehren" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="key" value="<?= V::e($key) ?>"><input type="hidden" name="back" value="detail"><?php if (!empty($queuedFetch)): ?><strong role="status">In Warteschlange</strong> <span class="meta">angefordert um <?= V::e(substr((string) $queuedFetch['since'], 11, 8)) ?> UTC (<?= $queuedFetch['state'] === 'pending' ? 'wartet auf die nächste Synchronisation des Agents' : 'vom Agent übernommen' ?>)<?= !empty($offline) ? ' – Achtung: ein Agent ist offline' : '' ?>.</span><?php else: ?><button class="btn" type="submit">Jetzt ausführen</button> <span class="meta">Der Agent ruft alle aktiven Quellen sofort ab (bei der nächsten Synchronisation).</span><?php endif; ?></form></li><?php endif; ?>
    <li>Agent-Status: <?php if (empty($agentStatus)): ?>noch kein Abruf eines Agenten<?= $c['enabled'] ? '' : ' (Catalog ist deaktiviert)' ?>. Details im Tab „Prüfung“.<?php else: ?>
      <ul><?php foreach ($agentStatus as $a): ?><li><strong><?= V::e($a['runtime']) ?></strong>: letzter Abruf <?= V::e($a['last_at']) ?> UTC · <?= (int) $a['sources'] ?> Quelle(n)<?= $a['failing'] > 0 ? ', <strong>' . (int) $a['failing'] . ' mit Fehler</strong>' : ', alle in Ordnung' ?><?= $a['drift'] ? ', Schemaänderung erkannt' : '' ?> · nächster Abruf <?= $a['next_at'] ? ($a['reported'] ? 'frühestens ' : 'ca. ') . V::e($a['next_at']) . ' UTC' . ($a['reported'] ? ' (vom Agent gemeldet)' : ' (geschätzt)') : 'nicht geplant (Catalog deaktiviert)' ?></li><?php endforeach; ?></ul><?php endif; ?></li>
    <li>Freigabe: manuell – nie automatische Veröffentlichung</li>
  </ul>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/aktiv" class="inline"><?= $hidden ?><input type="hidden" name="on" value="<?= $c['enabled'] ? '0' : '1' ?>"><button class="btn" type="submit"><?= $c['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form>
  <a class="btn" href="<?= $base ?>/export">Exportieren (.catalog.json)</a> <a class="btn" href="<?= $base ?>/export?format=opml">OPML</a> <a class="btn" href="<?= $base ?>/export?format=csv">CSV</a>
  <h2>Catalog löschen</h2>
  <form method="post" action="/admin/catalogs/loeschen" class="stack"><?= $hidden ?>
    <p><label>Zur Bestätigung die ID <code><?= V::e($key) ?></code> eingeben <input class="field" name="confirm" required maxlength="60" autocomplete="off"></label> <button class="btn" type="submit">Endgültig löschen</button></p>
    <p class="meta">Entfernt den Catalog mit allen Versionen, Ergebnissen und Anreicherungen. Das lässt sich nicht rückgängig machen; zuvor exportieren.</p>
  </form>
  <h2>Deep Links (Referenzen vertiefen)</h2>
  <?php $lp = $def['linkPolicy'] ?? ['enabled' => false, 'hosts' => [], 'paths' => [], 'types' => ['html'], 'maxLinks' => 2, 'maxBytes' => 1000000]; ?>
  <p class="meta">Der Agent ruft Links neuer Einträge nur von hier freigegebenen Hosts ab (jede Weiterleitung wird erneut geprüft, keine internen Adressen). Neue Hosts brauchen diese ausdrückliche Freigabe; Fehler erscheinen unten als Wissenslücke.</p>
  <form method="post" action="/admin/catalogs/linkrichtlinie" class="stack"><?= $hidden ?>
    <p><label class="mc-check"><input type="checkbox" name="enabled" value="1"<?= !empty($lp['enabled']) ? ' checked' : '' ?>> Deep Links abrufen</label></p>
    <p><label>Erlaubte Hosts (einer je Zeile)<br><textarea class="field" name="hosts" rows="3" maxlength="2000"><?= V::e(implode("\n", $lp['hosts'])) ?></textarea></label></p>
    <p><label>Erlaubte Pfadanfänge (optional, einer je Zeile)<br><textarea class="field" name="paths" rows="2" maxlength="1000"><?= V::e(implode("\n", $lp['paths'])) ?></textarea></label></p>
    <p><label>Exakte Pfade (optional, einer je Zeile)<br><textarea class="field" name="exactPaths" rows="2" maxlength="1000"><?= V::e(implode("\n", $lp['exactPaths'] ?? [])) ?></textarea></label></p>
    <p><label>Ausgeschlossene Pfadanfänge (einer je Zeile)<br><textarea class="field" name="exclude" rows="2" maxlength="1000"><?= V::e(implode("\n", $lp['exclude'] ?? [])) ?></textarea></label></p>
    <p><label>Ausgeschlossene Textbausteine im Pfad oder Linktext, z. B. andere Rennklassen (einer je Zeile)<br><textarea class="field" name="excludePatterns" rows="2" maxlength="1000"><?= V::e(implode("\n", $lp['excludePatterns'] ?? [])) ?></textarea></label></p>
    <?php if (!empty($lp['prefer']) || !empty($lp['classify']) || isset($lp['maxDepth'])): ?><p class="meta">Weitere Angaben (Priorisierung „prefer“, Klassifikation „classify“, Budgets) bleiben beim Speichern erhalten; bearbeitet werden sie in der Definition oder per MCP (<code>catalog_capabilities</code> beschreibt alle Felder als Schema).</p><?php endif; ?>
    <p>Dokumenttypen: <?php foreach (['html' => 'HTML', 'json' => 'JSON', 'text' => 'Text', 'markdown' => 'Markdown', 'pdf' => 'PDF (application/pdf)'] as $k => $l): ?><label class="mc-check"><input type="checkbox" name="types[]" value="<?= $k ?>"<?= in_array($k, $lp['types'], true) ? ' checked' : '' ?>> <?= $l ?></label> <?php endforeach; ?></p>
    <p><label>Links je Eintrag (1–5) <input class="field" type="number" name="maxLinks" min="1" max="5" value="<?= (int) $lp['maxLinks'] ?>"></label> <label>Höchstgröße (Bytes) <input class="field" type="number" name="maxBytes" min="50000" max="2000000" value="<?= (int) $lp['maxBytes'] ?>"></label></p>
    <button class="btn btn-primary" type="submit">Link-Richtlinie speichern</button>
  </form>
  <?php if (!empty($gaps)): ?><h3>Wissenslücken (nicht abrufbare Referenzen)</h3>
  <table class="checks"><thead><tr><th>Adresse</th><th>Grund</th><th>Zeit (UTC)</th></tr></thead><tbody><?php foreach ($gaps as $g): ?><tr><td><code><?= V::e($g['url']) ?></code></td><td><?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $g['status'])) ?></td><td><?= V::e($g['fetched_at']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <h2>Aufbewahrung</h2>
  <p class="meta">Ergebnisse und Historie werden nach dieser Frist gelöscht (je Catalog). Aktuell würden <?= (int) $purgeable['records'] ?> Ergebnisse und <?= (int) $purgeable['revisions'] ?> Revisionen entfallen.</p>
  <form method="post" action="/admin/catalogs/frist" class="stack"><?= $hidden ?>
    <p><label>Ergebnisse (Tage, 1–730)<br><input class="field" type="number" name="retention_days" min="1" max="730" value="<?= (int) ($def['retention_days'] ?? 90) ?>" required></label></p>
    <p><label>Historie/Revisionen (Tage, 1–730)<br><input class="field" type="number" name="history_days" min="1" max="730" value="<?= (int) ($def['history_days'] ?? 90) ?>" required></label></p>
    <p><label><input type="checkbox" name="confirm" value="1"> Kürzere Frist bestätigen (Daten werden gelöscht)</label></p>
    <button class="btn btn-primary" type="submit">Speichern</button>
  </form>
  <form method="post" action="/admin/catalogs/bereinigen" class="inline"><?= $hidden ?><button class="btn" type="submit">Jetzt bereinigen</button></form>
  <?php endif; ?>

<?php elseif ($tab === 'quellen'): ?>
  <?php
  $actS = array_values(array_filter($def['sources'] ?? [], static fn($x) => !empty($x['enabled'])));
  $offS = array_values(array_filter($def['sources'] ?? [], static fn($x) => empty($x['enabled'])));
  ?>
  <h2>Aktive Quellen (<?= count($actS) ?>)</h2>
  <?php if (!$actS): ?><p class="meta">Keine aktive Quelle.</p><?php else: $grp = $actS; ?>
  <div class="table-wrap" role="region" aria-label="Quellen" tabindex="0"><table class="checks">
    <thead><tr><th>Quelle</th><th>Status</th><?php if (!empty($canManage)): ?><th>Aktion</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($grp as $s): ?>
      <tr><td><strong><?= V::e($s['name']) ?></strong><br><span class="meta"><?= V::e($s['type']) ?> · Vertrauen <?= V::e($s['trust']) ?> · <?= count($s['rules']['map'] ?? []) ?> Zuordnungen, <?= count($s['rules']['filter'] ?? []) ?> Filter</span><br><code><?= V::e($s['url']) ?></code></td><td><strong><?= !empty($s['enabled']) ? 'aktiv' : 'deaktiviert' ?></strong><br><span class="meta"><?php
          $last = null;
          foreach ($checks as $ch) { if (!$ch['done']) { continue; } foreach ($ch['rows'] as $x) { if ($x['i'] === $s['id']) { $last = [$ch['at'], $x]; break 2; } } }
          if (!$last): ?>ungeprüft<?php elseif ($last[1]['c'] === 'ok' && (int) ($last[1]['n'] ?? 0) > 0): ?>✔ geprüft <?= V::e($last[0]) ?> (<?= (int) $last[1]['n'] ?> Einträge)<?php else: ?>✖ Prüfung <?= V::e($last[0]) ?>: <?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $last[1]['c'])) ?><?php endif; ?></span></td>
        <?php if (!empty($canManage)): ?><td><a class="btn" href="<?= $base ?>?tab=regeln&amp;src=<?= V::e($s['id']) ?>">Regeln</a> <form method="post" action="/admin/catalogs/quelle" class="inline"><?= $hidden ?><input type="hidden" name="source" value="<?= V::e($s['id']) ?>"><input type="hidden" name="on" value="<?= !empty($s['enabled']) ? '0' : '1' ?>"><button class="btn" type="submit"><?= !empty($s['enabled']) ? 'Deaktivieren' : 'Aktivieren' ?></button></form></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php if ($offS): $grp = $offS; ?>
  <details class="help"><summary>Deaktivierte Quellen (<?= count($offS) ?>) – werden nicht abgerufen und erscheinen sonst nirgends</summary><div class="help-body">
  <div class="table-wrap" role="region" aria-label="Quellen" tabindex="0"><table class="checks">
    <thead><tr><th>Quelle</th><th>Status</th><?php if (!empty($canManage)): ?><th>Aktion</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($grp as $s): ?>
      <tr><td><strong><?= V::e($s['name']) ?></strong><br><span class="meta"><?= V::e($s['type']) ?> · Vertrauen <?= V::e($s['trust']) ?> · <?= count($s['rules']['map'] ?? []) ?> Zuordnungen, <?= count($s['rules']['filter'] ?? []) ?> Filter</span><br><code><?= V::e($s['url']) ?></code></td><td><strong><?= !empty($s['enabled']) ? 'aktiv' : 'deaktiviert' ?></strong><br><span class="meta"><?php
          $last = null;
          foreach ($checks as $ch) { if (!$ch['done']) { continue; } foreach ($ch['rows'] as $x) { if ($x['i'] === $s['id']) { $last = [$ch['at'], $x]; break 2; } } }
          if (!$last): ?>ungeprüft<?php elseif ($last[1]['c'] === 'ok' && (int) ($last[1]['n'] ?? 0) > 0): ?>✔ geprüft <?= V::e($last[0]) ?> (<?= (int) $last[1]['n'] ?> Einträge)<?php else: ?>✖ Prüfung <?= V::e($last[0]) ?>: <?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $last[1]['c'])) ?><?php endif; ?></span></td>
        <?php if (!empty($canManage)): ?><td><a class="btn" href="<?= $base ?>?tab=regeln&amp;src=<?= V::e($s['id']) ?>">Regeln</a> <form method="post" action="/admin/catalogs/quelle" class="inline"><?= $hidden ?><input type="hidden" name="source" value="<?= V::e($s['id']) ?>"><input type="hidden" name="on" value="<?= !empty($s['enabled']) ? '0' : '1' ?>"><button class="btn" type="submit"><?= !empty($s['enabled']) ? 'Deaktivieren' : 'Aktivieren' ?></button></form></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  </div></details>
  <?php endif; ?>

<?php elseif ($tab === 'regeln'): ?>
  <h2>Regeln</h2>
  <p class="meta">Lege fest, aus welchen Feldern einer Quelle Titel, Adresse und Datum entstehen und was ausgeblendet wird. Nur Feldpfade und feste Filter – es wird kein Code ausgeführt. Die Runtime ruft die Quelle lesend ab; nichts wird gespeichert oder veröffentlicht.</p>
  <?php
  $lkList = []; $plain = [];
  foreach ($def['sources'] ?? [] as $s) { if (empty($s['enabled']) && $s['id'] !== $src) { continue; } if (!empty($s['lookup'])) { $lkList[] = $s; } else { $plain[] = $s; } }
  usort($lkList, static fn($x, $y) => ((int) ($x['lookup']['priority'] ?? 50)) <=> ((int) ($y['lookup']['priority'] ?? 50)));
  $srcBtn = static fn(array $s, string $extra = ''): string => '<a class="btn' . ($GLOBALS['__rbsrc'] === $s['id'] ? ' btn-primary' : '') . '"' . ($GLOBALS['__rbsrc'] === $s['id'] ? ' aria-current="page"' : '') . ' href="' . $GLOBALS['__rbbase'] . '?tab=regeln&amp;src=' . V::e($s['id']) . '">' . $extra . V::e($s['name']) . '</a>';
  $GLOBALS['__rbsrc'] = $src; $GLOBALS['__rbbase'] = $base;
  ?>
  <h3>Listenquellen <span class="meta">(liefern viele Einträge auf einmal)</span></h3>
  <p class="meta">Deaktivierte Quellen stehen hier nicht; ihre Regeln erreichst du im Reiter „Quellen“.</p>
  <nav class="rb-sources" aria-label="Listenquellen"><?php foreach ($plain as $s): ?><?= $srcBtn($s) ?><?php endforeach; ?></nav>
  <?php if ($lkList): ?>
  <h3>Lookups <span class="meta">(rufen je Kennung, z. B. CVE, einen Eintrag ab – in dieser Reihenfolge; ein Abbruch-Symbol ⛔ bedeutet „bei Fund keine weiteren Lookups“)</span></h3>
  <ol class="rb-sources rb-order" aria-label="Lookups in Reihenfolge"><?php foreach ($lkList as $s): ?><li><?= $srcBtn($s, '<span class="meta">Prio ' . (int) ($s['lookup']['priority'] ?? 50) . '</span> ') ?><?= !empty($s['lookup']['stopIfFound']) ? ' <span title="Bei Fund werden keine weiteren Lookups für diese Kennung ausgeführt">⛔</span>' : '' ?></li><?php endforeach; ?></ol>
  <?php endif; ?>
  <?php
  $cur = null;
  foreach ($def['sources'] ?? [] as $s) { if ($s['id'] === $src) { $cur = $s; } }
  ?>
  <?php if ($cur): $rules = $rbForm ?? ($cur['rules'] ?? []); $fl = $rb['fields'] ?? null; $pv = $rb['preview'] ?? null;
    $paths = []; if ($fl && $fl['done'] && ($fl['code'] ?? '') === 'ok') { foreach ((array) ($fl['data']['f'] ?? []) as $x) { if (is_array($x) && is_string($x['p'] ?? null)) { $paths[] = $x['p']; } } } ?>
  <h3><?= V::e($cur['name']) ?></h3>
  <?php if (!empty($canManage) && !empty($runtimes)): ?>
  <details class="help"<?= !empty($rb['fields']) ? ' open' : '' ?>><summary>1 · Felder der Quelle erkennen (optional, erleichtert die Auswahl)</summary>
  <form method="post" action="/admin/catalogs/regel-felder" class="rb-inline"><?= $hidden ?><input type="hidden" name="source" value="<?= V::e($src) ?>">
    <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $rt): ?><option value="<?= (int) $rt['id'] ?>"><?= V::e($rt['name']) ?></option><?php endforeach; ?></select></label>
       <button class="btn" type="submit">Felder erkennen</button></p>
  </form>
  <?php endif; ?>
  <?php if ($fl): ?>
    <?php if (!$fl['done']): ?><p class="meta">Felderkennung wartet auf den Agent (<?= V::e($fl['at']) ?>).</p>
    <?php elseif (($fl['code'] ?? '') !== 'ok'): ?><p class="meta">Felderkennung: <?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $fl['code'])) ?></p>
    <?php else: ?>
    <p class="meta">Erkannt am <?= V::e($fl['at']) ?> (<?= V::e($fl['runtime']) ?>): <?= (int) ($fl['data']['n'] ?? 0) ?> Einträge<?= !empty($fl['data']['l']) ? ', Liste <code>' . V::e((string) $fl['data']['l']) . '</code>' : '' ?>.</p>
    <table class="checks"><thead><tr><th>Feldpfad</th><th>Beispielwert</th></tr></thead><tbody>
      <?php foreach ((array) ($fl['data']['f'] ?? []) as $x): if (!is_array($x)) { continue; } ?><tr><td><code><?= V::e((string) ($x['p'] ?? '')) ?></code></td><td><?= V::e(mb_substr((string) ($x['v'] ?? ''), 0, 80)) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  <?php endif; ?>
  </details>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/regel-vorschau" class="rb-form"><?= $hidden ?><input type="hidden" name="source" value="<?= V::e($src) ?>">
    <datalist id="rb-paths"><?php foreach ($paths as $pth): ?><option value="<?= V::e($pth) ?>"><?php endforeach; ?></datalist>
    <fieldset><legend>2 · Was wird abgerufen?</legend>
    <?php if ($cur['type'] === 'json'): ?><p><label>Pfad zur Eintragsliste (JSON) <input class="field" name="items" list="rb-paths" maxlength="100" value="<?= V::e((string) ($rules['items'] ?? ($fl['data']['l'] ?? ''))) ?>"></label></p><?php endif; ?>
    <?php if ($cur['type'] === 'csv'): ?><p><label>Trennzeichen (CSV) <select class="field" name="delimiter"><?php foreach ([',' => 'Komma (Standard)', ';' => 'Semikolon', 'tab' => 'Tabulator', 'auto' => 'automatisch erkennen (mehrdeutig = Fehler)'] as $dv => $dl): ?><option value="<?= V::e($dv) ?>"<?= ((string) ($rules['delimiter'] ?? ',')) === $dv ? ' selected' : '' ?>><?= V::e($dl) ?></option><?php endforeach; ?></select></label></p><?php endif; ?>
    <?php if (!empty($cur['lookup'])): ?><p><label>Testkennung <input class="field" name="test_key" maxlength="40" value="<?= V::e((string) ($_SESSION['rb_key'] ?? ($cur['lookup']['sample'] ?? \BlogSite\Catalog\CatalogSchema::LOOKUP_KEYS[$cur['lookup']['keyType']] ?? ''))) ?>" pattern="[A-Za-z0-9-]{3,40}"></label>
      <span class="mc-help">Lookup-Quelle (<?= V::e($cur['lookup']['keyType']) ?>): Der Agent ruft die Adresse mit dieser Kennung ab. So lässt sich die Zuordnung ausprobieren und Fehler eingrenzen.</span></p><?php endif; ?>
    </fieldset>
    <?php if (!empty($cur['lookup'])): ?>
    <fieldset><legend>Lookup: Reihenfolge und Abbruch</legend>
      <p><label>Priorität (1 = zuerst, 100 = zuletzt) <input class="field" type="number" name="lk_priority" min="1" max="100" step="1" required value="<?= (int) ($cur['lookup']['priority'] ?? 50) ?>"></label>
        <span class="mc-help">Je Kennung (<?= V::e($cur['lookup']['keyType']) ?>) werden die Lookups von klein nach groß abgearbeitet.</span></p>
      <p><label class="mc-check"><input type="checkbox" name="lk_stop" value="1"<?= !empty($cur['lookup']['stopIfFound']) ? ' checked' : '' ?>> Bei Fund abbrechen: Hat diese Quelle die Kennung gefunden, fragen weniger priorisierte Lookups sie nicht mehr ab.</label></p>
    </fieldset>
    <?php endif; ?>
    <fieldset><legend>API-Schlüssel <span class="meta">(optional)</span></legend>
      <p><label>Name der Variable am Agent <input class="field" name="auth_secret" maxlength="40" autocomplete="off" spellcheck="false" pattern="[A-Za-z][A-Za-z0-9_]{1,30}_API_KEY" placeholder="z. B. NVD_API_KEY" value="<?= V::e((string) ($cur['auth']['envVar'] ?? '')) ?>"></label>
        <label>Header <select class="field" name="auth_header"><?php foreach (['apiKey', 'X-API-Key'] as $hn): ?><option<?= ($cur['auth']['header'] ?? 'apiKey') === $hn ? ' selected' : '' ?>><?= $hn ?></option><?php endforeach; ?></select></label></p>
      <p class="mc-help">Hier steht nur der <strong>Name</strong>, nie der Schlüssel. Den Schlüssel trägst du auf dem Rechner des Agents in <code>agent.env</code> ein: <code>NAME=…</code> und <code>NAME_HOSTS=api.beispiel.org</code> (Hosts, an die er gesendet werden darf; für <code>NVD_API_KEY</code> gilt services.nvd.nist.gov automatisch). Gesendet wird nur per https an diese Hosts.</p>
    </fieldset>
    <fieldset><legend>3 · Feldzuordnung <span class="meta">(leer = automatisch)</span></legend>
    <div class="rb-grid">
    <?php foreach (\BlogSite\Catalog\CatalogSchema::MAP_TARGETS as $t): ?>
      <p><label><?= V::e($t) ?> <input class="field" name="map[<?= V::e($t) ?>]" list="rb-paths" maxlength="100" autocomplete="off" spellcheck="false" pattern="[A-Za-z0-9_.\[\]|:@$-]*" title="Feldpfad, z. B. cve.id – Ersatzpfade mit |" value="<?= V::e((string) ($rules['map'][$t] ?? '')) ?>" placeholder="automatisch"></label></p>
    <?php endforeach; ?>
    </div>
    <p><label>references <input class="field" name="map[references]" list="rb-paths" maxlength="100" value="<?= V::e((string) ($rules['map']['references'] ?? '')) ?>" placeholder="z. B. cve.references[].url"></label>
      <span class="mc-help">Verweise (Deep Links): Pfad zu einer Liste von Adressen. Der Agent ruft sie nur ab, wenn die Link-Richtlinie des Catalogs den Host freigibt.</span></p>
    <p><label class="mc-check"><input type="checkbox" name="detect_links" value="1"<?= !empty($rules['detectLinks']) ? ' checked' : '' ?>> Links im Text der Zusammenfassung erkennen</label></p>
    </fieldset>
    <fieldset><legend>4 · Kennzahlen <span class="meta">(z. B. CVSS, EPSS – nur ausfüllen, was gebraucht wird)</span></legend>
    <datalist id="rb-names"><?php foreach (['cvss', 'cvss3', 'epss', 'percentile', 'priority', 'status', 'severity'] as $nm): ?><option value="<?= $nm ?>"><?php endforeach; ?></datalist>
    <?php $attrs = []; foreach ((array) ($rules['map'] ?? []) as $mk => $mv) { if (str_starts_with((string) $mk, 'attr:')) { $attrs[] = [substr((string) $mk, 5), $mv]; } } ?>
    <?php $na = 0; for ($i = 0; $i < 6; $i++) { if (($attrs[$i][0] ?? '') !== '') { $na = $i + 1; } } $na = min(6, $na + 1); for ($i = 0; $i < $na; $i++): ?><p class="rb-pair"><input class="field" name="attr_name[]" list="rb-names" maxlength="20" aria-label="Name der Kennzahl" placeholder="Name, z. B. cvss" pattern="[a-z][a-z0-9_]{0,19}" value="<?= V::e((string) ($attrs[$i][0] ?? '')) ?>"> <input class="field" name="attr_path[]" list="rb-paths" maxlength="100" aria-label="Feldpfad" placeholder="Feldpfad" value="<?= V::e((string) ($attrs[$i][1] ?? '')) ?>"></p><?php endfor; ?>
    </fieldset>
    <fieldset><legend>5 · Filter <span class="meta">(Einträge ausblenden, die nicht passen – leer lassen = keine)</span></legend>
    <?php $nf = 0; for ($i = 0; $i < 3; $i++) { if (!empty($rules['filter'][$i]['value'])) { $nf = $i + 1; } } $nf = min(3, $nf + 1); for ($i = 0; $i < $nf; $i++): $fr = $rules['filter'][$i] ?? []; ?>
      <p class="rb-pair"><select class="field" name="f_field[]" aria-label="Feld"><?php foreach (['title' => 'Titel', 'summary' => 'Zusammenfassung', 'products' => 'Produkte', 'classification' => 'Klasse'] as $k => $l): ?><option value="<?= $k ?>"<?= ($fr['field'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
         <select class="field" name="f_op[]" aria-label="Bedingung"><?php foreach (['contains' => 'enthält', 'not_contains' => 'enthält nicht', 'equals' => 'ist gleich', 'word' => 'enthält Wort'] as $k => $l): ?><option value="<?= $k ?>"<?= ($fr['op'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
         <input class="field" name="f_val[]" maxlength="100" aria-label="Wert" value="<?= V::e((string) ($fr['value'] ?? '')) ?>"></p>
    <?php endfor; ?>
    </fieldset>
    <div class="rb-actions">
    <?php if (!empty($runtimes)): ?><p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $rt): ?><option value="<?= (int) $rt['id'] ?>"><?= V::e($rt['name']) ?></option><?php endforeach; ?></select></label>
      <button class="btn" type="submit">Vorschau anfordern</button>
      <button class="btn btn-primary" type="submit" formaction="/admin/catalogs/regel-speichern">Regeln speichern</button></p>
    <?php else: ?><p><button class="btn" type="submit" formaction="/admin/catalogs/regel-speichern">Regeln speichern</button></p><?php endif; ?>
    </div>
  </form>
  <?php if ($cur['type'] === 'json'): ?>
  <details class="help" data-rb-sandbox data-single="<?= !empty($cur['lookup']) ? '1' : '0' ?>" data-trust="<?= V::e((string) ($cur['trust'] ?? 'unknown')) ?>"><summary>Lokale Vorschau im Browser (Sandbox)</summary><div class="help-body stack">
    <p class="meta">Füge eine Beispielantwort der Quelle ein (z. B. aus dem Browser oder <code>curl</code>) und prüfe die Feldzuordnung oben sofort – ohne Agent, ohne Abruf. Es wird nichts gesendet und kein Code ausgeführt (nur JSON-Lesen, Feldpfade und feste Filter). Ersatzpfade mit <code>|</code> sind erlaubt: der erste vorhandene gilt.</p>
    <p><label for="rb-sample">Beispielantwort (JSON, höchstens 300 KB)</label><br><textarea id="rb-sample" class="field" rows="8" maxlength="300000" spellcheck="false" autocomplete="off"></textarea></p>
    <p><button class="btn" type="button" data-rb-go>Lokal prüfen</button></p>
    <div data-rb-result aria-live="polite"></div>
  </div></details>
  <script src="/assets/js/rules-sandbox.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/public/assets/js/rules-sandbox.js') ?>" defer></script>
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($pv): ?>
    <h4>Vorschau</h4>
    <?php if (!$pv['done']): ?><p class="meta">Wartet auf den Agent (<?= V::e($pv['at']) ?>).</p>
    <?php elseif (!in_array($pv['code'] ?? '', ['ok', 'schema'], true)): ?><p class="meta"><?= V::e(\BlogSite\Connect\Probes::sourceHint((string) $pv['code'])) ?></p>
      <?php if (!empty($pv['data']['q'])): ?><p class="meta">Abgerufen: <code><?= V::e((string) $pv['data']['q']) ?></code> (<?= (int) ($pv['data']['m'] ?? 0) ?> ms)</p><?php endif; ?>
    <?php else: $pd = $pv['data']; ?>
    <?php if (($pv['code'] ?? '') === 'schema'): ?><p class="notice" role="alert"><?= V::e(\BlogSite\Connect\Probes::sourceHint('schema')) ?></p><?php endif; ?>
    <p class="meta"><?= V::e($pv['at']) ?> · <?= (int) ($pd['n'] ?? 0) ?> von <?= (int) ($pd['t'] ?? 0) ?> Einträgen übernommen<?= !empty($pd['fi']) ? ', ' . (int) $pd['fi'] . ' durch Filter ausgeblendet' : '' ?><?= !empty($pd['du']) ? ', ' . (int) $pd['du'] . ' Duplikate' : '' ?><?= !empty($pd['iv']) ? ', ' . (int) $pd['iv'] . ' ungültig' : '' ?>.</p>
    <?php if (!empty($pd['q'])): ?><p class="meta">Abgerufen: <code><?= V::e((string) $pd['q']) ?></code> für <code><?= V::e((string) ($pd['k'] ?? '')) ?></code> (<?= (int) ($pd['m'] ?? 0) ?> ms)</p><?php endif; ?>
    <?php if (!empty($pd['a'])): ?><p class="meta">Kennzahlen: <?= V::e(implode(', ', array_map('strval', (array) $pd['a']))) ?></p><?php endif; ?>
    <?php if (!empty($pd['e'])): ?><p class="meta">Erkannte Verweise (Deep Links): <?= (int) $pd['e'] ?> – z. B. <?= V::e(implode(', ', array_map('strval', (array) ($pd['ev'] ?? [])))) ?></p><?php endif; ?>
    <table class="checks"><thead><tr><th>Titel</th><th>Datum</th><th>ID</th><th>Adresse</th></tr></thead><tbody>
      <?php foreach ((array) ($pd['r'] ?? []) as $x): if (!is_array($x)) { continue; } ?><tr><td><?= V::e((string) ($x['t'] ?? '')) ?></td><td><?= V::e((string) ($x['d'] ?? '')) ?></td><td><code><?= V::e((string) ($x['i'] ?? '')) ?></code></td><td><?= V::e((string) ($x['u'] ?? '')) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  <?php endif; ?>
  <?php elseif ($src === ''): ?><p class="meta">Wähle eine Quelle.</p><?php else: ?><p class="meta">Quelle unbekannt.</p><?php endif; ?>

<?php elseif ($tab === 'ergebnisse'): ?>
  <form method="get" action="<?= $base ?>" class="stack">
    <input type="hidden" name="tab" value="ergebnisse">
    <p><label>Quelle <select class="field" name="source"><option value="">alle</option><?php foreach ($def['sources'] ?? [] as $s): ?><option value="<?= V::e($s['id']) ?>"<?= $filters['source'] === $s['id'] ? ' selected' : '' ?>><?= V::e($s['name']) ?></option><?php endforeach; ?></select></label>
       <label>Suche <input class="field" name="q" value="<?= V::e($filters['q']) ?>" maxlength="100"></label>
       <button class="btn" type="submit">Filtern</button></p>
  </form>
  <?php if (($def['visibility'] ?? 'public') !== 'public'): ?><p class="meta">Privater Catalog: Ergebnisse werden nicht auf dem Server gespeichert.</p>
  <?php elseif (empty($records)): ?><p class="meta">Keine Ergebnisse.</p>
  <?php else: ?>
  <table class="checks">
    <thead><tr><th>Meldung</th><th>Quelle</th><th>Veröffentlicht</th><th>Abgerufen</th><th>Revisionen</th></tr></thead>
    <tbody>
    <?php foreach ($records as $r): ?>
      <tr><td><?php if ($r['canonical_url'] !== ''): ?><a href="<?= V::e($r['canonical_url']) ?>" rel="noopener noreferrer"><?= V::e($r['title']) ?></a><?php else: ?><?= V::e($r['title']) ?><?php endif; ?><br><span class="meta"><?= V::e(mb_substr((string) $r['summary'], 0, 160)) ?></span></td>
        <td><?= V::e($r['source_id']) ?></td><td><?= V::e((string) $r['published_at']) ?></td><td><?= V::e($r['retrieved_at']) ?></td>
        <td><a href="<?= $base ?>?tab=ergebnisse&amp;rec=<?= (int) $r['id'] ?>"><?= (int) $r['revisions'] ?></a> · <a href="<?= $base ?>?tab=ergebnisse&amp;rec=<?= (int) $r['id'] ?>#json">JSON</a></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if (!empty($recJson)): ?>
  <h2 id="json">Datensatz als JSON</h2>
  <pre class="mc-json" tabindex="0"><?= V::e($recJson) ?></pre>
  <?php endif; ?>
  <?php if (!empty($history)): ?>
  <h2>Historie der Meldung</h2>
  <table class="checks"><thead><tr><th>Revision</th><th>Titel</th><th>Abgerufen</th></tr></thead><tbody>
    <?php foreach ($history as $h): ?><tr><td><?= (int) $h['revision_no'] ?></td><td><?= V::e($h['title']) ?><br><span class="meta"><?= V::e(mb_substr((string) $h['summary'], 0, 200)) ?></span></td><td><?= V::e($h['retrieved_at']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>

<?php elseif ($tab === 'pruefung'): ?>
  <h2>Health-Check</h2>
  <p class="meta">Die Runtime ruft die Quellen lesend ab (auch deaktivierte, vor dem Aktivieren) und prüft Erreichbarkeit, Format, Feldzuordnung, Duplikate, Aktualität und Schemaänderungen. Es wird nichts gespeichert oder veröffentlicht.</p>
  <?php if (!empty($canManage) && !empty($runtimes)): ?>
  <form method="post" action="/admin/catalogs/pruefen" class="stack"><?= $hidden ?>
    <p><label>Runtime <select class="field" name="connection"><?php foreach ($runtimes as $rt): ?><option value="<?= (int) $rt['id'] ?>"><?= V::e($rt['name']) ?></option><?php endforeach; ?></select></label>
       <label>Quelle <select class="field" name="source"><option value="">alle</option><?php foreach ($def['sources'] ?? [] as $s): if (empty($s['enabled'])) { continue; } ?><option value="<?= V::e($s['id']) ?>"><?= V::e($s['name']) ?></option><?php endforeach; ?></select></label>
       <button class="btn btn-primary" type="submit">Jetzt prüfen</button></p>
  </form>
  <?php elseif (!empty($canManage)): ?><p class="meta">Noch keine Runtime verbunden.</p><?php endif; ?>
  <?php foreach ($checks as $ch): ?>
    <h3><?= V::e($ch['at']) ?> · <?= V::e($ch['runtime']) ?><?= $ch['source'] !== '' ? ' · ' . V::e($ch['source']) : '' ?></h3>
    <?php if (!$ch['done']): ?><p class="meta">Wartet auf den Agent.</p>
    <?php elseif (empty($ch['rows'])): ?><p class="meta"><?= V::e(\BlogSite\Connect\Probes::hint('catalog', $ch['code'])) ?></p>
    <?php else: ?>
    <table class="checks"><thead><tr><th>Quelle</th><th>Ergebnis</th><th>Einträge</th><th>Neuester Eintrag</th><th>Hinweise</th><th>Antwortzeit</th></tr></thead><tbody>
      <?php foreach ($ch['rows'] as $x): $age = isset($x['d']) ? (int) floor((time() - (int) strtotime($x['d'])) / 86400) : null; ?>
        <tr><td><code><?= V::e($x['i']) ?></code></td>
          <td><?= $x['c'] === 'ok' && (int) ($x['n'] ?? 0) > 0 ? '✔ in Ordnung' : '✖ ' . V::e(\BlogSite\Connect\Probes::sourceHint((string) $x['c'])) ?></td>
          <td><?= (int) ($x['n'] ?? 0) ?> von <?= (int) ($x['t'] ?? 0) ?></td>
          <td><?= isset($x['d']) ? V::e($x['d']) . ($age > 30 ? ' <strong>(veraltet: ' . $age . ' Tage)</strong>' : '') : '–' ?></td>
          <td><?= !empty($x['x']) ? 'Schemaänderung erkannt. ' : '' ?><?= !empty($x['nd']) ? (int) $x['nd'] . ' ohne Datum. ' : '' ?><?= !empty($x['nu']) ? (int) $x['nu'] . ' ohne Adresse. ' : '' ?><?= !empty($x['du']) ? (int) $x['du'] . ' Duplikate. ' : '' ?><?= !empty($x['fi']) ? (int) $x['fi'] . ' durch Filter ausgeblendet.' : '' ?></td>
          <td><?= (int) ($x['m'] ?? 0) ?> ms</td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  <?php endforeach; ?>
  <h2>Abrufprotokoll</h2>
  <p class="meta">Abrufe der Agenten im Betrieb (aktive Quellen).</p>
  <?php if (empty($runs)): ?><p class="meta">Noch keine Abrufe.</p><?php else: ?>
  <table class="checks"><thead><tr><th>Zeit</th><th>Quelle</th><th>Runtime</th><th>Neu</th><th>Geändert</th><th>Gleich</th><th>Verworfen</th><th>Ergebnis</th></tr></thead><tbody>
    <?php foreach ($runs as $r): ?><tr><td><?= V::e($r['created_at']) ?></td><td><?= V::e($r['source_id']) ?></td><td><?= V::e($r['runtime']) ?></td><td><?= (int) $r['n_new'] ?></td><td><?= (int) $r['n_changed'] ?></td><td><?= (int) $r['n_same'] ?></td><td><?= (int) $r['n_dropped'] ?></td><td><?= V::e($r['code']) ?><?= $r['drift'] ? ' · Schemaänderung erkannt' : '' ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>

<?php elseif ($tab === 'status'): ?>
  <?php
  $stt = $status ?? ['sources' => [], 'recent' => [], 'queue' => []];
  $nowTs = time();
  $rel = static function (?string $t) use ($nowTs): string {
      $x = $t === null ? false : strtotime($t . ' UTC');
      if ($x === false) { return ''; }
      $d = $x - $nowTs;
      $m = (int) floor(abs($d) / 60);
      $txt = $m < 1 ? 'jetzt' : ($m < 90 ? $m . ' Min' : ($m < 2880 ? (int) round($m / 60) . ' Std' : (int) round($m / 1440) . ' Tage'));
      return $d >= 0 ? ($m < 1 ? 'jetzt fällig' : 'in ' . $txt) : 'seit ' . $txt . ' überfällig';
  };
  $li = static fn(?array $i): string => $i === null ? '' : 'Kennungen ' . (int) ($i['k'] ?? 0) . ' · offen ' . (int) ($i['p'] ?? 0) . ' · zuletzt abgerufen ' . (int) ($i['t'] ?? 0) . ' (ohne Ergebnis ' . (int) ($i['f'] ?? 0) . ')'
    . (is_array($i['c'] ?? null) && (int) ($i['f'] ?? 0) > 0 ? ' · Abrufe: ' . implode(', ', array_map(static fn($k, $n) => $k . ' ×' . (int) $n, array_keys($i['c']), $i['c'])) : '');
  ?>
  <h2>Status und Warteschlange</h2>
  <p class="meta">Alle Zeiten in UTC. Die Läufe melden die Agents beim Übertragen der Ergebnisse; ein Abruf, den der Agent noch nicht gemeldet hat, erscheint hier erst nach der nächsten Synchronisation. Private Catalogs melden nur den Lauf, keine Ergebnisse.</p>
  <h3>Quellen</h3>
  <div class="table-wrap" role="region" aria-label="Quellen" tabindex="0"><table class="checks"><thead><tr><th>Quelle</th><th>Letzter Lauf</th><th>Ergebnis</th><th>Nächster Abruf</th></tr></thead><tbody>
    <?php foreach ($stt['sources'] as $x): if (empty($x['enabled']) && empty($x['running'])) { continue; } ?><tr><td><?= V::e($x['name']) ?><br><span class="meta"><?= V::e($x['type']) ?><?= $x['lookup'] ? ', Lookup' : '' ?> · <?= $x['enabled'] ? 'aktiv' : 'deaktiviert' ?></span><?= !empty($x['running']) ? '<br><strong>läuft gerade</strong> <span class="meta">seit ' . V::e(substr((string) $x['running'], 11, 8)) . ' UTC</span>' : '' ?></td>
      <td><?php if ($x['last_at']): ?><?= V::e(substr((string) $x['last_at'], 0, 16)) ?> UTC<br><span class="meta"><?= (int) $x['runs7'] ?> Läufe in 7 Tagen · <?= $x['code'] === 'ok' ? '✔ in Ordnung' : '✖ ' . V::e(\BlogSite\Connect\Probes::sourceHint((string) $x['code'])) ?></span><?php else: ?><span class="meta">noch nie gemeldet</span><?php endif; ?></td>
      <td><?= $x['last_at'] ? (int) $x['new'] . ' neu, ' . (int) $x['changed'] . ' geändert, ' . (int) $x['same'] . ' gleich' . ($x['dropped'] ? ', ' . (int) $x['dropped'] . ' verworfen' : '') : '–' ?><?php if ($x['lookup'] && is_array($x['info'])): $po = (int) ($x['info']['p'] ?? 0); $pk = (int) ($x['info']['k'] ?? 0); $pm = max(1, (int) ($x['maxPerRun'] ?? 20)); $pr = (int) ceil($po / $pm); ?><br><strong><?= $po > 0 ? $po . ' von ' . $pk . ' Kennungen noch offen' : 'alle ' . $pk . ' Kennungen abgearbeitet' ?></strong><?= $po > 0 ? ' <span class="meta">– bei höchstens ' . $pm . ' je Lauf noch ca. ' . $pr . ' Lauf' . ($pr === 1 ? '' : 'e') . '</span>' : '' ?><?php endif; ?><?= $x['info'] ? '<br><span class="meta">' . V::e($li($x['info'])) . '</span>' : '' ?></td>
      <td><?= $x['next_at'] ? V::e(substr((string) $x['next_at'], 0, 16)) . ' UTC<br><span class="meta">' . V::e($rel((string) $x['next_at'])) . '</span>' : '<span class="meta">–</span>' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <details class="help"><summary>Letzte Läufe (<?= count($stt['recent']) ?>)</summary>
  <?php if (!$stt['recent']): ?><p class="meta">Noch keine Läufe gemeldet.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Letzte Läufe" tabindex="0"><table class="checks"><thead><tr><th>Zeit (UTC)</th><th>Quelle</th><th>Runtime</th><th>Ergebnis</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($stt['recent'] as $r): ?><tr><td><?= V::e(substr($r['at'], 0, 19)) ?></td><td><?= V::e($r['name']) ?></td><td><?= V::e($r['runtime']) ?></td>
      <td><?= (int) $r['new'] ?> neu, <?= (int) $r['changed'] ?> geändert, <?= (int) $r['same'] ?> gleich<?= $r['dropped'] ? ', ' . (int) $r['dropped'] . ' verworfen' : '' ?><?= is_array($r['info']) ? '<br><span class="meta">' . V::e($li($r['info'])) . '</span>' : '' ?></td>
      <td><?= $r['code'] === 'ok' ? '✔' : '✖ ' . V::e($r['code']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  </details>

<?php elseif ($tab === 'anreicherung'): ?>
  <?= V::render('_catalog-enrich', ['plan' => $plan ?? null, 'c' => $c, 'key' => $key, 'base' => $base, 'hidden' => $hidden, 'canManage' => !empty($canManage), 'draft' => $draft ?? null, 'warnings' => $anrWarnings ?? [], 'test' => $anrTest ?? null, 'mon' => $mon ?? null, 'lib' => $lib ?? null, 'runtimes' => $runtimes ?? [], 'csrf' => $csrf]) ?>

<?php elseif ($tab === 'versionen'): ?>
  <table class="checks"><thead><tr><th>Version</th><th>Erstellt</th><th>Prüfsumme</th><?php if (!empty($canManage)): ?><th>Aktion</th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($versions as $v): ?>
    <tr><td><?= (int) $v['version_no'] ?><?= (int) $v['version_no'] === (int) $c['version_no'] ? ' (aktuell)' : '' ?></td><td><?= V::e($v['created_at']) ?></td><td><code><?= V::e(substr($v['checksum'], 0, 12)) ?></code></td>
      <?php if (!empty($canManage)): ?><td><?php if ((int) $v['version_no'] !== (int) $c['version_no']): ?><form method="post" action="/admin/catalogs/rollback" class="inline"><?= $hidden ?><input type="hidden" name="version_no" value="<?= (int) $v['version_no'] ?>"><button class="btn" type="submit">Wiederherstellen</button></form><?php endif; ?></td><?php endif; ?></tr>
  <?php endforeach; ?>
  </tbody></table>

<?php else: ?>
  <?php if (!empty($canManage)): ?>
  <form method="post" action="/admin/catalogs/vorschau" class="stack"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="format" value="json"><input type="hidden" name="mode" value="update">
    <p><label>Definition (JSON) – Nach der Vorschau erzeugt das Speichern eine neue Version<br><textarea class="field" name="raw" rows="22" cols="90" maxlength="300000" required><?= V::e(json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea></label></p>
    <button class="btn btn-primary" type="submit">Vorschau</button>
  </form>
  <?php else: ?><pre><?= V::e(json_encode($def, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre><?php endif; ?>
<?php endif; ?>
<p><a href="/admin/catalogs">← Catalogs</a></p>
