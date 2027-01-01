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

<?php if (!empty($d['enrichment'])): ?>
<?= V::render('_enrich-monitor', ['en' => $d['enrichment'], 'heading' => 'Enrichment Operations', 'more' => '/admin/anreicherung']) ?>
<?php endif; ?>

<?= V::render('_flash', ['message' => $message ?? null, 'ok' => !empty($ok)]) ?>
<h2>Aufmerksamkeit erforderlich</h2>
<?php if (!$d['attention']): ?><?php if ($c['total'] === 0): ?><p class="mc-alert" role="status"><span class="t">Noch keine Runtime gekoppelt.</span> Koppele zuerst eine Runtime; danach erscheinen hier Betriebsdaten.</p><?php else: ?><p class="mc-alert ok" role="status"><span class="t">Alles in Ordnung.</span> Es gibt aktuell nichts zu tun.</p><?php endif; ?><?php else: ?>
<ul class="app-list"><?php foreach ($d['attention'] as $a): ?><li><span class="mc-status <?= $a['level'] === 'info' ? '' : V::e($a['level']) ?>"><?= $a['level'] === 'bad' ? '✕' : ($a['level'] === 'warn' ? '!' : 'i') ?></span> <a href="<?= V::e($a['link']) ?>"><?= V::e($a['text']) ?></a></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if (!empty($canReset)): ?>
<form method="post" action="/admin/cockpit/zuruecksetzen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit" aria-describedby="rs-help"<?= $d['attention'] || !empty($d['acked']) ? '' : ' disabled' ?>>Cockpit zurücksetzen</button></form>
<span class="meta" id="rs-help">Quittiert den aktuellen Stand gemeldeter Fehler (fehlgeschlagene Übertragungen, offene Prüfungen). Nichts wird gelöscht, neue Fehler erscheinen wieder.<?php if (!empty($d['acked'])): ?> Zuletzt zurückgesetzt: <?= V::e(substr((string) $d['acked']['at'], 0, 16)) ?> UTC<?= (int) $d['acked']['hidden'] > 0 ? ', ' . (int) $d['acked']['hidden'] . ' Meldung(en) ausgeblendet' : '' ?>.<?php endif; ?></span>
<?php endif; ?>

<h2>Runtimes</h2>
<?php if (!$d['runtimes']): ?><div class="mc-empty">Noch keine Runtime gekoppelt. <a href="/admin/verbindungen">Runtime koppeln</a></div><?php else: ?>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Name</th><th>Status</th><th>Typ</th><th>Komponenten</th><th>Version</th><th>Konfiguration</th><th>Letzter Kontakt</th></tr></thead><tbody>
<?php foreach ($d['runtimes'] as $r): [$l, $cl, $ic] = $hl[$r['health']] ?? [$r['health'], 'warn', '!']; ?>
  <tr><td><strong><a href="/admin/verbindungen/<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></a></strong></td><td><span class="mc-status <?= $cl ?>"><?= $ic ?> <?= V::e($l) ?></span></td><td><?= V::e($r['type']) ?></td><td><?= (int) $r['workloads'] ?></td><td><?= V::e($r['version'] ?? 'nicht verfügbar') ?></td>
  <td><?= $r['desired'] === null ? 'nicht verfügbar' : ((int) $r['applied'] === (int) $r['desired'] ? 'v' . (int) $r['desired'] . ' synchron' : 'gewünscht v' . (int) $r['desired'] . ', angewendet ' . ($r['applied'] === null ? '–' : 'v' . (int) $r['applied'])) ?></td>
  <td><?= $r['reported_at'] ? V::e(V::dateTime($r['reported_at'])) : 'nicht verfügbar' ?></td></tr>
<?php endforeach; ?></tbody></table></div>

<h2 id="bereitschaft">Bereitschaft und Gesundheit</h2>
<p class="meta">Eine gemeinsame Bewertung je Runtime (Erreichbarkeit, Gesundheit, Kompatibilität, Fähigkeiten, Berechtigung, Kapazität). Dieselben Gründe nennen die MCP-Diagnose und die Auftragszuweisung. Unbekanntes wird als „unbekannt“ angezeigt, nie als bereit.
<a href="/admin/cockpit/diagnose.json">Diagnose als JSON (ohne Zugangsdaten)</a></p>
<?php
$dl = ['connectivity' => 'Erreichbarkeit', 'health' => 'Gesundheit', 'readiness' => 'Bereitschaft', 'compatibility' => 'Kompatibilität', 'capabilities' => 'Fähigkeiten', 'authorization' => 'Berechtigung', 'assignment' => 'Zuweisung', 'capacity' => 'Kapazität'];
$sl = ['ready' => ['bereit', 'ok', '●'], 'degraded' => ['eingeschränkt', 'warn', '!'], 'unavailable' => ['nicht verfügbar', 'bad', '✕'], 'unknown' => ['unbekannt', 'warn', '?'], 'not_applicable' => ['nicht zutreffend', 'warn', '–']];
foreach ($d['runtimes'] as $r): $a = $r['assessment']; ?>
<section class="mc-card" aria-labelledby="hb-<?= (int) $r['id'] ?>">
  <h3 id="hb-<?= (int) $r['id'] ?>"><a href="/admin/verbindungen/<?= (int) $r['id'] ?>"><?= V::e($r['name']) ?></a> <span class="mc-status <?= $a['ready'] ? 'ok' : 'bad' ?>"><?= $a['ready'] ? '● ausführungsbereit' : '✕ nicht ausführungsbereit' ?></span></h3>
  <div class="mc-scroll"><table class="mc-table"><thead><tr><th>Dimension</th><th>Zustand</th></tr></thead><tbody>
  <?php foreach ($dl as $k => $label): [$sl1, $scl, $sic] = $sl[$a['dimensions'][$k] ?? 'unknown']; ?>
    <tr><td><?= V::e($label) ?></td><td><span class="mc-status <?= $scl ?>"><?= $sic ?> <?= V::e($sl1) ?></span></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <p><strong>Gründe:</strong> <?= V::e(implode(', ', $a['reasonCodes'])) ?><?= $a['heartbeatAgeSeconds'] !== null ? ' · Heartbeat vor ' . (int) $a['heartbeatAgeSeconds'] . ' s' : '' ?><?= $a['clockSkewSeconds'] !== null ? ' · Zeitabweichung ' . (int) $a['clockSkewSeconds'] . ' s' : '' ?></p>
  <?php if ($a['missingCapabilities']): ?><p><strong>Fehlende Fähigkeiten:</strong> <?= V::e(implode(', ', $a['missingCapabilities'])) ?></p><?php endif; ?>
  <?php if ($a['recommendation'] !== ''): ?><p><strong>Empfehlung:</strong> <?= V::e($a['recommendation']) ?></p><?php endif; ?>
  <?php if ($a['components']): ?><details><summary>Komponenten laut Agent (<?= count($a['components']) ?>)</summary><ul>
    <?php foreach ($a['components'] as $ck => $cv): [$cl1] = $sl[$cv] ?? [$cv]; ?><li><?= V::e($ck) ?>: <?= V::e($cl1) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
