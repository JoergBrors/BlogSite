<?php
use BlogSite\View as V;

/** @var array<string,mixed> $d */
echo V::render('_admin-nav', ['active' => 'admin']);
$c = $d['counts'];
$wl = $d['workloads'];
$jobs = $d['jobs'];
$eur = static fn(int $cents): string => number_format($cents / 100, 2, ',', '.') . ' €';
$hl = ['online' => ['Online', 'ok', '●'], 'offline' => ['Offline', 'bad', '✕'], 'unsynced' => ['Nicht synchronisiert', 'warn', '!'], 'paused' => ['Pausiert', 'warn', '❚❚'], 'error' => ['Fehler', 'bad', '✕'], 'cert_expired' => ['Zertifikat abgelaufen', 'bad', '✕']];
$periods = ['1h' => 'Stunde', '24h' => '24 Stunden', '7d' => 'Woche', '30d' => 'Monat'];
$max = max(1, ...array_map(static fn($s) => $s['ok'] + $s['bad'], $d['series']));
$allOk = !$d['attention'] && $c['total'] > 0 && $c['offline'] === 0;
?>
<div class="mc-top"><div class="mc-crumbs">Management Center / Betrieb</div></div>
<h1>Agent Cockpit</h1>
<p><span class="mc-status <?= $allOk ? 'ok' : ($c['total'] === 0 ? '' : 'warn') ?>"><?= $allOk ? '● System betriebsbereit' : ($c['total'] === 0 ? 'Noch keine Runtime gekoppelt' : '! Aufmerksamkeit erforderlich') ?></span>
  <span class="mc-help"> Stand <?= V::e(V::dateTime($d['generated_at'])) ?> · gemeldete Daten</span></p>
<p class="mc-help"><a href="/support/management-center">Hilfe: Cockpit</a></p>
<nav class="mc-tabs" aria-label="Zeitraum"><?php foreach ($periods as $k => $l): ?><a href="/admin?zeitraum=<?= V::e($k) ?>"<?= $d['period'] === $k ? ' aria-current="page"' : '' ?>><?= V::e($l) ?></a><?php endforeach; ?></nav>

<div class="mc-grid">
  <a class="mc-card mc-kpi<?= $c['offline'] ? ' bad' : '' ?>" href="/admin/verbindungen"><div class="lab">Runtimes</div><div class="val"><?= (int) $c['online'] ?>/<?= (int) $c['total'] ?></div><div class="sub">online<?= $c['offline'] ? ', ' . (int) $c['offline'] . ' nicht erreichbar' : '' ?></div></a>
  <a class="mc-card mc-kpi<?= $wl['setup'] ? ' warn' : '' ?>" href="/admin/komponenten"><div class="lab">Komponenten</div><div class="val"><?= (int) $wl['active'] ?></div><div class="sub">aktiv · <?= (int) $wl['paused'] ?> pausiert<?= $wl['setup'] ? ' · ' . (int) $wl['setup'] . ' mit Einrichtung erforderlich' : '' ?><?= $wl['unassigned'] ? ' · ' . (int) $wl['unassigned'] . ' ohne Runtime' : '' ?></div></a>
  <a class="mc-card mc-kpi" href="/admin/agenten"><div class="lab">Jobs (<?= V::e($periods[$d['period']]) ?>)</div><div class="val"><?= (int) ($jobs['succeeded'] + $jobs['failed'] + $jobs['running']) ?></div><div class="sub"><?= (int) $jobs['succeeded'] ?> erfolgreich · <?= (int) $jobs['now_running'] ?> laufen gerade</div></a>
  <a class="mc-card mc-kpi<?= $jobs['failed'] ? ' bad' : '' ?>" href="/admin/agenten"><div class="lab">Fehlgeschlagene Jobs</div><div class="val"><?= (int) $jobs['failed'] ?></div><div class="sub">im gewählten Zeitraum</div></a>
  <a class="mc-card mc-kpi" href="/workspace/pruefungen"><div class="lab">Prüfaufgaben</div><div class="val"><?= (int) $d['review']['open'] ?></div><div class="sub">offen<?= $d['review']['overdue'] ? ' · mindestens eine seit über 3 Tagen' : '' ?></div></a>
  <a class="mc-card mc-kpi<?= $c['transfers_failed'] ? ' warn' : '' ?>" href="/admin/agenten"><div class="lab">Übertragungen</div><div class="val"><?= (int) $c['transfers_pending'] ?></div><div class="sub">wartend · <?= (int) $c['transfers_failed'] ?> fehlgeschlagen</div></a>
  <a class="mc-card mc-kpi<?= $c['deviation'] ? ' warn' : '' ?>" href="/admin/verbindungen"><div class="lab">Konfiguration</div><div class="val"><?= $c['total'] ? (int) ($c['total'] - $c['deviation']) . '/' . (int) $c['total'] : '–' ?></div><div class="sub">Runtimes synchron<?= $c['deviation'] ? ' · ' . (int) $c['deviation'] . ' weichen ab' : '' ?></div></a>
  <a class="mc-card mc-kpi<?= $c['cert_expired'] ? ' bad' : ($c['cert_soon'] ? ' warn' : '') ?>" href="/admin/verbindungen"><div class="lab">Zertifikate</div><div class="val"><?= (int) ($c['cert_expired'] + $c['cert_soon']) ?></div><div class="sub"><?= $c['cert_expired'] ? (int) $c['cert_expired'] . ' abgelaufen · ' : '' ?><?= (int) $c['cert_soon'] ?> laufen in 30 Tagen ab</div></a>
</div>

