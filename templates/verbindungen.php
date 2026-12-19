<?php
use BlogSite\Connect\ConnectService as C;
use BlogSite\View as V;

$statusLabel = ['pairing' => 'wartet auf Kopplung', 'pending' => 'wartet auf Bestätigung', 'active' => 'aktiv', 'disabled' => 'deaktiviert', 'revoked' => 'widerrufen'];
?>
<h1>Verbindungen</h1>
<?= V::render('_admin-nav', ['active' => 'verbindungen']) ?>
<p class="lead">Technische Komponenten (Docker-Agent, MCP-Server, Azure, KI-Anbieter, Author App) verbinden sich ausgehend per HTTPS und weisen sich mit einem eigenen Zertifikat aus. Der private Schlüssel bleibt bei der Komponente. Agenten können nie veröffentlichen.</p>
<?php if (!empty($message)): ?><p class="notice" role="<?= $ok ? 'status' : 'alert' ?>"><?= V::e($message) ?></p><?php endif; ?>
<?php if (!empty($code)): ?>
<section class="notice" role="status" aria-labelledby="code-h">
  <h2 id="code-h">Kopplungscode</h2>
  <p><strong style="font-size:1.4em;letter-spacing:.08em"><code><?= V::e($code['code']) ?></code></strong></p>
  <p>Gültig bis <?= V::e(V::dateTime($code['expires'])) ?>, einmal verwendbar. Gib ihn in der Komponente ein; er wird hier nicht noch einmal angezeigt.</p>
</section>
<?php endif; ?>

<?php foreach ($expiry ?? [] as $e): ?><p class="notice" role="<?= $e['status'] === 'critical' ? 'alert' : 'status' ?>"><strong><?= V::e($e['name']) ?>:</strong> <?= V::e($e['detail']) ?></p><?php endforeach; ?>
<?php if (!empty($poolPending)): ?>
<section class="notice" role="status" aria-labelledby="pool-h"><h2 id="pool-h">Agent-Pool übernehmen</h2>
  <p><?= (int) $poolPending ?> Pool-Agent(en) haben noch keine Verbindung. Der Assistent legt je Eintrag eine Verbindung „Neu koppeln erforderlich“ an. Schlüssel, Zertifikate und Konfigurationen werden <strong>nicht</strong> übernommen; der Pool bleibt unverändert lauffähig.</p>
  <form method="post" action="/admin/verbindungen/pool-uebernehmen"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Pool-Agenten übernehmen</button></form></section>
<?php endif; ?>
<h2>Neue Verbindung</h2>
<form method="post" action="/admin/verbindungen" class="stack">
  <input type="hidden" name="csrf" value="<?= V::e($csrf) ?>">
  <p><label>Name <input class="field" name="name" maxlength="80" required></label></p>
  <p><label>Komponente <select class="field" name="type">
    <?php foreach (C::TYPES as $k => [$label]): ?><option value="<?= V::e($k) ?>"><?= V::e($label) ?></option><?php endforeach; ?>
  </select></label></p>
  <fieldset><legend>Funktionen</legend>
    <?php foreach (C::SCOPES as $s => $label): ?>
      <p><label><input type="checkbox" name="scopes[]" value="<?= V::e($s) ?>"<?= $s !== 'agent.pool' ? ' checked' : '' ?>> <?= V::e($label) ?></label></p>
    <?php endforeach; ?>
  </fieldset>
  <p><button class="btn btn-primary" type="submit">Kopplungscode erzeugen</button></p>
</form>

<h2>Verbindungen</h2>
<?php if (!$items): ?><p class="meta">Noch keine Verbindungen.</p><?php else: ?>
<div class="table-scroll"><table class="checks">
  <thead><tr><th>Name</th><th>Status</th><th>Letzter Kontakt</th><th>Zertifikat bis</th><th>Funktionen</th><th>Aktionen</th></tr></thead>
  <tbody>
  <?php foreach ($items as $c): $id = (int) $c['id']; ?>
    <tr>
      <td><strong><?= V::e($c['name']) ?></strong><br><span class="meta"><?= V::e(C::TYPES[$c['type']][0] ?? $c['type']) ?><?= $c['fingerprint'] ? ' · ' . V::e(substr($c['fingerprint'], 0, 16)) . '…' : '' ?></span></td>
      <td><?= V::e($c['status'] === 'pairing' && $c['legacy_pool_agent_id'] ? 'Neu koppeln erforderlich (aus Pool)' : ($statusLabel[$c['status']] ?? $c['status'])) ?><?= $c['last_error'] ? '<br><span class="meta">' . V::e($c['last_error']) . '</span>' : '' ?></td>
      <td><?= $c['last_seen_at'] ? V::e(V::dateTime($c['last_seen_at'])) : '–' ?></td>
      <td><?= $c['cert_until'] ? V::e(V::date($c['cert_until'])) : '–' ?></td>
      <td><?= V::e(str_replace(',', ', ', (string) $c['scopes']) ?: '–') ?></td>
      <td>
        <?php foreach ([
            'pairing' => [['neu-koppeln', 'Kopplungscode erzeugen', 'btn btn-primary']],
            'pending' => [['bestaetigen', 'Bestätigen', 'btn btn-primary']],
            'active' => [['aktiv', 'Deaktivieren', 'btn', '0'], ['neu-koppeln', 'Neu koppeln', 'btn']],
            'disabled' => [['aktiv', 'Aktivieren', 'btn', '1'], ['neu-koppeln', 'Neu koppeln', 'btn']],
            'revoked' => [['neu-koppeln', 'Neu koppeln', 'btn']],
        ][$c['status']] ?? [] as $a): ?>
          <form method="post" action="/admin/verbindungen/<?= $id ?>/<?= V::e($a[0]) ?>" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><?php if (isset($a[3])): ?><input type="hidden" name="on" value="<?= V::e($a[3]) ?>"><?php endif; ?><button class="<?= V::e($a[2]) ?>" type="submit"><?= V::e($a[1]) ?></button></form>
        <?php endforeach; ?>
        <?php if (in_array($c['status'], ['pending', 'active', 'disabled'], true)): ?>
          <form method="post" action="/admin/verbindungen/<?= $id ?>/widerrufen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Widerrufen</button></form>
        <?php endif; ?>
        <form method="post" action="/admin/verbindungen/<?= $id ?>/loeschen" class="inline"><input type="hidden" name="csrf" value="<?= V::e($csrf) ?>"><button class="btn" type="submit">Entfernen</button></form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
<p class="meta">Die alte Pool-Verwaltung bleibt bis zur vollständigen Migration erhalten (ADR-CONNECT-008).</p>
