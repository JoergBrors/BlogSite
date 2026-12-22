<?php
use BlogSite\View as V;
?>
<?= V::render('_admin-nav', ['active' => 'system']) ?>
<div class="mc-top"><div class="mc-crumbs"><a href="/admin">Management Center</a> / System / Systemzustand</div></div>
<h1>Systemzustand</h1>
<p class="lead">Betrieb und Konfiguration. Die Rolle Admin darf alles redaktionell bearbeiten und prüfen (ADR-IAM-015), veröffentlicht aber nie und hat kein Audit-Leserecht (Funktionstrennung).</p>

<table class="checks">
  <tbody>
    <tr><th scope="row">PHP</th><td><?= V::e($system['php']) ?></td></tr>
    <tr><th scope="row">Datenbankmigrationen</th><td><?= (int) $system['applied'] ?> angewendet<?= $system['pending'] ? ', <strong>' . count($system['pending']) . ' ausstehend</strong> (' . V::e(implode(', ', $system['pending'])) . ')' : ', keine ausstehend' ?></td></tr>
    <tr><th scope="row">Zeitzone</th><td><?= V::e($system['tz']) ?></td></tr>
    <tr><th scope="row">Audit-Aufbewahrung</th><td><?= $system['retention'] ? (int) $system['retention'] . ' Tage (Löschen nur per tools/audit-prune.php mit Archiv)' : 'nicht festgelegt – es wird nie gelöscht' ?></td></tr>
    <tr><th scope="row">Agenten</th><td><?= (int) $system['agents_on'] ?> aktiv von <?= (int) $system['agents'] ?></td></tr>
    <tr><th scope="row">MCP-Server</th><td><?= (int) $system['mcp_on'] ?> aktiv von <?= (int) $system['mcp'] ?></td></tr>
    <tr><th scope="row">Offene Prüfaufgaben</th><td><?= (int) $system['review']['open'] ?><?= $system['review']['overdue'] ? ' – <span class="notice" role="alert">mindestens eine seit mehr als 3 Tagen</span>' : '' ?></td></tr>
  </tbody>
</table>

<h2>Geheimnisse</h2>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Nur Zustand, nie Werte. Ablauf und Rotation: <code>docs/SECRET-ROTATION.md</code>, Prüfung auch per <code>tools/secret-check.php</code>.</p></div></details>
<table class="checks">
  <thead><tr><th>Geheimnis</th><th>Status</th><th>Detail</th></tr></thead>
  <tbody>
  <?php $st = ['ok' => 'in Ordnung', 'warn' => 'bald handeln', 'critical' => 'KRITISCH', 'missing' => 'fehlt', 'error' => 'FEHLER']; foreach ($system['secrets'] as $s): ?>
    <tr><th scope="row"><?= V::e($s['name']) ?></th><td><?= $s['status'] === 'ok' ? '' : '<span class="notice" role="alert">' ?><?= V::e($st[$s['status']] ?? $s['status']) ?><?= $s['status'] === 'ok' ? '' : '</span>' ?></td><td><?= V::e($s['detail']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if (!\BlogSite\Legal::ready()): ?>
<p class="notice" role="status"><strong>Rechtliche Angaben unvollständig.</strong> Impressum, Datenschutz und Disclaimer zeigen nur „Angaben werden ergänzt“, bis beides erfüllt ist – <a href="/admin/einstellungen">Einstellungen → Rechtliche Angaben</a>:<br>
Pflichtfelder: <?= \BlogSite\Legal::missing() ? 'es fehlen ' . \BlogSite\View::e(implode(', ', \BlogSite\Legal::missing())) : 'vollständig' ?><br>
Prüfbestätigung („rechtlich geprüft“): <?= \BlogSite\Legal::reviewed() ? 'gesetzt' : 'fehlt' ?><br>Dies ist keine Rechtsberatung.</p>
<?php endif; ?>
<details class="help"><summary>Hilfe</summary><div class="help-body"><p class="meta">Administration und Redaktion melden sich über Microsoft Entra ID an; dafür speichert dieser Server nur pseudonyme Kennungen. Agent-Benutzer (Passwort und E-Mail-Code) verwaltest du unter Sicherheit → Agent-Benutzer.</p></div></details>

