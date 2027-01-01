<?php
use BlogSite\View as V;

/** @var array<string,mixed> $d @var array<int,list<array<string,mixed>>> $series */
$c = $d['counts'];
$jobs = $d['jobs'];
$periods = ['1h' => 'Stunde', '24h' => '24 Stunden', '7d' => 'Woche', '30d' => 'Monat'];
$hl = ['online' => ['Online', 'ok', '●'], 'offline' => ['Offline', 'bad', '✕'], 'unsynced' => ['Nicht synchronisiert', 'warn', '!'], 'paused' => ['Pausiert', 'warn', '❚❚'], 'error' => ['Fehler', 'bad', '✕'], 'cert_expired' => ['Zertifikat abgelaufen', 'bad', '✕']];
$q = static function (array $o) use (&$comp, &$prov): string { $o += ['komponente' => $comp, 'provider' => $prov]; return '/admin/monitoring?' . http_build_query(array_filter($o, static fn($v) => $v !== '' && $v !== 0 && $v !== null)); };
$base = ['zeitraum' => $d['period'], 'runtime' => $only, 'modus' => $monitor ? 'monitor' : '', 'refresh' => $monitor ? $refresh : null];
$bar = static function (array $pts, string $key): string {
    if (!$pts) {
        return '<div class="mc-empty">Keine Messwerte im Zeitraum (nicht verfügbar).</div>';
    }
    $h = '<div class="mc-bar" role="img" aria-label="Verlauf ' . V::e($key) . '">';
    foreach ($pts as $p) {
        $v = $p[$key];
        $h .= '<span class="h' . ($v === null ? 0 : (int) round($v / 5)) . ($v !== null && $v >= 90 ? ' bad' : '') . '"></span>';
    }
    return $h . '</div>';
};
$attention = array_values(array_filter($d['attention'], static fn($a) => $a['level'] !== 'info'));
if ($monitor) { V::$bare = true; }
else { echo V::render('_admin-nav', ['active' => 'monitoring']); }
$now = V::dateTime($d['generated_at']);
?>
<?php if ($monitor): ?>
<header class="mc-mon-head">
  <h1>Agent Monitoring</h1>
  <span class="mc-status <?= $attention ? ($attention[0]['level'] === 'bad' ? 'bad' : 'warn') : 'ok' ?>"><?= $attention ? ($attention[0]['level'] === 'bad' ? '✕ Störung' : '! Aufmerksamkeit') : '● Alles in Ordnung' ?></span>
  <span class="mc-help" id="mon-fresh" data-generated="<?= V::e($d['generated_at']) ?>">Stand <?= V::e($now) ?></span>
  <span class="mc-mon-tools">
    <label>Aktualisierung <select class="field" id="mon-refresh"><?php foreach ([10, 30, 60] as $s): ?><option value="<?= $s ?>"<?= $refresh === $s ? ' selected' : '' ?>><?= $s ?> s</option><?php endforeach; ?></select></label>
    <label class="mc-check"><input type="checkbox" id="mon-rotate"> Ansicht wechseln (15 s)</label>
    <button type="button" class="mc-btn" id="mon-theme">Design wechseln</button>
    <a class="mc-btn" href="<?= V::e($q(['zeitraum' => $d['period'], 'runtime' => $only])) ?>">Monitormodus beenden</a>
  </span>