<div class="mc-grid two">
  <section class="mc-card" aria-labelledby="h-act"><h2 id="h-act">Job-Aktivität</h2>
    <?php if (($jobs['succeeded'] + $jobs['failed']) === 0): ?><p class="mc-empty">Im Zeitraum wurden keine Läufe gemeldet.</p><?php else: ?>
    <div class="mc-bar" role="img" aria-label="Läufe im Zeitverlauf: <?= (int) $jobs['succeeded'] ?> erfolgreich, <?= (int) $jobs['failed'] ?> fehlgeschlagen"><?php foreach ($d['series'] as $s): $n = $s['ok'] + $s['bad']; ?><span class="h<?= (int) round($n / $max * 20) ?><?= $s['bad'] ? ' bad' : '' ?>"></span><?php endforeach; ?></div>
    <details><summary>Als Tabelle anzeigen</summary><table class="mc-table"><thead><tr><th>Abschnitt</th><th>Erfolgreich</th><th>Fehlgeschlagen</th></tr></thead><tbody><?php foreach ($d['series'] as $i => $s): if ($s['ok'] + $s['bad'] === 0) { continue; } ?><tr><td><?= $i + 1 ?></td><td><?= (int) $s['ok'] ?></td><td><?= (int) $s['bad'] ?></td></tr><?php endforeach; ?></tbody></table></details>
    <?php endif; ?></section>
  <section class="mc-card" aria-labelledby="h-cost"><h2 id="h-cost">KI-Kosten</h2>
    <table class="mc-table"><tbody>
      <tr><th scope="row">Heute (gemessen)</th><td><?= V::e($eur($d['cost']['today_cents'])) ?><?= $d['cost']['today_unknown'] ? ' <span class="mc-help">+ ' . (int) $d['cost']['today_unknown'] . ' Läufe ohne Kostenangabe (unbekannt)</span>' : '' ?></td></tr>
      <tr><th scope="row">Dieser Monat (gemessen)</th><td><?= V::e($eur($d['cost']['month_cents'])) ?><?= $d['cost']['month_unknown'] ? ' <span class="mc-help">+ ' . (int) $d['cost']['month_unknown'] . ' Läufe ohne Kostenangabe (unbekannt)</span>' : '' ?></td></tr>
    </tbody></table>
    <p class="mc-help">Nur von den Runtimes gemeldete Kosten; unbekannte Kosten werden nicht geschätzt.</p></section>
</div>

<?php if (!empty($d['enrichment'])): $en = $d['enrichment']; $dmax = max(1, ...array_map(static fn($x) => max($x['legacy'], $x['universal']), $en['days'])); $nd = count($en['days']);
  $pt = static function (array $days, string $k, int $w, int $h) use ($dmax, $nd): string { $o = []; foreach ($days as $i => $x) { $o[] = round(($nd > 1 ? $i / ($nd - 1) : 0.5) * $w, 1) . ',' . round($h - ($x[$k] / $dmax) * $h, 1); } return implode(' ', $o); }; ?>
<section class="mc-card" aria-labelledby="h-enr"><h2 id="h-enr">Enrichment Operations</h2>
  <p class="mc-help">Catalog-Anreicherung der letzten 7 Tage · nur gemessene Werte der Agenten<?= $en['empty'] ? '' : '' ?></p>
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
  <?php endif; ?></section>
<?php endif; ?>

<h2>Aufmerksamkeit erforderlich</h2>
<?php if (!$d['attention']): ?><?php if ($c['total'] === 0): ?><p class="mc-alert" role="status"><span class="t">Noch keine Runtime gekoppelt.</span> Koppele zuerst eine Runtime; danach erscheinen hier Betriebsdaten.</p><?php else: ?><p class="mc-alert ok" role="status"><span class="t">Alles in Ordnung.</span> Es gibt aktuell nichts zu tun.</p><?php endif; ?><?php else: ?>
<ul class="app-list"><?php foreach ($d['attention'] as $a): ?><li><span class="mc-status <?= $a['level'] === 'info' ? '' : V::e($a['level']) ?>"><?= $a['level'] === 'bad' ? '✕' : ($a['level'] === 'warn' ? '!' : 'i') ?></span> <a href="<?= V::e($a['link']) ?>"><?= V::e($a['text']) ?></a></li><?php endforeach; ?></ul>
<?php endif; ?>

<h2>Runtimes</h2>
<?php if (!$d['runtimes']): ?><div class="mc-empty">Noch keine Runtime gekoppelt. <a href="/admin/verbindungen">Runtime koppeln</a></div><?php else: ?>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Name</th><th>Status</th><th>Typ</th><th>Komponenten</th><th>Version</th><th>Konfiguration</th><th>Letzter Kontakt</th></tr></thead><tbody>
<?php foreach ($d['runtimes'] as $r): [$l, $cl, $ic] = $hl[$r['health']] ?? [$r['health'], 'warn', '!']; ?>
  <tr><td><strong><a href="/admin/verbindungen/<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></a></strong></td><td><span class="mc-status <?= $cl ?>"><?= $ic ?> <?= V::e($l) ?></span></td><td><?= V::e($r['type']) ?></td><td><?= (int) $r['workloads'] ?></td><td><?= V::e($r['version'] ?? 'nicht verfügbar') ?></td>
  <td><?= $r['desired'] === null ? 'nicht verfügbar' : ((int) $r['applied'] === (int) $r['desired'] ? 'v' . (int) $r['desired'] . ' synchron' : 'gewünscht v' . (int) $r['desired'] . ', angewendet ' . ($r['applied'] === null ? '–' : 'v' . (int) $r['applied'])) ?></td>
  <td><?= $r['reported_at'] ? V::e(V::dateTime($r['reported_at'])) : 'nicht verfügbar' ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
