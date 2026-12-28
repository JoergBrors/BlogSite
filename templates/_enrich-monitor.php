<?php
use BlogSite\View as V;

/** Kennzahlen und Diagramm der Anreicherung (Cockpit, zentrale Seite, Catalog-Reiter); nur gemessene Werte. @var array<string,mixed> $en */
$dmax = max(1, ...array_map(static fn($x) => max($x['legacy'], $x['universal']), $en['days'])); $nd = count($en['days']);
  $pt = static function (array $days, string $k, int $w, int $h) use ($dmax, $nd): string { $o = []; foreach ($days as $i => $x) { $o[] = round(($nd > 1 ? $i / ($nd - 1) : 0.5) * $w, 1) . ',' . round($h - ($x[$k] / $dmax) * $h, 1); } return implode(' ', $o); }; ?>
<section class="mc-card" aria-labelledby="h-enr<?= V::e($sid ?? '') ?>"><h2 id="h-enr<?= V::e($sid ?? '') ?>"><?= V::e($heading ?? 'Enrichment Operations') ?></h2>
  <p class="mc-help">Catalog-Anreicherung der letzten 7 Tage · nur gemessene Werte der Agenten</p>
  <?php if ($en['empty']): ?><p class="mc-empty">Noch keine Anreicherungsläufe gemeldet. Sobald ein Agent Regeln eines V2-Catalogs ausführt, erscheinen hier Kennzahlen.</p><?php else: ?>
  <div class="mc-grid">
    <div class="mc-card mc-kpi"><div class="lab">Verarbeitete Einträge</div><div class="val"><?= V::e(number_format($en['processed'], 0, ',', '.')) ?></div><div class="sub">Regelanwendungen gesamt</div></div>
    <div class="mc-card mc-kpi"><div class="lab">Angereicherte Einträge</div><div class="val"><?= V::e(number_format($en['enriched'], 0, ',', '.')) ?></div><div class="sub"><?= (int) $en['failed'] ?> fehlgeschlagen</div></div>
    <div class="mc-card mc-kpi"><div class="lab">Cache-Trefferquote</div><div class="val"><?= $en['cache_rate'] === null ? '–' : (int) $en['cache_rate'] . ' %' ?></div><div class="sub"><?= (int) $en['cache_hits'] ?> Treffer · <?= (int) $en['requests'] ?> Abrufe</div></div>
    <div class="mc-card mc-kpi"><div class="lab">KI-Kosten Anreicherung</div><div class="val">0,00 €</div><div class="sub">deterministisch, ohne KI</div></div>
  </div>
  <h3>Erfolgreiche Anreicherungen pro Tag</h3>
  <svg class="enr-chart" viewBox="-6 -6 332 152" role="img" aria-label="Erfolgreiche Anreicherungen pro Tag: Legacy Lookup und Universal Lookup, Höchstwert <?= (int) $dmax ?>"><g transform="translate(0,0)"><line x1="0" y1="120" x2="320" y2="120" class="ax"/><line x1="0" y1="0" x2="320" y2="0" class="ax"/><?php foreach ($en['days'] as $i => $x): ?><text class="tx" x="<?= round(($nd > 1 ? $i / ($nd - 1) : 0.5) * 320, 1) ?>" y="138" text-anchor="middle"><?= V::e($x['label']) ?></text><?php endforeach; ?>
    <polyline class="ln legacy" points="<?= V::e($pt($en['days'], 'legacy', 320, 120)) ?>" fill="none"/><polyline class="ln universal" points="<?= V::e($pt($en['days'], 'universal', 320, 120)) ?>" fill="none"/></g></svg>
  <p class="enr-legend"><span class="k legacy">●</span> Legacy Lookup <span class="k universal">●</span> Universal Lookup · Höchstwert <?= (int) $dmax ?></p>
  <details><summary>Als Tabelle anzeigen</summary><table class="mc-table"><thead><tr><th>Tag</th><th>Legacy Lookup</th><th>Universal Lookup</th></tr></thead><tbody><?php foreach ($en['days'] as $x): ?><tr><th scope="row"><?= V::e($x['label']) ?> <?= V::e(substr($x['day'], 5)) ?></th><td><?= (int) $x['legacy'] ?></td><td><?= (int) $x['universal'] ?></td></tr><?php endforeach; ?></tbody></table></details>
  <?php if ($en['rules']): ?><details><summary>Regeln im Zeitraum</summary><table class="mc-table"><thead><tr><th>Catalog / Regel</th><th>Art</th><th>OK</th><th>Fehler</th><th>Abrufe</th><th>Cache</th><th>Zuletzt (UTC)</th></tr></thead><tbody><?php foreach ($en['rules'] as $r): ?><tr><td><?= V::e($r['catalog_key']) ?> / <code><?= V::e($r['rule_id']) ?></code></td><td><?= $r['kind'] === 'legacy' ? 'Legacy' : 'Universal' ?></td><td><?= (int) $r['ok'] ?></td><td><?= (int) $r['failed'] ?></td><td><?= (int) $r['req'] ?></td><td><?= (int) $r['hits'] ?></td><td><?= V::e((string) $r['last_at']) ?></td></tr><?php endforeach; ?></tbody></table></details><?php endif; ?>
  <?php endif; ?><?php if (!empty($more)): ?><p><a href="<?= V::e($more) ?>">Zentrale Verwaltung der Anreicherung</a></p><?php endif; ?></section>