</header>
<?php else: ?>
<div class="mc-top"><div class="mc-crumbs">Management Center / Betrieb</div></div>
<h1>Monitoring</h1>
<p class="lead">Gemeldete technische Zahlen der Runtimes. Nicht Gemeldetes erscheint als „nicht verfügbar“ und wird nie als 0 dargestellt. Inhalte, Prompts und private Daten werden nicht erfasst.</p>
<p class="mc-help"><a href="/support/management-center">Hilfe: Monitoring und Monitormodus</a></p>
<nav class="mc-tabs" aria-label="Zeitraum"><?php foreach ($periods as $k => $l): ?><a href="<?= V::e($q(['zeitraum' => $k, 'runtime' => $only])) ?>"<?= $d['period'] === $k ? ' aria-current="page"' : '' ?>><?= V::e($l) ?></a><?php endforeach; ?></nav>
<form method="get" action="/admin/monitoring" class="mc-filter">
  <input type="hidden" name="zeitraum" value="<?= V::e($d['period']) ?>">
  <label>Runtime <select class="field" name="runtime" data-autosubmit><option value="0">Alle</option><?php foreach ($d['runtimes'] as $r): ?><option value="<?= (int) $r['id'] ?>"<?= $only === (int) $r['id'] ? ' selected' : '' ?>><?= V::e($r['name']) ?></option><?php endforeach; ?></select></label>
  <label>Komponente <select class="field" name="komponente" data-autosubmit><option value="">Alle</option><?php foreach ($by['components'] as $c1): ?><option value="<?= V::e($c1) ?>"<?= $comp === $c1 ? ' selected' : '' ?>><?= V::e($c1) ?></option><?php endforeach; ?></select></label>
  <label>Provider <select class="field" name="provider" data-autosubmit><option value="">Alle</option><?php foreach ($by['providers'] as $p1): ?><option value="<?= V::e($p1) ?>"<?= $prov === $p1 ? ' selected' : '' ?>><?= V::e($p1) ?></option><?php endforeach; ?></select></label>
  <noscript><button class="mc-btn" type="submit">Anzeigen</button></noscript>
  <a class="mc-btn" href="<?= V::e($q(['zeitraum' => $d['period'], 'runtime' => $only, 'modus' => 'monitor'])) ?>">Vollbild-Monitormodus</a>
</form>
<?php endif; ?>
<div id="mon-body" aria-live="off">
<div class="mc-grid">
  <div class="mc-card mc-kpi<?= $c['offline'] ? ' bad' : '' ?>"><div class="lab">Runtimes online</div><div class="val"><?= (int) $c['online'] ?>/<?= (int) $c['total'] ?></div><div class="sub"><?= $c['offline'] ? (int) $c['offline'] . ' nicht erreichbar' : 'alle erreichbar' ?></div></div>
  <div class="mc-card mc-kpi"><div class="lab">Laufende Jobs</div><div class="val"><?= (int) $jobs['now_running'] ?></div><div class="sub"><?= (int) $jobs['succeeded'] ?> erfolgreich im Zeitraum</div></div>
  <div class="mc-card mc-kpi<?= $jobs['failed'] ? ' bad' : '' ?>"><div class="lab">Fehlgeschlagene Jobs</div><div class="val"><?= (int) $jobs['failed'] ?></div><div class="sub">im Zeitraum</div></div>
  <div class="mc-card mc-kpi<?= $c['transfers_failed'] ? ' warn' : '' ?>"><div class="lab">Übertragungen</div><div class="val"><?= (int) $c['transfers_pending'] ?></div><div class="sub">wartend · <?= (int) $c['transfers_failed'] ?> fehlgeschlagen</div></div>
  <div class="mc-card mc-kpi"><div class="lab">KI-Kosten heute</div><div class="val"><?= number_format($d['cost']['today_cents'] / 100, 2, ',', '.') ?> €</div><div class="sub">gemessen<?= $d['cost']['today_unknown'] ? ' · ' . (int) $d['cost']['today_unknown'] . ' Läufe ohne Kostenangabe' : '' ?></div></div>
  <div class="mc-card mc-kpi<?= $d['review']['overdue'] ? ' warn' : '' ?>"><div class="lab">Prüfaufgaben offen</div><div class="val"><?= (int) $d['review']['open'] ?></div><div class="sub"><?= $d['review']['overdue'] ? 'mindestens eine seit über 3 Tagen' : 'keine überfällig' ?></div></div>
</div>

<?php if ($attention): ?>
<h2 class="section-title">Kritische Meldungen</h2>
<ul class="app-list"><?php foreach ($attention as $a): ?><li><span class="mc-status <?= V::e($a['level']) ?>"><?= $a['level'] === 'bad' ? '✕' : '!' ?></span> <?= $monitor ? V::e($a['text']) : '<a href="' . V::e($a['link']) . '">' . V::e($a['text']) . '</a>' ?></li><?php endforeach; ?></ul>
<?php if (!$monitor): ?><form method="post" action="/admin/cockpit/zuruecksetzen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="back" value="monitoring"><button class="btn" type="submit">Meldungen zurücksetzen</button> <span class="meta">Quittiert den aktuellen Stand; nichts wird gelöscht, neue Meldungen erscheinen wieder.</span></form><?php endif; ?>
<?php endif; ?>

