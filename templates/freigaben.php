<?php
use BlogSite\View as V;

$hidden = '<input type="hidden" name="csrf" value="' . V::e($csrf) . '">';
$lbl = ['submitted' => 'zur Freigabe', 'approved' => 'freigegeben', 'rejected' => 'abgelehnt', 'rework' => 'Nachbearbeitung', 'restored' => 'wiederhergestellt'];
?>
<h1>Freigaben</h1>
<?= V::render('_admin-nav', ['active' => 'freigaben']) ?>
<?= V::render('_flash', ['message' => $message ?? null, 'ok' => $ok ?? true]) ?>
<p class="meta">Entwürfe von MCP-Agenten (Scope engineering:propose). Ein Entwurf ändert nichts, bis du ihn freigibst. Die Freigabe gilt nur für die hier gezeigte Konfigurationsversion (Hash); jede spätere Änderung erfordert eine neue Prüfung. Zusammengehörende Konfigurationen eines Laufs werden gemeinsam oder gar nicht aktiviert.</p>

<section aria-labelledby="h-q">
  <h2 id="h-q">Entwürfe</h2>
  <?php if (!$queue): ?><p class="meta">Keine eingereichten Entwürfe.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Entwürfe" tabindex="0"><table class="checks">
    <thead><tr><th>Ziel</th><th>Rechercheauftrag</th><th>Version</th><th>Status</th><th>Eingereicht</th></tr></thead><tbody>
    <?php foreach ($queue as $q): ?>
      <tr><td><a href="/admin/freigaben?draft=<?= (int) $q['id'] ?>"><strong><?= V::e($q['target_key']) ?></strong></a><br><span class="meta"><?= $q['target_kind'] === 'profile' ? 'Profil' : 'Catalog' ?></span></td>
        <td><?= V::e(mb_substr((string) $q['goal'], 0, 120)) ?></td><td><?= (int) $q['version'] ?></td><td><?= V::e($lbl[$q['status']] ?? $q['status']) ?></td><td><?= V::e($q['created_at']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
</section>

<section aria-labelledby="h-j">
  <h2 id="h-j">Aufträge</h2>
  <?php if (empty($jobs)): ?><p class="meta">Noch keine Engineering-Aufträge.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Aufträge" tabindex="0"><table class="checks">
    <thead><tr><th>Auftrag</th><th>Zustand</th><th>Fortschritt</th><th>Modus</th><th>Entwürfe</th><th>Zuletzt</th></tr></thead><tbody>
    <?php foreach ($jobs as $j): $pg = is_array($j['progress']) ? $j['progress'] : []; ?>
      <tr><td><?= V::e(mb_substr((string) $j['goal'], 0, 110)) ?><br><span class="meta"><?= V::e($j['owner']) ?><?= $j['needs'] ? ' · wartet auf Freigabe echter Abrufe' : '' ?></span></td>
        <td><?= V::e($j['state']) ?><?= $j['dispatched'] ? '' : ' (nicht zugewiesen)' ?></td>
        <td><?= $pg ? 'Iteration ' . (int) ($pg['iteration'] ?? 0) . ' · ' . (int) ($pg['steps'] ?? 0) . ' Schritte · ' . (int) ($pg['fixes'] ?? 0) . ' Korrekturen' . (isset($pg['verdict']) ? ' · Urteil ' . V::e((string) $pg['verdict']) : '') : '–' ?></td>
        <td><?= $j['mode'] === 'live' ? 'echte Abrufe (freigegeben)' : ($j['mode'] === 'fixture' ? 'Fixtures/Replay' : '–') ?></td>
        <td><?= $j['lastDraft'] ? '<a href="/admin/freigaben?draft=' . (int) $j['lastDraft'] . '">' . (int) $j['drafts'] . ' Version(en)</a>' : '0' ?></td><td><?= V::e($j['heartbeatAt'] ?? $j['updatedAt']) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>

<section aria-labelledby="h-m">
  <h2 id="h-m">Überwachung aktiver Catalogs</h2>
  <p class="meta">Erkennt Quellenfehler, Strukturänderungen, veraltete Abrufe, steigende Anfragezahlen und fehlende Anreicherungen. Bei Auffälligkeiten entsteht nur ein Verbesserungsauftrag; die aktive Konfiguration bleibt unverändert, die normale Aktualisierung der Quelldaten läuft wie geplant weiter.</p>
  <?php if (!empty($canManage)): ?><form method="post" action="/admin/freigaben/ueberwachen" class="inline"><?= $hidden ?><button class="btn" type="submit">Jetzt prüfen</button></form><?php endif; ?>
  <?php if (!empty($monitorRuns)): ?><ul><?php foreach ($monitorRuns as $m): ?><li><?= V::e($m['created_at']) ?> · <?= V::e($m['state']) ?> · <?= V::e(mb_substr((string) $m['goal'], 0, 200)) ?></li><?php endforeach; ?></ul><?php else: ?><p class="meta">Keine Verbesserungsaufträge.</p><?php endif; ?>
</section>

<?php if (!empty($detail)): $d = $detail; ?>
<section aria-labelledby="h-d">
  <h2 id="h-d"><?= V::e($d['draft']['target']) ?> · Version <?= (int) $d['draft']['version'] ?> · <?= V::e($lbl[$d['draft']['status']] ?? $d['draft']['status']) ?></h2>
  <dl class="meta">
    <dt>Rechercheauftrag</dt><dd><?= V::e($d['run']['goal']) ?></dd>
    <dt>Aktive Version</dt><dd><?= $d['activeVersion'] === null ? 'keine (neu)' : (int) $d['activeVersion'] ?></dd>
    <dt>Konfigurations-Hash</dt><dd><code><?= V::e($d['draft']['configHash']) ?></code></dd>
    <dt>Betroffen</dt><dd><?= V::e(implode(', ', array_merge($d['affected']['catalogs'], $d['affected']['profiles'])) ?: '–') ?></dd>
  </dl>

  <h3>Auftrag und Fortschritt</h3>
  <p>Zustand: <strong><?= V::e($d['job']['state']) ?></strong> · <?= $d['job']['dispatched'] ? 'am Agent bearbeitet (' . (int) $d['job']['attempts'] . ' Versuch(e))' : 'nicht einem Agent zugewiesen' ?> · Modus: <?= $d['job']['mode'] === 'live' ? 'echte Abrufe (für diesen Auftrag freigegeben)' : ($d['job']['mode'] === 'fixture' ? 'Fixtures/Replay (keine echten Abrufe)' : 'unbekannt') ?>
    <?= $d['job']['heartbeatAt'] ? ' · letztes Lebenszeichen ' . V::e($d['job']['heartbeatAt']) : '' ?></p>
  <?php $us = is_array($d['job']['used'] ?? null) ? $d['job']['used'] : []; $bd = is_array($d['run']['budget'] ?? null) ? $d['run']['budget'] : []; ?>
  <p class="meta">Verbrauch (getrennt erfasst): <strong><?= (int) ($us['requests'] ?? 0) ?></strong> externe Requests<?= isset($bd['maxRequests']) ? ' von höchstens ' . (int) $bd['maxRequests'] : '' ?> · <strong><?= (int) ($us['fixtureHits'] ?? 0) ?></strong> Fixture-Zugriffe (kein Netzwerk, zählen nicht zum Request-Budget) · <strong><?= (int) ($us['cacheHits'] ?? 0) ?></strong> Cache-Treffer · <?= (int) ($us['cycles'] ?? 0) ?> Prüfdurchläufe, <?= (int) ($us['iterations'] ?? 0) ?> Nachbesserungsrunden<?= isset($bd['maxIterations']) ? ' von ' . (int) $bd['maxIterations'] : '' ?> · Laufzeit <?= V::e(number_format(((int) ($us['wallMs'] ?? (($us['seconds'] ?? 0) * 1000))) / 1000, 1, ',', '.')) ?> s<?= isset($bd['maxSeconds']) ? ' von ' . (int) $bd['maxSeconds'] . ' s' : '' ?>.</p>
  <?php if ($d['run']['finding']): ?><p class="meta">Befund des Laufs: <?= V::e($d['run']['finding']) ?></p><?php endif; ?>

  <h3>Quellen und Prüfung</h3>
  <div class="table-wrap" role="region" aria-label="Quellen" tabindex="0"><table class="checks"><thead><tr><th>Quelle</th><th>Typ</th><th>Adresse</th><th>Aktiv im Entwurf</th></tr></thead><tbody>
    <?php foreach ($d['sources'] as $s): ?><tr><td><?= V::e($s['id']) ?></td><td><?= V::e($s['type']) ?></td><td><?= V::e($s['url']) ?></td><td><?= $s['enabled'] ? 'ja' : 'nein' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>

  <?php $pr = $d['reports']['dryrun']['probes'] ?? null; if ($pr): ?>
  <h3>Quellenprüfung (Probe)</h3>
  <div class="table-wrap" role="region" aria-label="Quellenprüfung" tabindex="0"><table class="checks"><thead><tr><th>Quelle</th><th>Ergebnis</th><th>Format</th><th>Listenpfad</th></tr></thead><tbody>
    <?php foreach ($pr as $sid => $p): ?><tr><td><?= V::e((string) $sid) ?></td><td><?= V::e((string) ($p['verdict'] ?? '–')) ?> (<?= V::e((string) ($p['code'] ?? '–')) ?>)</td><td><?= V::e((string) ($p['runtimeType'] ?? '–')) ?></td><td><?= V::e((string) ($p['itemsPath'] ?? '–')) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>

  <h3>Änderungen zur bisherigen Version</h3>
  <?php $sem = $d['diff'] ?? null; if ($sem && $sem['entries']): ?>
  <p class="meta"><?= (int) $sem['summary']['total'] ?> Änderung(en)<?= $sem['summary']['security'] ? ', davon <strong>' . (int) $sem['summary']['security'] . ' sicherheitsrelevant</strong>' : '' ?>: <?= V::e(implode(', ', array_map(static fn($a, $n) => $a . ' ' . $n, array_keys($sem['summary']['byArea']), $sem['summary']['byArea']))) ?></p>
  <div class="table-wrap" role="region" aria-label="Änderungen im Detail" tabindex="0"><table class="checks"><thead><tr><th scope="col">Bereich</th><th scope="col">Feld</th><th scope="col">Vorher</th><th scope="col">Nachher</th></tr></thead><tbody>
    <?php foreach ($sem['entries'] as $e): ?><tr><td><?= V::e($e['area']) ?><?= $e['security'] ? '<br><strong>sicherheitsrelevant</strong>' : '' ?></td><td><?= V::e($e['label']) ?><br><code><?= V::e($e['path']) ?></code></td><td><?= V::e($e['before']) ?></td><td><?= V::e($e['after']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php else: ?><ul><?php foreach ($d['changes'] as $c): ?><li><?= V::e($c) ?></li><?php endforeach; ?><?php if (!$d['changes']): ?><li class="meta">Keine Änderung.</li><?php endif; ?></ul><?php endif; ?>

  <h3>Status auf einen Blick</h3>
  <?php
    $allF = []; foreach (['dryrun', 'quality'] as $k) { foreach (($d['reports'][$k]['findings'] ?? []) as $f) { $allF[] = $f + ['_r' => $k]; } }
    $sum = static function (array $list): string { $c = ['fail' => 0, 'warn' => 0, 'unknown' => 0, 'pass' => 0]; foreach ($list as $f) { $v = $f['verdict'] ?? ''; if (isset($c[$v])) { $c[$v]++; } } return $c['fail'] ? 'Fehler (' . $c['fail'] . ')' : ($c['warn'] ? 'Warnung (' . $c['warn'] . ')' : ($c['unknown'] ? 'teilweise unbekannt (' . $c['unknown'] . ')' : ($list ? 'in Ordnung' : 'nicht geprüft'))); };
    $tech = array_filter($allF, static fn($f) => str_starts_with((string) ($f['id'] ?? ''), 'stage:') || str_contains((string) ($f['id'] ?? ''), ':reachable') || str_starts_with((string) ($f['id'] ?? ''), 'security:') || str_contains((string) ($f['id'] ?? ''), 'chain_without'));
    $fresh = array_filter($allF, static fn($f) => str_ends_with((string) ($f['id'] ?? ''), ':freshness_days'));
    $enr = array_filter($allF, static fn($f) => ($f['_r'] ?? '') === 'dryrun' && in_array($f['id'] ?? '', ['stage:enrichment', 'stage:lookup'], true) || str_contains((string) ($f['id'] ?? ''), 'failed_rate'));
    $dq = array_filter($allF, static fn($f) => ($f['_r'] ?? '') === 'quality' && !in_array($f, $fresh, true) && !in_array($f, $tech, true) && !in_array($f, $enr, true));
  ?>
  <div class="table-wrap" role="region" aria-label="Status auf einen Blick" tabindex="0"><table class="checks"><thead><tr><th scope="col">Bereich</th><th scope="col">Ergebnis</th></tr></thead><tbody>
    <tr><td>Technischer Status (Abruf, Verarbeitung, Sicherheit)</td><td><?= V::e($sum($tech)) ?></td></tr>
    <tr><td>Datenqualität</td><td><?= V::e($sum($dq)) ?></td></tr>
    <tr><td>Aktualität</td><td><?= V::e($sum($fresh)) ?></td></tr>
    <tr><td>Anreicherung</td><td><?= V::e($sum($enr)) ?></td></tr>
    <tr><td>Freigabebereitschaft</td><td><?= V::e($rdText0 = ['not_ready' => 'nicht bereit', 'conditional' => 'bedingt bereit', 'ready' => 'bereit'][$d['readiness']['activationReadiness']] ?? $d['readiness']['activationReadiness']) ?><?= !empty($d['readiness']['acceptedWarnings']) ? ' · ' . (int) $d['readiness']['acceptedWarnings'] . ' Warnung(en) akzeptiert' : '' ?></td></tr>
  </tbody></table></div>
  <p class="meta">Warnungen (z. B. Aktualität) blockieren nicht, brauchen aber eine begründete Entscheidung; Fehler, Sicherheits- und Laufzeitbefunde bleiben immer blockierend. Vollständige Berichte: Abschnitt „Berichte und Testnachweise“ sowie MCP <code>quality_report_get</code>.</p>

  <h3>Bewertung</h3>
  <?php $rd = $d['readiness']; $rdText = ['not_ready' => 'nicht bereit', 'conditional' => 'bedingt bereit', 'ready' => 'bereit']; ?>
  <ul class="meta">
    <li><strong>Einreichbarkeit:</strong> <?= $rd['submittable'] ? 'ja (kein fehlgeschlagener Bericht)' : 'nein – ' . V::e(implode(', ', $rd['submitBlockers'])) ?></li>
    <li><strong>Prüfvollständigkeit:</strong> <?= $rd['reviewComplete'] ? 'vollständig (alle Pflichtnachweise real und belegt)' : 'unvollständig – ' . V::e(implode(', ', $rd['reviewGaps'])) ?></li>
    <li><strong>Aktivierungsbereitschaft:</strong> <?= V::e($rdText[$rd['activationReadiness']] ?? $rd['activationReadiness']) ?> – <?= V::e($rd['activationNote']) ?> Aktiviert wird nur durch eine Entscheidung im Cockpit.</li>
  </ul>

  <h3>Berichte und Testnachweise</h3>
  <?php foreach (['config' => 'Konfigurationsprüfung', 'dryrun' => 'Dry-Run', 'quality' => 'Qualitätsbericht'] as $k => $name): $r = $d['reports'][$k] ?? null; ?>
    <p><strong><?= V::e($name) ?>:</strong>
    <?php if (!$r): ?>nicht nachgewiesen<?php elseif (!$r['current']): ?>veraltet (gehört zu einer früheren Version)<?php else: ?><?= V::e($r['verdict']) ?> · <span class="meta"><?= V::e($r['createdAt']) ?> · <?= ($r['origin'] ?? '') === 'agent' ? 'vom Agent' : 'vom Server' ?> · <?= !empty($r['simulated']) ? 'enthält simulierte Stufen (nicht als real gezählt)' : 'real verarbeitet' ?><?= !empty($r['dataSource']) ? ' · Datenquelle: ' . ($r['dataSource']['mode'] === 'live' ? 'echte Abrufe' : 'Fixtures (kein Netzwerk)') . ', ' . (int) ($r['dataSource']['externalRequests'] ?? 0) . ' externe Requests, ' . (int) ($r['dataSource']['fixtureHits'] ?? 0) . ' Fixture-Zugriffe' : '' ?><?= $r['simulatedStages'] ? ' · simulierte Stufen: ' . V::e(implode(', ', $r['simulatedStages'])) : '' ?><?= isset($r['findingsTotal']) ? ' · ' . (int) $r['findingsTotal'] . ' Prüfpunkte' . (!empty($r['truncated']) ? ' (abgeschnitten!)' : '') : '' ?></span><?php endif; ?></p>
  <?php endforeach; ?>

  <?php if (count($d['versions']) > 1): ?>
  <h3>Versionsverlauf</h3>
  <ul><?php foreach ($d['versions'] as $v): ?><li>Version <?= (int) $v['version'] ?> · <?= V::e($lbl[$v['status']] ?? $v['status']) ?> · <code><?= V::e(substr((string) $v['config_hash'], 0, 12)) ?></code> · <?= V::e($v['verdicts'] ?: 'ohne Bericht') ?></li><?php endforeach; ?></ul>
  <?php endif; ?>

  <h3>Offene Befunde</h3>
  <?php if (!$d['findingsOpen']): ?><p class="meta">Keine fehlgeschlagenen oder nicht prüfbaren Punkte in den vorliegenden Berichten.</p><?php else: ?>
  <?php if ($d['findingsOpenTotal'] > count($d['findingsOpen'])): ?><p class="meta"><?= count($d['findingsOpen']) ?> von <?= (int) $d['findingsOpenTotal'] ?> offenen Punkten angezeigt; die vollständige Liste liefert der MCP-Bericht (quality_report_get, paginiert).</p><?php endif; ?>
  <ul><?php foreach ($d['findingsOpen'] as $f): ?><li><?= V::e($f['verdict']) ?> · <?= V::e($f['report']) ?>: <?= V::e($f['id']) ?><?= $f['value'] !== null ? ' · Messwert ' . V::e(is_bool($f['value']) ? ($f['value'] ? 'ja' : 'nein') : (string) $f['value']) . ($f['threshold'] !== null ? ' (Grenze ' . V::e(['min' => 'mindestens', 'max' => 'höchstens', 'zero' => 'genau'][$f['op'] ?? ''] ?? '') . ' ' . V::e((string) $f['threshold']) . ')' : '') : '' ?><?= $f['msg'] !== '' ? ' – ' . V::e($f['msg']) : '' ?></li><?php endforeach; ?></ul><?php endif; ?>

  <?php if (!empty($d['readiness']['qualityWarnings']) || !empty($d['waivers'])): ?>
  <h3>Nichtkritische Warnungen</h3>
  <?php foreach ($d['readiness']['qualityWarnings'] as $w): ?>
    <div class="card"><p><strong><?= V::e($w['id']) ?></strong> <span class="meta">(<?= V::e($w['report']) ?>)</span><br><?= V::e($w['detail']) ?></p>
    <?php if (!empty($canManage) && $d['draft']['status'] === 'submitted'): ?>
    <form method="post" action="/admin/freigaben/warnung" class="inline"><?= $hidden ?><input type="hidden" name="draft" value="<?= (int) $d['draft']['id'] ?>"><input type="hidden" name="hash" value="<?= V::e($d['draft']['configHash']) ?>"><input type="hidden" name="finding" value="<?= V::e($w['id']) ?>">
      <label class="meta" for="wr-<?= (int) $d['draft']['id'] ?>-<?= V::e(md5($w['id'])) ?>">Begründung (Auswahl, wird protokolliert)</label>
      <select class="field" id="wr-<?= (int) $d['draft']['id'] ?>-<?= V::e(md5($w['id'])) ?>" name="reason_code" required><option value="">Bitte auswählen …</option><?php foreach (\BlogSite\Catalog\EngineeringStore::WAIVER_REASONS as $code => $text): ?><option value="<?= V::e($code) ?>"><?= V::e($text) ?></option><?php endforeach; ?></select>
      <button class="btn" type="submit">Warnung akzeptieren</button></form>
    <?php endif; ?></div>
  <?php endforeach; ?>
  <?php foreach (($d['waivers'] ?? []) as $fid => $wv): ?><p class="meta">Akzeptiert: <?= V::e((string) $fid) ?> · <?= V::e($wv['created_at']) ?> · <?= V::e($wv['decided_by']) ?> · „<?= V::e($wv['reason']) ?>“</p><?php endforeach; ?>
  <?php endif; ?>

  <h3>Kosten und Laufzeit</h3>
  <p>Geschätzt: unbekannt · Gemessen: <?= (int) $d['cost']['measured']['requests'] ?> Requests, <?= (int) $d['cost']['measured']['ms'] ?> ms. <span class="meta"><?= V::e($d['cost']['note']) ?></span></p>

  <h3>Optimierungsverlauf</h3>
  <?php if (!$d['steps']): ?><p class="meta">Keine aufgezeichneten Schritte.</p><?php else: ?>
  <div class="table-wrap" role="region" aria-label="Schritte" tabindex="0"><table class="checks"><thead><tr><th>Schritt</th><th>Iteration</th><th>Status</th><th>ms</th><th>Requests</th></tr></thead><tbody>
    <?php foreach ($d['steps'] as $s): ?><tr><td><?= V::e($s['step']) ?></td><td><?= (int) $s['iteration'] ?></td><td><?= V::e($s['state']) ?><?= $s['error_code'] ? ' · ' . V::e($s['error_code']) : '' ?></td><td><?= (int) $s['ms'] ?></td><td><?= (int) $s['requests'] ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>

  <details><summary>Vollständige Konfiguration</summary><pre><?= V::e((string) json_encode($d['config'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre></details>

  <?php if ($d['blockers']): ?><p class="notice" role="alert">Freigabe blockiert: <?= V::e(implode('; ', $d['blockers'])) ?></p><?php endif; ?>
  <?php if (!empty($canManage) && $d['draft']['status'] === 'submitted'): ?>
  <form method="post" action="/admin/freigaben/freigeben" class="inline"><?= $hidden ?>
    <input type="hidden" name="draft" value="<?= (int) $d['draft']['id'] ?>"><input type="hidden" name="hash" value="<?= V::e($d['draft']['configHash']) ?>">
    <?php foreach ($d['siblings'] as $s): if ($s['status'] === 'submitted' && (int) $s['id'] !== (int) $d['draft']['id']): ?><input type="hidden" name="hash_<?= (int) $s['id'] ?>" value="<?= V::e($d['siblingHashes'][(int) $s['id']] ?? '') ?>"><?php endif; endforeach; ?>
    <?php if ($d['missingReports']): ?><label><input type="checkbox" name="ack" value="1"> Ohne die fehlenden Nachweise (<?= V::e(implode(', ', $d['missingReports'])) ?>) freigeben</label><?php endif; ?>
    <button class="btn btn-primary" type="submit"<?= $d['blockers'] ? ' disabled' : '' ?>>Freigeben und aktivieren</button>
  </form>
  <form method="post" action="/admin/freigaben/nachbessern" class="inline"><?= $hidden ?><input type="hidden" name="draft" value="<?= (int) $d['draft']['id'] ?>"><input type="hidden" name="hash" value="<?= V::e($d['draft']['configHash']) ?>">
    <label class="meta" for="note-<?= (int) $d['draft']['id'] ?>">Hinweis (z. B. weitere Tests)</label><input class="field" id="note-<?= (int) $d['draft']['id'] ?>" name="note" maxlength="280"><button class="btn" type="submit">Nachbearbeitung / weitere Tests anfordern</button></form>
  <form method="post" action="/admin/freigaben/ablehnen" class="inline"><?= $hidden ?><input type="hidden" name="draft" value="<?= (int) $d['draft']['id'] ?>"><input type="hidden" name="hash" value="<?= V::e($d['draft']['configHash']) ?>"><button class="btn" type="submit">Ablehnen</button></form>
  <?php elseif (!empty($canManage) && $d['draft']['status'] === 'approved'): ?>
  <form method="post" action="/admin/freigaben/wiederherstellen" class="inline"><?= $hidden ?><input type="hidden" name="draft" value="<?= (int) $d['draft']['id'] ?>"><button class="btn" type="submit">Frühere Version wiederherstellen</button></form>
  <?php endif; ?>
  <?php if ($d['approvals']): ?><h3>Entscheidungen</h3><ul><?php foreach ($d['approvals'] as $a): ?><li><?= V::e($a['decided_at']) ?> · <?= V::e($a['decision']) ?> · <?= V::e($a['decided_by']) ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php endif; ?>
