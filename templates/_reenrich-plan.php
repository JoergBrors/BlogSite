<?php
use BlogSite\View as V;

/** Reenrichment-Stand nach Aktivierung (Cockpit, Catalog-Reiter Anreicherung): nur was der Server sicher weiß; fehlender Nachweis gilt als veraltet. @var array<string,mixed> $plan */
$verdict = ['CURRENT' => 'Aktuell', 'STALE' => 'Veraltet oder nicht nachgewiesen', 'NOT_APPLICABLE' => 'Nicht anwendbar'][$plan['verdict']] ?? 'Unbekannt';
$why = ['evaluation_unproven' => 'Ergebnisse ohne nachgewiesenen Auswertungsstand', 'no_results' => 'Aktive Regeln ohne gespeicherte Ergebnisse', 'no_facts' => 'Faktenschemas ohne gespeicherte Fakten', 'documents_out_of_scope' => 'Dokumente außerhalb der aktuellen Link-Richtlinie', 'documents_degraded' => 'Dokumente mit eingeschränkter oder unzuverlässiger Textqualität', 'no_completed_run' => 'Noch kein abgeschlossener Reenrichment-Lauf'];
?>
<section class="mc-card" aria-labelledby="h-plan"><h2 id="h-plan">Reenrichment-Stand</h2>
  <p class="mc-help">Version <?= (int) $plan['version'] ?> · Plan-Hash <code><?= V::e($plan['planHash']) ?></code> · <?= V::e($verdict) ?></p>
  <div class="mc-grid">
    <div class="mc-card mc-kpi"><div class="lab">Ergebnisse ohne Nachweis</div><div class="val"><?= (int) $plan['results']['unproven'] ?></div><div class="sub">von <?= (int) $plan['results']['total'] ?> gespeicherten</div></div>
    <div class="mc-card mc-kpi"><div class="lab">Aktuelle Fakten</div><div class="val"><?= (int) $plan['facts']['current'] ?></div><div class="sub"><?= (int) $plan['facts']['schemas'] ?> Faktenschema(s)</div></div>
    <div class="mc-card mc-kpi"><div class="lab">Dokumente im Scope</div><div class="val"><?= (int) $plan['documents']['inScope'] ?></div><div class="sub"><?= (int) $plan['documents']['outOfScope'] ?> außerhalb, Historie bleibt</div></div>
    <div class="mc-card mc-kpi"><div class="lab">Offene Anträge</div><div class="val"><?= (int) $plan['pendingProposals'] ?></div><div class="sub">Freigabe unter Anreicherung, Vorschläge</div></div>
  </div>
  <?php if ((array) $plan['staleReasons']): ?><ul><?php foreach ((array) $plan['staleReasons'] as $k => $n): ?><li><?= V::e($why[$k] ?? $k) ?>: <?= (int) $n ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($plan['runs']): ?><details><summary>Letzte Läufe</summary><table class="mc-table"><thead><tr><th>Lauf</th><th>Modus</th><th>Zustand</th><th>Gespeichert</th><th>Abrufe</th><th>Cache</th></tr></thead><tbody><?php foreach ($plan['runs'] as $r): $c = (array) ($r['counters'] ?? []); ?>
    <tr><td><code><?= V::e(substr((string) $r['runId'], 0, 10)) ?></code></td><td><?= V::e($r['mode']) ?></td><td><?= V::e($r['state']) ?></td><td><?= isset($c['stored']) ? (int) $c['stored'] : '–' ?></td><td><?= isset($c['requests']) ? (int) $c['requests'] : '–' ?></td><td><?= isset($c['cacheHits']) ? (int) $c['cacheHits'] : '–' ?></td></tr><?php endforeach; ?></tbody></table></details><?php endif; ?>
</section>