<h2 class="section-title">Aufträge und Azure-Queue</h2>
<?php $queueWarn = $queue['poison'] > 0 || $queue['send_pending'] > 0 || $certs; ?>
<div class="mc-grid">
  <div class="mc-card mc-kpi<?= $queue['open'] > 20 ? ' warn' : '' ?>"><div class="lab">Offene Aufträge</div><div class="val"><?= (int) $queue['open'] ?></div><div class="sub">gemessen<?= $queue['oldest_open_minutes'] !== null ? ', ältester seit ' . (int) $queue['oldest_open_minutes'] . ' min' : '' ?></div></div>
  <div class="mc-card mc-kpi<?= $queue['send_pending'] ? ' warn' : '' ?>"><div class="lab">Senden ausstehend</div><div class="val"><?= (int) $queue['send_pending'] ?></div><div class="sub">Azure nicht erreichbar oder nicht eingerichtet; Wiederholung läuft</div></div>
  <div class="mc-card mc-kpi<?= $queue['poison'] ? ' warn' : '' ?>"><div class="lab">Poison (nicht verarbeitbar)</div><div class="val"><?= (int) $queue['poison'] ?></div><div class="sub">zu oft zugestellt</div></div>
  <div class="mc-card mc-kpi<?= $certs ? ' warn' : '' ?>"><div class="lab">Azure-Zertifikate &lt; 30 Tage</div><div class="val"><?= count($certs) ?></div><div class="sub"><?= $certs ? V::e(implode(', ', array_map(static fn($c) => $c['runtime'] . ' (' . $c['days'] . ' T)', $certs))) : 'keine' ?></div></div>
</div>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Die Länge der Azure-Queue selbst wird nicht abgefragt (dafür braucht BlogSite ein Leserecht); Zustände stammen aus den Aufträgen in BlogSite. <a href="/admin/mcp-plattform">Aufträge ansehen</a></p></div></details>

