<?php
use BlogSite\View as V;

$stateLabel = ['queued' => 'wartet', 'leased' => 'beansprucht', 'running' => 'läuft', 'retry_wait' => 'Wiederholung geplant', 'succeeded' => 'erfolgreich', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen'];
$health = ['online' => 'Online', 'offline' => 'Offline', 'paused' => 'Pausiert', 'error' => 'Fehler', 'unsynced' => 'Nicht synchronisiert', 'cert_expired' => 'Zertifikat abgelaufen'];
$sched = ['running' => 'läuft', 'paused' => 'pausiert', 'grant_expired' => 'Freigabe abgelaufen', 'outbox_full' => 'Übertragungsspeicher voll', 'stopped' => 'gestoppt'];
$kinds = ['interval' => 'Intervall', 'daily' => 'täglich', 'weekly' => 'wöchentlich', 'cron' => 'Cron', 'manual' => 'nur manuell', 'event' => 'per Befehl'];
$cmdLabel = ['run_now' => 'Jetzt ausführen', 'pause' => 'Pausieren', 'resume' => 'Fortsetzen', 'cancel_run' => 'Lauf abbrechen', 'refresh_status' => 'Status aktualisieren', 'request_diagnostics' => 'Diagnose angefordert'];
$cmdState = ['pending' => 'ausstehend', 'delivered' => 'ausgeliefert, nicht bestätigt', 'acknowledged' => 'bestätigt', 'expired' => 'abgelaufen'];
$cost = static fn($c) => $c === null ? 'unbekannt' : number_format((int) $c / 100, 2, ',', '.') . ' €';
$dt = static fn($t) => $t ? V::dateTime($t . ' UTC') : '–';
$btn = static fn(int $cid, ?string $key, string $kind, string $label, string $csrf, string $cls = 'btn') => '<form method="post" action="/admin/agenten/befehl" class="inline"><input type="hidden" name="csrf" value="' . V::e($csrf) . '"><input type="hidden" name="connection" value="' . $cid . '"><input type="hidden" name="agent_key" value="' . V::e((string) $key) . '"><input type="hidden" name="kind" value="' . V::e($kind) . '"><button class="' . $cls . '" type="submit">' . V::e($label) . '</button></form>';
?>
<h1>Zeitpläne und Jobs</h1>
<?= V::render('_admin-nav', ['active' => 'agenten']) ?>
<p class="lead">Agenten verwalten ihre Zeitpläne und Läufe selbst und melden sich bei BlogSite. Diese Seite zeigt ausschließlich, was Agenten tatsächlich gemeldet haben. Ergebnisse liegen nur als age-Chiffrat vor; veröffentlicht wird ausschließlich durch Menschen.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>

<h2>Prüfaufgaben</h2>
<p><strong><?= (int) $review['open'] ?></strong> Agenten-Ergebnisse warten auf einen Redakteur<?= $review['oldest'] ? ' (ältestes seit ' . V::e(V::dateTime($review['oldest'])) . ')' : '' ?>.
  <?php if ($review['overdue']): ?><span class="notice" role="alert">Ältere Aufgabe seit mehr als 3 Tagen offen.</span><?php endif; ?></p>

<h2>Agenten</h2>
<?php if (!$runtime): ?>
  <p class="meta">Noch kein Agent verbunden. Koppeln Sie einen Docker-Agenten unter <a href="/admin/verbindungen">Verbindungen</a>; Agenten, Prompts und Zeitpläne werden dort lokal im Agenten angelegt.</p>
<?php endif; ?>
<?php foreach ($runtime as $c): ?>
  <section aria-labelledby="c<?= (int) $c['id'] ?>">
    <h3 id="c<?= (int) $c['id'] ?>"><a href="/admin/verbindungen/<?= (int) $c['id'] ?>"><?= V::e($c['name']) ?></a> · <span class="<?= in_array($c['health'], ['online'], true) ? '' : 'notice' ?>"><?= V::e($health[$c['health']] ?? $c['health']) ?></span></h3>
    <table class="checks">
      <tbody>
        <tr><th scope="row">Typ</th><td><?= V::e($c['type']) ?></td><th scope="row">Version des Agenten</th><td><?= V::e($c['agent_version'] ?? '–') ?></td></tr>
        <tr><th scope="row">Letzte Aktualisierung (Heartbeat)</th><td><?= V::e($dt($c['reported_at'])) ?></td><th scope="row">Scheduler</th><td><?= $c['reported_at'] ? V::e($sched[$c['scheduler_state']] ?? $c['scheduler_state']) : 'nicht gemeldet' ?></td></tr>
        <tr><th scope="row">Ausführungsfreigabe bis</th><td><?= V::e($dt($c['grant_valid_until'])) ?></td><th scope="row">Ausstehende Übertragungen</th><td><?= $c['reported_at'] ? (int) $c['outbox_pending'] . ' wartend, ' . (int) $c['outbox_failed'] . ' fehlgeschlagen' : '–' ?></td></tr>
        <tr><th scope="row">Ausstehende Steuerbefehle</th><td><?= (int) $c['pending_commands'] ?></td><th scope="row">Aktionen</th><td><?= $btn((int) $c['id'], null, 'refresh_status', 'Status aktualisieren', $csrf) ?> <?= $btn((int) $c['id'], null, 'request_diagnostics', 'Diagnose anfordern', $csrf) ?></td></tr>
      </tbody>
    </table>
    <?php if (!$c['agents']): ?><p class="meta">Dieser Agent hat noch keine Agenten gemeldet.</p><?php else: ?>
    <table class="checks">
      <thead><tr><th>Agent</th><th>Version</th><th>Zeitplan</th><th>Status</th><th>Nächster Lauf (gemeldet)</th><th>Letzter Start</th><th>Letzter Erfolg</th><th>Fehler</th><th>Offene Übertragungen</th><th>Aktionen</th></tr></thead>
      <tbody>
      <?php foreach ($c['agents'] as $a): $live = $c['health'] === 'online' && $c['scheduler_state'] === 'running' && !$a['paused']; ?>
        <tr>
          <td><strong><?= V::e($a['local_key']) ?></strong><br><span class="meta"><?= V::e($a['provider'] ?? '–') ?></span>
            <?php $cl = $catalogsOf[$c['name']][$a['local_key']] ?? []; ?>
            <br><span class="meta">Catalogs: <?php if (!$cl): ?>keiner zugewiesen<?php else: foreach ($cl as $ci): ?><br><a href="/admin/catalogs/<?= V::e($ci['key']) ?>"><?= V::e($ci['name']) ?></a> – <?= !empty($ci['missing']) ? 'unbekannt' : (!$ci['enabled'] ? 'deaktiviert' : ($ci['next_at'] ? 'zuletzt ' . V::e($ci['last_at']) . ' UTC, nächster Abruf ' . ($ci['reported'] ? 'frühestens ' : 'ca. ') . V::e($ci['next_at']) . ' UTC' . ($ci['failing'] > 0 ? ', ' . (int) $ci['failing'] . ' Quelle(n) mit Fehler' : '') : 'noch nicht abgerufen')) ?><?php endforeach; endif; ?></span></td>
          <td>v<?= (int) $a['current_version'] ?></td>
          <td><?= V::e($kinds[$a['schedule_kind'] ?? ''] ?? '–') ?></td>
          <td><?= $a['reported_at'] === null ? 'nicht gemeldet' : ($a['paused'] ? 'pausiert' : ((int) $a['running_count'] > 0 ? 'läuft' : 'bereit')) ?></td>
          <td><?= $live && $a['next_run_at'] ? V::e($dt($a['next_run_at'])) : '–' ?></td>
          <td><?= V::e($dt($a['last_started_at'] ?? null)) ?></td><td><?= V::e($dt($a['last_success_at'] ?? null)) ?></td>
          <td><?= V::e(\BlogSite\Connect\Hints::label($a['last_error_code'] ?? '')) ?></td><td><?= (int) ($a['pending_transfers'] ?? 0) ?></td>
          <td>
            <?= $btn((int) $c['id'], $a['local_key'], 'run_now', 'Jetzt ausführen', $csrf) ?>
            <?= $a['paused'] ? $btn((int) $c['id'], $a['local_key'], 'resume', 'Fortsetzen', $csrf) : $btn((int) $c['id'], $a['local_key'], 'pause', 'Pausieren', $csrf) ?>
            <?php if ((int) ($a['running_count'] ?? 0) > 0): ?><?= $btn((int) $c['id'], $a['local_key'], 'cancel_run', 'Lauf abbrechen', $csrf) ?><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <?php if ($c['commands']): ?>
    <details><summary>Letzte Steuerbefehle (<?= count($c['commands']) ?>)</summary>
      <table class="checks"><thead><tr><th>Befehl</th><th>Agent</th><th>Zustand</th><th>Erstellt</th><th>Bestätigt</th><th>Ergebnis</th></tr></thead><tbody>
      <?php foreach ($c['commands'] as $m): ?><tr><td><?= V::e($cmdLabel[$m['kind']] ?? $m['kind']) ?></td><td><?= V::e($m['agent_key'] ?? 'alle') ?></td><td><?= V::e($cmdState[$m['status']] ?? $m['status']) ?></td><td><?= V::e($dt($m['created_at'])) ?></td><td><?= V::e($dt($m['acked_at'])) ?></td><td><?= V::e($m['result_code'] ?? '') ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </details>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
<p class="meta">Angezeigt wird nur Gemeldetes. Ein nächster Lauf erscheint erst, wenn der Agent online ist, sein Scheduler läuft und der Agent nicht pausiert ist. Zeiten in <?= V::e((string) \BlogSite\Env::get('APP_TIMEZONE', 'Europe/Berlin')) ?>. Kosten „unbekannt“ werden nie als 0 gewertet.</p>

<h2>Letzte Jobs</h2>
<?php if (!$jobs): ?><p class="meta">Noch keine Jobs.</p><?php else: ?>
<table class="checks">
  <thead><tr><th>Job</th><th>Agent</th><th>Zustand</th><th>Auslöser</th><th>Versuche</th><th>Start</th><th>Ende</th><th>Fehlercode</th><th>Kosten</th></tr></thead>
  <tbody>
  <?php foreach ($jobs as $j): ?>
    <tr>
      <td><code><?= (int) $j['id'] ?></code></td><td><?= V::e($j['local_key'] ?? $j['agent_key']) ?></td><td><?= V::e($stateLabel[$j['state']] ?? $j['state']) ?></td>
      <td><?= $j['trigger_kind'] === 'manual' ? 'manuell' : 'Zeitplan' ?></td><td><?= (int) $j['attempts'] ?>/<?= (int) $j['max_attempts'] ?></td>
      <td><?= V::e(V::dateTime($j['started_at'])) ?></td><td><?= V::e(V::dateTime($j['finished_at'])) ?></td><td><?= V::e(\BlogSite\Connect\Hints::label($j['error_code'] ?? '')) ?></td><td><?= V::e($cost($j['cost_cents'])) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