<h2>Läufe und Kosten nach Komponente</h2>
<?php if (!$by['rows']): ?><div class="mc-empty">Keine gemeldeten Läufe im Zeitraum.</div><?php else: ?>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Komponente</th><th>Provider</th><th>Läufe</th><th>Erfolgreich</th><th>Fehlgeschlagen</th><th>Kosten gemessen</th><th>Ohne Angabe</th><th>Geschätzt</th></tr></thead><tbody>
<?php foreach ($by['rows'] as $r): $cs = $r['cost']; ?><tr><td><?= V::e($r['component']) ?></td><td><?= V::e($r['provider'] ?: 'nicht verfügbar') ?></td><td><?= (int) $r['runs'] ?></td><td><?= (int) $r['ok'] ?></td><td><?= (int) $r['failed'] ?></td><td><?= number_format($cs['known'] / 100, 2, ',', '.') ?> €</td><td><?= (int) $cs['unknown'] ?></td><td><?= $cs['estimated'] === null ? 'nicht verfügbar' : '≈ ' . number_format($cs['estimated'] / 100, 2, ',', '.') . ' €' ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="mc-help">Gemessen = von der Runtime gemeldet. Geschätzt = Läufe ohne Angabe × Durchschnitt der gemessenen Läufe; nie Teil der gemessenen Summe.</p>
<?php endif; ?>
<h2>Catalogs</h2>
<?php if (empty($catalogStatus)): ?><div class="mc-empty">Keine aktiven Catalogs. <a href="/admin/catalogs">Catalogs verwalten</a></div><?php else: ?>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Catalog</th><th>Runtime</th><th>Letzter Abruf (UTC)</th><th>Nächster Abruf (UTC)</th><th>Quellen</th><th>Status</th></tr></thead><tbody>
<?php foreach ($catalogStatus as $cs): ?><tr><td><a href="/admin/catalogs/<?= V::e($cs['key']) ?>"><?= V::e($cs['name']) ?></a></td><td><?= V::e($cs['runtime'] ?? 'nicht verfügbar') ?></td><td><?= V::e($cs['last_at'] ?? 'noch kein Abruf') ?></td><td><?= $cs['next_at'] ? ($cs['reported'] ? 'frühestens ' : 'ca. ') . V::e($cs['next_at']) : '–' ?></td><td><?= (int) $cs['sources'] ?></td><td><?= $cs['runtime'] === null ? 'wartet auf Agent' : ($cs['failing'] > 0 ? (int) $cs['failing'] . ' Quelle(n) mit Fehler' : 'in Ordnung') . ($cs['drift'] ? ', Schemaänderung' : '') ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="mc-help">Aus den Abrufen der Agenten (nur öffentliche Catalogs melden Ergebnisse). Der nächste Abruf wird vom Agent gemeldet, bei älteren Agenten geschätzt.</p>
<?php endif; ?>
<?php if (!empty($intel)): ?>
<h2>Wissensbasis und KI-Nutzung <span class="mc-help">letzte 30 Tage</span></h2>
<div class="mc-scroll"><table class="mc-table"><thead><tr><th>Kennzahl</th><th>Wert</th></tr></thead><tbody>
<tr><td>Einträge im Wissensspeicher (Fakten / Belege / Dokumente)</td><td><?= (int) $intel['counts']['facts'] ?> / <?= (int) $intel['counts']['evidence'] ?> / <?= (int) $intel['counts']['documents'] ?></td></tr>
<tr><td>Offene Wissenslücken (Dokumente nicht abrufbar)</td><td><?= (int) $intel['gaps'] ?></td></tr>
<tr><td>Recherche-Läufe mit KI (live)</td><td><?= (int) $intel['usage']['live'] ?></td></tr>
<tr><td>Läufe ohne KI (regelbasiert) / Wiederverwendung</td><td><?= (int) $intel['usage']['rules'] ?> / <?= (int) $intel['usage']['reuse'] ?></td></tr>
<tr><td>Gemessene Kosten</td><td><?= V::e(number_format($intel['costCents'] / 100, 2, ',', '.')) ?> €<?= $intel['costUnknown'] > 0 ? ' · ' . (int) $intel['costUnknown'] . ' KI-Läufe ohne gemeldete Kosten (unbekannt, nicht 0)' : '' ?></td></tr>
<tr><td>Geschätzte Eingabe-Token (Schätzung, nicht gemessen)</td><td><?= (int) $intel['tokensEstimated'] ?></td></tr>
<tr><td>Batch</td><td>nicht verfügbar – für keinen echten Provider geprüft (ADR-AI-003)</td></tr>
</tbody></table></div>
<?php endif; ?>
<?php if (!$d['runtimes']): ?><div class="mc-empty">Noch keine Runtime gekoppelt.</div><?php endif; ?>
<?php foreach ($d['runtimes'] as $r): if ($only !== 0 && $only !== $r['id']) { continue; } [$l, $cl, $ic] = $hl[$r['health']] ?? [$r['health'], 'warn', '!']; $pts = $series[$r['id']] ?? []; $last = $pts ? $pts[count($pts) - 1] : null; ?>
<section class="mc-card" aria-labelledby="rt-<?= (int) $r['id'] ?>">
  <h2 id="rt-<?= (int) $r['id'] ?>"><?= $monitor ? V::e($r['name']) : '<a href="/admin/verbindungen/' . (int) $r['id'] . '">' . V::e($r['name']) . '</a>' ?> <span class="mc-status <?= $cl ?>"><?= $ic ?> <?= V::e($l) ?></span></h2>
  <p class="mc-help">Version <?= V::e($r['version'] ?? 'nicht verfügbar') ?> · Letzter Kontakt <?= $r['reported_at'] ? V::e(V::dateTime($r['reported_at'])) : 'nicht verfügbar' ?> · <?= (int) $r['workloads'] ?> Komponenten · <?= (int) $r['running'] ?> laufen</p>
  <div class="mc-grid three">
    <?php foreach (['cpu' => 'CPU', 'mem' => 'Arbeitsspeicher', 'disk' => 'Speicher'] as $k => $lab): $v = $last[$k] ?? null; ?>
    <div><div class="lab"><?= $lab ?> <strong><?= $v === null ? 'nicht verfügbar' : (int) $v . ' %' ?></strong></div><?= $bar($pts, $k) ?></div>
    <?php endforeach; ?>
  </div>
  <?php if (!$monitor && $pts): ?><details><summary>Als Tabelle anzeigen</summary><div class="mc-scroll"><table class="mc-table"><thead><tr><th>Zeit (UTC)</th><th>CPU %</th><th>RAM %</th><th>Speicher %</th><th>Jobs</th><th>Outbox</th></tr></thead><tbody>
  <?php foreach (array_reverse($pts) as $p): ?><tr><td><?= V::e($p['t']) ?></td><td><?= $p['cpu'] ?? '–' ?></td><td><?= $p['mem'] ?? '–' ?></td><td><?= $p['disk'] ?? '–' ?></td><td><?= (int) $p['jobs'] ?></td><td><?= (int) $p['outbox'] ?></td></tr><?php endforeach; ?>
  </tbody></table></div></details><?php endif; ?>
</section>
<?php endforeach; ?>
</div>
